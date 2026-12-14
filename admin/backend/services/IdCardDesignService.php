<?php
/**
 * ID Card Designs v2 — multi-design resolution, readiness gate, field
 * alignment sanitization and artwork storage.
 * Design doc: docs/ID_CARD_DESIGNS_V2_DESIGN.md
 *
 * Everything feature-detects the sql/110 tables: on a deployment where
 * migration 110 has not run yet, tableExists() is false and every entry
 * point no-ops, so the ID-card subsystem behaves exactly as before.
 *
 * Resolution precedence (decision D1): position → honorary → category →
 * default. Ties inside one rule type are deterministic (lowest rule id).
 */
namespace App\Services;

require_once __DIR__ . '/MemberCategory.php';

final class IdCardDesignService
{
    /** Canonical CSS canvas (px) — matches the html2canvas export box. */
    public const CANVAS_W = 1011;
    public const CANVAS_H = 638;

    /** Stored artwork size = 2× canvas for crisp scale:2 exports. */
    public const ARTWORK_W = 2022;
    public const ARTWORK_H = 1276;

    /** 1011/638 ≈ 1.5846 (CR80 card ratio), accepted within ±2%. */
    public const ASPECT_RATIO = 1.5846;
    public const ASPECT_TOLERANCE = 0.02;
    public const MIN_SOURCE_W = 1011;
    public const MIN_SOURCE_H = 638;
    public const MAX_SOURCE_PX = 8000;
    public const MAX_UPLOAD_BYTES = 5242880; // 5 MB

    /** PNG / JPEG / WebP only — GIF first-frame and SVG are rejected. */
    public const ALLOWED_MIME = ['image/png', 'image/jpeg', 'image/webp'];

    /**
     * Registry of alignable field keys (design doc). Anything outside this
     * set is stripped by sanitizeFields().
     * front: photo full_name christian_name gender age member_code logo
     *        seal sig_head sig_admin sig_head_text sig_admin_text
     * back:  phone address emergency_name emergency_phone issue_date
     *        expiry_date qr qr_hint foot_back
     */
    public const FIELD_KEYS = [
        'photo', 'full_name', 'christian_name', 'gender', 'age', 'member_code',
        'logo', 'seal', 'sig_head', 'sig_admin', 'sig_head_text', 'sig_admin_text',
        'phone', 'address', 'emergency_name', 'emergency_phone',
        'issue_date', 'expiry_date', 'qr', 'qr_hint', 'foot_back',
    ];

    /** Web prefix + disk root of the artwork store (qr-dir pattern). */
    public const ARTWORK_DIR = '/admin/id_cards/assets/designs';

    private static bool $tableChecked = false;
    private static bool $tableAvailable = false;

    /* ================================================================
     * FEATURE DETECTION (sql/110 may not have run yet)
     * ================================================================ */

    public static function tableExists(\mysqli $conn): bool
    {
        if (self::$tableChecked) {
            return self::$tableAvailable;
        }
        self::$tableChecked = true;
        try {
            $stmt = $conn->prepare(
                'SELECT COUNT(*) AS c FROM information_schema.tables
                 WHERE table_schema = DATABASE() AND table_name = ?'
            );
            if (!$stmt) {
                return self::$tableAvailable;
            }
            $name = 'id_card_designs';
            $stmt->bind_param('s', $name);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            self::$tableAvailable = ((int)($row['c'] ?? 0)) > 0;
        } catch (\Throwable $error) {
            error_log('IdCardDesignService tableExists failed: ' . $error->getMessage());
            self::$tableAvailable = false;
        }
        return self::$tableAvailable;
    }

    /* ================================================================
     * READINESS GATE (decision D3 — hard block until artwork exists)
     * ================================================================ */

    /**
     * Readiness snapshot for banners / API listings. A design counts as
     * ready only when BOTH sides have artwork (front + back required).
     *
     * @return array{available:bool, ready:bool, total:int, with_front:int, with_back:int, missing:list<string>}
     */
    public static function readiness(\mysqli $conn): array
    {
        if (!self::tableExists($conn)) {
            return ['available' => false, 'ready' => false, 'total' => 0, 'with_front' => 0, 'with_back' => 0, 'missing' => []];
        }
        $total = 0;
        $withFront = 0;
        $withBack = 0;
        $missing = [];
        try {
            $result = $conn->query(
                'SELECT label_am, front_image_path, back_image_path FROM id_card_designs
                 WHERE is_active = 1
                 ORDER BY sort_order ASC, id ASC'
            );
            if ($result) {
                while ($row = $result->fetch_assoc()) {
                    $total++;
                    $front = trim((string)($row['front_image_path'] ?? ''));
                    $back = trim((string)($row['back_image_path'] ?? ''));
                    if ($front !== '') {
                        $withFront++;
                    }
                    if ($back !== '') {
                        $withBack++;
                    }
                    if ($front === '' || $back === '') {
                        $missing[] = (string)$row['label_am'];
                    }
                }
                $result->free();
            }
        } catch (\Throwable $error) {
            error_log('IdCardDesignService readiness failed: ' . $error->getMessage());
        }
        return [
            'available' => true,
            'ready' => $missing === [],
            'total' => $total,
            'with_front' => $withFront,
            'with_back' => $withBack,
            'missing' => $missing,
        ];
    }

    /**
     * Hard gate: throws (→ 422) while any active design is missing its
     * front OR back artwork. No-op before sql/110.
     *
     * @throws \DomainException
     */
    public static function assertReady(\mysqli $conn): void
    {
        if (!self::tableExists($conn)) {
            return; // before sql/110 the migration-less flow is untouched
        }
        $missing = self::readiness($conn)['missing'];
        if ($missing !== []) {
            throw new \DomainException(
                'ID card designs are not ready. Upload front and back artwork for: '
                . implode(', ', $missing)
                . ' (Super Admin → Branding → ID Card Designs). '
                . 'ማተም ተገደበ — የመታወቂያ ካርድ ንድፍ አልተዘጋጀም።'
            );
        }
    }

    /* ================================================================
     * RESOLUTION — position → honorary → category → default (D1)
     * ================================================================ */

    /**
     * Resolve the design row for a member.
     *
     * @param array<string,mixed> $member needs id, member_type, age_group
     * @return array<string,mixed>|null design row, or null when nothing matches
     */
    public static function resolve(\mysqli $conn, array $member): ?array
    {
        if (!self::tableExists($conn)) {
            return null;
        }
        $memberId = (int)($member['id'] ?? 0);

        // 1) POSITION — an explicit dashboard mapping always wins.
        if ($memberId > 0) {
            $row = self::queryOne(
                $conn,
                'SELECT d.* FROM id_card_design_rules r
                 JOIN id_card_designs d ON d.id = r.design_id
                 WHERE r.rule_type = \'position\'
                   AND d.is_active = 1
                   AND r.position_id IN (
                       SELECT p.position_id FROM member_staff_positions p WHERE p.member_id = ?
                   )
                 ORDER BY r.id ASC
                 LIMIT 1',
                'i',
                [$memberId]
            );
            if ($row !== null) {
                return $row;
            }
        }

        // 2) HONORARY — membership type beats category.
        if ((string)($member['member_type'] ?? '') === 'honorary') {
            $row = self::queryOne(
                $conn,
                'SELECT d.* FROM id_card_design_rules r
                 JOIN id_card_designs d ON d.id = r.design_id
                 WHERE r.rule_type = \'honorary\' AND d.is_active = 1
                 ORDER BY r.id ASC
                 LIMIT 1'
            );
            if ($row !== null) {
                return $row;
            }
        }

        // 3) CATEGORY — A/B/C age-group letter (single source: MemberCategory).
        $letter = MemberCategory::letterFor((string)($member['age_group'] ?? ''));
        if ($letter !== null && $letter !== '') {
            $row = self::queryOne(
                $conn,
                'SELECT d.* FROM id_card_design_rules r
                 JOIN id_card_designs d ON d.id = r.design_id
                 WHERE r.rule_type = \'category\'
                   AND r.category_letter = ?
                   AND d.is_active = 1
                 ORDER BY r.id ASC
                 LIMIT 1',
                's',
                [$letter]
            );
            if ($row !== null) {
                return $row;
            }
        }

        // 4) DEFAULT — explicit fallback chosen in the dashboard.
        return self::queryOne(
            $conn,
            'SELECT d.* FROM id_card_designs d
             WHERE d.is_active = 1 AND d.is_default = 1
             ORDER BY d.sort_order ASC, d.id ASC
             LIMIT 1'
        );
    }

    /* ================================================================
     * FIELD-ALIGNMENT SANITIZATION (per-side overlay JSON)
     * ================================================================ */

    /**
     * Sanitize a field-alignment map: unknown keys stripped, geometry
     * clamped to the 1011×638 canvas, colors/align/weight whitelisted.
     *
     * @param mixed $in decoded JSON (array expected)
     * @return array<string,array<string,mixed>>
     */
    public static function sanitizeFields(mixed $in): array
    {
        if (!is_array($in)) {
            return [];
        }
        $out = [];
        foreach ($in as $key => $cfg) {
            if (count($out) >= 200) {
                break;
            }
            $name = (string)$key;
            if (
                !preg_match('/^[a-z][a-z0-9_]{0,40}$/', $name)
                || !in_array($name, self::FIELD_KEYS, true)
                || !is_array($cfg)
            ) {
                continue; // unknown / malformed field key — stripped
            }
            $x = self::clampInt($cfg['x'] ?? null, 0, self::CANVAS_W);
            $y = self::clampInt($cfg['y'] ?? null, 0, self::CANVAS_H);
            if ($x === null || $y === null) {
                continue; // a position is mandatory to keep the field
            }
            $field = [
                'enabled' => (bool)($cfg['enabled'] ?? false),
                'x' => $x,
                'y' => $y,
            ];
            $w = self::clampInt($cfg['w'] ?? null, 0, self::CANVAS_W);
            if ($w !== null) {
                $field['w'] = $w;
            }
            $h = self::clampInt($cfg['h'] ?? null, 0, self::CANVAS_H);
            if ($h !== null) {
                $field['h'] = $h;
            }
            $size = self::clampInt($cfg['size'] ?? null, 8, 120);
            if ($size !== null) {
                $field['size'] = $size;
            }
            $color = $cfg['color'] ?? null;
            if (is_string($color) && preg_match('/^#[0-9A-Fa-f]{6}$/', $color)) {
                $field['color'] = strtoupper($color);
            }
            $align = $cfg['align'] ?? null;
            if (is_string($align) && in_array($align, ['left', 'center', 'right'], true)) {
                $field['align'] = $align;
            }
            $weight = $cfg['weight'] ?? null;
            if (is_string($weight) && in_array($weight, ['normal', 'bold'], true)) {
                $field['weight'] = $weight;
            }
            $out[$name] = $field;
        }
        return $out;
    }

    /**
     * Default "centered column grid" layout used when a side has no stored
     * fields yet (first upload seeds the editor with this — plan §4.2).
     * Front values sit left of centre, back values in a left column with
     * the QR box right — the admin drags them onto the baked artwork.
     *
     * @return array<string,array<string,mixed>>
     */
    public static function defaultFields(string $side): array
    {
        if ($side === 'front') {
            return [
                'photo' => ['enabled' => true, 'x' => 44, 'y' => 150, 'w' => 250, 'h' => 330],
                'full_name' => ['enabled' => true, 'x' => 330, 'y' => 156, 'w' => 630, 'size' => 34, 'align' => 'left', 'weight' => 'bold'],
                'christian_name' => ['enabled' => true, 'x' => 330, 'y' => 222, 'w' => 630, 'size' => 26, 'align' => 'left'],
                'gender' => ['enabled' => true, 'x' => 330, 'y' => 284, 'w' => 180, 'size' => 24, 'align' => 'left'],
                'age' => ['enabled' => true, 'x' => 550, 'y' => 284, 'w' => 180, 'size' => 24, 'align' => 'left'],
                'member_code' => ['enabled' => true, 'x' => 330, 'y' => 344, 'w' => 420, 'size' => 24, 'align' => 'left', 'weight' => 'bold'],
                'logo' => ['enabled' => false, 'x' => 44, 'y' => 30, 'w' => 120, 'h' => 120],
                'seal' => ['enabled' => false, 'x' => 830, 'y' => 450, 'w' => 140, 'h' => 140],
                'sig_head' => ['enabled' => false, 'x' => 60, 'y' => 520, 'w' => 200, 'h' => 70],
                'sig_admin' => ['enabled' => false, 'x' => 330, 'y' => 520, 'w' => 200, 'h' => 70],
                'sig_head_text' => ['enabled' => false, 'x' => 60, 'y' => 596, 'w' => 200, 'size' => 14, 'align' => 'center'],
                'sig_admin_text' => ['enabled' => false, 'x' => 330, 'y' => 596, 'w' => 200, 'size' => 14, 'align' => 'center'],
            ];
        }
        if ($side === 'back') {
            return [
                'phone' => ['enabled' => true, 'x' => 60, 'y' => 150, 'w' => 560, 'size' => 26, 'align' => 'left'],
                'address' => ['enabled' => true, 'x' => 60, 'y' => 214, 'w' => 560, 'size' => 26, 'align' => 'left'],
                'emergency_name' => ['enabled' => true, 'x' => 60, 'y' => 330, 'w' => 560, 'size' => 26, 'align' => 'left'],
                'emergency_phone' => ['enabled' => true, 'x' => 60, 'y' => 394, 'w' => 560, 'size' => 26, 'align' => 'left'],
                'issue_date' => ['enabled' => true, 'x' => 60, 'y' => 470, 'w' => 300, 'size' => 24, 'align' => 'left'],
                'expiry_date' => ['enabled' => true, 'x' => 380, 'y' => 470, 'w' => 300, 'size' => 24, 'align' => 'left'],
                'qr' => ['enabled' => true, 'x' => 700, 'y' => 170, 'w' => 240, 'h' => 240],
                'qr_hint' => ['enabled' => false, 'x' => 690, 'y' => 424, 'w' => 260, 'size' => 16, 'align' => 'center'],
                'foot_back' => ['enabled' => false, 'x' => 60, 'y' => 580, 'w' => 880, 'size' => 16, 'align' => 'left'],
            ];
        }
        return [];
    }

    /**
     * Decoded + sanitized field map for one side of a design row.
     *
     * @param array<string,mixed> $design
     * @return array<string,array<string,mixed>>
     */
    public static function fieldsFor(array $design, string $side): array
    {
        $raw = $side === 'front' ? ($design['front_fields'] ?? '') : ($design['back_fields'] ?? '');
        $decoded = (is_string($raw) && $raw !== '') ? json_decode($raw, true) : null;
        return self::sanitizeFields($decoded);
    }

    /* ================================================================
     * ARTWORK UPLOAD — validation, resize, storage
     * ================================================================ */

    /**
     * Validate an uploaded artwork file: branding-style double MIME check
     * (finfo + getimagesize, must agree) plus card ratio / size rules.
     *
     * @return array{width:int, height:int, mime:string}
     * @throws \DomainException user-fixable validation failure
     */
    public static function validateArtwork(string $tmpPath): array
    {
        $size = @filesize($tmpPath);
        if ($size === false || $size <= 0) {
            throw new \DomainException('Invalid artwork file.');
        }
        if ($size > self::MAX_UPLOAD_BYTES) {
            throw new \DomainException('Artwork must be 5 MB or smaller.');
        }

        $finfoMime = '';
        if (function_exists('finfo_open')) {
            $finfo = @finfo_open(FILEINFO_MIME_TYPE);
            if ($finfo !== false) {
                $detected = @finfo_file($finfo, $tmpPath);
                if (is_string($detected)) {
                    $finfoMime = strtolower(trim($detected));
                }
                unset($finfo);
            }
        }

        $imgInfo = @getimagesize($tmpPath);
        if ($imgInfo === false || empty($imgInfo['mime'])) {
            throw new \DomainException('Invalid or corrupted image file. Use a valid PNG, JPG, or WebP image.');
        }
        $imgMime = strtolower(trim((string)$imgInfo['mime']));
        if ($imgMime === 'image/jpg') {
            $imgMime = 'image/jpeg';
        }
        if ($finfoMime === 'image/jpg') {
            $finfoMime = 'image/jpeg';
        }
        $mime = $finfoMime !== '' ? $finfoMime : $imgMime;
        if (!in_array($mime, self::ALLOWED_MIME, true) || $imgMime !== $mime) {
            throw new \DomainException(
                'Use a valid PNG, JPG, or WebP image. GIF and SVG files are not accepted for card artwork.'
            );
        }

        $width = (int)($imgInfo[0] ?? 0);
        $height = (int)($imgInfo[1] ?? 0);
        if ($width < self::MIN_SOURCE_W || $height < self::MIN_SOURCE_H) {
            throw new \DomainException('Artwork must be at least 1011×638 pixels.');
        }
        if ($width > self::MAX_SOURCE_PX || $height > self::MAX_SOURCE_PX) {
            throw new \DomainException('Artwork dimensions must be 8000×8000 pixels or smaller.');
        }
        $ratio = $width / $height;
        if (abs($ratio - self::ASPECT_RATIO) > self::ASPECT_TOLERANCE) {
            throw new \DomainException(sprintf(
                'Artwork aspect ratio is %.4f (%d×%d). Upload an image matching the ID-card ratio 1011:638 (≈1.5846, ±2%%).',
                $ratio,
                $width,
                $height
            ));
        }
        return ['width' => $width, 'height' => $height, 'mime' => $mime];
    }

    /**
     * Resize validated artwork to the canonical 2022×1276 store and
     * install it under assets/designs/ (atomic temp→rename, 0644).
     *
     * @throws \DomainException encode failure
     * @throws \RuntimeException deployment failure (GD / directories)
     */
    public static function storeArtwork(string $tmpPath, int $designId, string $side, string $mime): string
    {
        if (!function_exists('imagecreatetruecolor') || !function_exists('imagecopyresampled')) {
            throw new \RuntimeException('ID-card artwork storage requires the PHP GD extension.');
        }
        $dir = self::artworkDirDisk();
        if (!is_dir($dir)) {
            throw new \RuntimeException(
                'The deployment-managed ID-card design directory is unavailable (missing directory: ' . $dir . ').'
            );
        }
        if (!is_writable($dir)) {
            throw new \RuntimeException(
                'The deployment-managed ID-card design directory is unavailable (directory not writable: ' . $dir . ').'
            );
        }

        $bytes = @file_get_contents($tmpPath);
        $source = $bytes === false ? false : @imagecreatefromstring($bytes);
        if ($source === false) {
            throw new \DomainException('Could not read the uploaded artwork image.');
        }

        $canvas = imagecreatetruecolor(self::ARTWORK_W, self::ARTWORK_H);
        if ($canvas === false) {
            imagedestroy($source);
            throw new \RuntimeException('Could not allocate the artwork canvas.');
        }
        // Preserve transparency for PNG/WebP sources.
        imagealphablending($canvas, false);
        imagesavealpha($canvas, true);
        $transparent = imagecolorallocatealpha($canvas, 0, 0, 0, 127);
        imagefilledrectangle($canvas, 0, 0, self::ARTWORK_W, self::ARTWORK_H, $transparent);
        imagecopyresampled(
            $canvas,
            $source,
            0,
            0,
            0,
            0,
            self::ARTWORK_W,
            self::ARTWORK_H,
            imagesx($source),
            imagesy($source)
        );
        imagedestroy($source);

        $ext = $mime === 'image/png' ? 'png' : ($mime === 'image/webp' ? 'webp' : 'jpg');
        if ($ext === 'webp' && !function_exists('imagewebp')) {
            $ext = 'jpg'; // host GD without WebP encode → store JPEG
        }
        $filename = 'design_' . $designId . '_' . $side . '.' . $ext;
        $disk = $dir . '/' . $filename;
        $tmpOut = $dir . '/.tmp-' . bin2hex(random_bytes(6)) . '.' . $ext;

        if ($ext === 'png') {
            $encoded = imagepng($canvas, $tmpOut, 6);
        } elseif ($ext === 'webp') {
            $encoded = imagewebp($canvas, $tmpOut, 90);
        } else {
            $encoded = imagejpeg($canvas, $tmpOut, 90);
        }
        imagedestroy($canvas);

        if (!$encoded || !is_file($tmpOut) || (int)@filesize($tmpOut) < 32) {
            @unlink($tmpOut);
            throw new \RuntimeException('Could not encode the uploaded artwork.');
        }
        @chmod($tmpOut, 0644);
        if (!@rename($tmpOut, $disk)) {
            @unlink($tmpOut);
            throw new \RuntimeException('Could not install the artwork file.');
        }

        // CDN push (fail-open): when R2 is configured the artwork also
        // goes to the CDN so card pages load fast. The local file stays
        // the source of truth — a failed push only costs CDN speed, and
        // artworkPublicUrl() falls back to the local path.
        try {
            MemberPhotoMediaService::storeKey(
                $disk,
                self::artworkR2Key($filename),
                'image/' . ($ext === 'jpg' ? 'jpeg' : $ext)
            );
        } catch (\Throwable $error) {
            error_log('IdCardDesignService R2 push failed: ' . $error->getMessage());
        }

        return self::ARTWORK_DIR . '/' . $filename;
    }

    /**
     * Remove a stored artwork file. Only paths inside the design dir are
     * ever unlinked (prefix check + no traversal). The R2 object is
     * deleted best-effort alongside the local copy.
     */
    public static function deleteArtwork(?string $webPath): void
    {
        if ($webPath === null || $webPath === '') {
            return;
        }
        if (strpos($webPath, self::ARTWORK_DIR . '/') !== 0 || strpos($webPath, '..') !== false) {
            return;
        }
        $suffix = substr($webPath, strlen('/admin/id_cards'));
        $disk = __DIR__ . '/../../id_cards' . $suffix;
        if (is_file($disk)) {
            @unlink($disk);
        }
        try {
            MemberPhotoMediaService::deleteKey(self::artworkR2Key(basename($webPath)));
        } catch (\Throwable $error) {
            error_log('IdCardDesignService R2 delete failed: ' . $error->getMessage());
        }
    }

    /**
     * R2 object key for an artwork file name (design_1_front.png →
     * id_cards/designs/design_1_front.png).
     */
    public static function artworkR2Key(string $filename): string
    {
        return 'id_cards/designs/' . ltrim($filename, '/');
    }

    /**
     * Public URL for a stored artwork web path: the R2 CDN when the
     * object exists there (memoized HEAD per request), otherwise the
     * local path — so deployments without R2, and artworks uploaded
     * before R2 was wired, keep working unchanged.
     */
    public static function artworkPublicUrl(?string $webPath): string
    {
        $webPath = trim((string)$webPath);
        if ($webPath === '') {
            return '';
        }
        if (strpos($webPath, self::ARTWORK_DIR . '/') !== 0 || strpos($webPath, '..') !== false) {
            return $webPath;
        }
        $filename = substr($webPath, (int)strrpos($webPath, '/') + 1);
        if (class_exists('\\App\\Services\\MemberPhotoMediaService')
            && MemberPhotoMediaService::isConfigured()
        ) {
            $key = self::artworkR2Key($filename);
            static $r2Exists = [];
            if (!array_key_exists($key, $r2Exists)) {
                $r2Exists[$key] = MemberPhotoMediaService::headKey($key);
            }
            if ($r2Exists[$key]) {
                $cdn = MemberPhotoMediaService::urlForKey($key);
                if ($cdn !== '') {
                    return $cdn;
                }
            }
        }
        return $webPath;
    }

    /* ================================================================
     * INTERNALS
     * ================================================================ */

    private static function artworkDirDisk(): string
    {
        return __DIR__ . '/../../id_cards/assets/designs';
    }

    private static function clampInt(mixed $value, int $min, int $max): ?int
    {
        if ($value === null || $value === '' || is_bool($value) || !is_numeric($value)) {
            return null;
        }
        $n = (int)$value;
        return max($min, min($max, $n));
    }

    /**
     * Prepared SELECT returning the first row or null; never throws.
     *
     * @param list<mixed> $params
     * @return array<string,mixed>|null
     */
    private static function queryOne(\mysqli $conn, string $sql, string $types = '', array $params = []): ?array
    {
        try {
            $stmt = $conn->prepare($sql);
            if (!$stmt) {
                return null;
            }
            if ($types !== '') {
                $refs = [];
                foreach ($params as $i => $value) {
                    $refs[] = &$params[$i];
                }
                $stmt->bind_param($types, ...$refs);
            }
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            return $row ?: null;
        } catch (\Throwable $error) {
            error_log('IdCardDesignService query failed: ' . $error->getMessage());
            return null;
        }
    }
}
