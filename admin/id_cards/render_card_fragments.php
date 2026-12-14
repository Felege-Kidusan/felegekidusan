<?php
/**
 * FILE: /admin/id_cards/render_card_fragments.php
 *
 * ID Card Printing System — server-side card HTML for a print batch.
 *
 * A faithful, canvas-safe extract of view_id_card.php's data prep: same
 * design resolver, same id_card_design_renderer.php (the ONE renderer —
 * what you align in the editor is what prints), same Ethiopian dates,
 * same QR self-heal. Two differences, both deliberate:
 *
 *   1. LOCAL PATHS ONLY for photo + QR (no R2/CDN publicUrl). The batch
 *      capture runs html2canvas with allowTaint:false — a cross-origin
 *      pixel would taint the canvas and kill toDataURL(). Artwork still
 *      goes through artworkPublicUrl() + data-local, and the client's
 *      onclone swaps it to the local copy exactly like the viewer.
 *   2. It is a FUNCTION: the API renders N members per request without
 *      spawning N page loads. Includes are function-scoped, which is
 *      what id_card_design_renderer.php expects (caller-scope inputs).
 *
 * Returns per member:
 *   ['ready' => bool, 'front' => string, 'back' => string, 'reason' => string]
 * reason is one of: '' | 'no_design' | 'missing_front' | 'missing_back'
 *                   | 'missing_qr'
 */
declare(strict_types=1);

require_once __DIR__ . '/libs/eth_date_helper.php';
require_once __DIR__ . '/../backend/services/IdCardLayout.php';
require_once __DIR__ . '/../backend/services/MemberPhotoMediaService.php';
require_once __DIR__ . '/../backend/services/MemberAge.php';
require_once __DIR__ . '/../backend/services/IdCardDesignService.php';
// NOTE: id_card_design_renderer.php is deliberately NOT required here —
// its render body ECHOES a card on include (that is how view_id_card.php
// uses it). Including it at file scope would dump card HTML into the
// API's JSON response. It is included INSIDE fkssIdCardFragments()
// under ob_start(), once per side.

/**
 * @param \mysqli $conn
 * @param array<string,mixed> $member full members row (SELECT *)
 * @return array{ready:bool, front:string, back:string, reason:string}
 */
function fkssIdCardFragments(\mysqli $conn, array $member): array
{
    $memberId = (int)($member['id'] ?? 0);
    $fail = static fn (string $reason): array => ['ready' => false, 'front' => '', 'back' => '', 'reason' => $reason];

    if ($memberId <= 0) {
        return $fail('no_design');
    }

    /* ── Display context (same as view_id_card.php) ─────────────── */
    $full_name = trim(($member['student_name'] ?? '') . ' ' . ($member['father_name'] ?? '') . ' ' . ($member['grandfather_name'] ?? ''));
    $christian_name = !empty($member['baptismal_name']) ? (string)$member['baptismal_name'] : '-----------';
    $age = \App\Services\MemberAge::years($member) ?? '--';

    $issueDateGregorian = (string)($member['id_card_generated_at'] ?? date('Y-m-d'));
    $issueDateEth = toEthiopianDate($issueDateGregorian);
    $expiryDateEth = toEthiopianDate(idCardExpiryDate($issueDateGregorian)->format('Y-m-d'));

    $addressParts = [];
    if (!empty($member['city'])) {
        $addressParts[] = (string)$member['city'];
    }
    if (!empty($member['sub_city'])) {
        $addressParts[] = (string)$member['sub_city'];
    }
    if (!empty($member['woreda'])) {
        $addressParts[] = 'Wor. ' . $member['woreda'];
    }
    if (!empty($member['house_number'])) {
        $addressParts[] = 'H.No ' . $member['house_number'];
    }
    $member['address'] = $addressParts !== [] ? implode(', ', $addressParts) : (string)($member['address'] ?? '---');
    $member['emergency_name'] = (string)($member['guardian_name'] ?? '---');
    $member['emergency_phone'] = (string)($member['guardian_phone1'] ?? '---');

    /* ── Photo — LOCAL web path only (canvas taint safety) ──────── */
    // Same normalization as view_id_card.php MINUS the R2 publicUrl
    // branch: a cross-origin photo would taint the html2canvas canvas.
    if ($member['student_photo_path'] !== '' && $member['student_photo_path'] !== null) {
        $p = ltrim((string)$member['student_photo_path'], '/');
        if (str_starts_with($p, 'admin/')) {
            $p = substr($p, 6);
        }
        $relativePath = '../' . $p;
        $absCheck = __DIR__ . '/' . $relativePath;
        $member['student_photo_path'] = is_file($absCheck) ? '/admin/' . $p : '';
    } else {
        $member['student_photo_path'] = '';
    }

    /* ── QR — resolve on disk, self-heal like the viewer ────────── */
    $member['qr_code_path'] = fkssPrintQrUrl($conn, $memberId, (string)($member['qr_code_path'] ?? ''), (string)($member['member_code'] ?? ''));
    if ($member['qr_code_path'] === '') {
        return $fail('missing_qr');
    }

    /* ── Design (no legacy fallback — same gate as the viewer) ──── */
    $design = \App\Services\IdCardDesignService::resolve($conn, $member);
    if ($design === null) {
        return $fail('no_design');
    }
    if (trim((string)($design['front_image_path'] ?? '')) === '') {
        return $fail('missing_front');
    }
    if (trim((string)($design['back_image_path'] ?? '')) === '') {
        return $fail('missing_back');
    }

    /* ── Branding assets + layout (viewer parity) ───────────────── */
    $config = [
        'logo' => \App\Services\BrandingAssetService::assetUrl($conn, 'logo', '', true),
        'seal' => \App\Services\BrandingAssetService::assetUrl($conn, 'seal', '', true),
        'sig_head' => \App\Services\BrandingAssetService::assetUrl($conn, 'sig_head', '', true),
        'sig_admin' => \App\Services\BrandingAssetService::assetUrl($conn, 'sig_admin', '', true),
    ];
    $layout = \App\Services\IdCardLayout::load($conn);

    $idDesignCtx = [
        'full_name' => $full_name,
        'christian_name' => $christian_name,
        'age' => (string)$age,
        'issue_eth' => $issueDateEth,
        'expiry_eth' => $expiryDateEth,
        'config' => $config,
        'layout' => $layout,
    ];

    /* ── Render both sides through the ONE renderer ─────────────── */
    $renderSide = static function (string $side) use ($design, $member, $idDesignCtx): string {
        $idDesignSide = $side;
        ob_start();
        include __DIR__ . '/id_card_design_renderer.php';
        return (string)ob_get_clean();
    };

    return [
        'ready' => true,
        'front' => $renderSide('front'),
        'back' => $renderSide('back'),
        'reason' => '',
    ];
}

/**
 * QR web URL (same-origin), self-healing with the canonical
 * qr_member_{id}.png name shared with generate_id_card.php.
 * Returns '' when no usable QR exists and none can be created.
 */
function fkssPrintQrUrl(\mysqli $conn, int $memberId, string $stored, string $memberCode): string
{
    $canonicalFile = 'qr_member_' . $memberId . '.png';
    $canonicalRel = 'assets/qr/' . $canonicalFile;
    $canonicalDisk = __DIR__ . '/' . $canonicalRel;
    $resolvedDisk = null;
    $resolvedRel = '';

    if ($stored !== '') {
        $qp = ltrim($stored, '/');
        if (str_starts_with($qp, 'admin/id_cards/')) {
            $qp = substr($qp, strlen('admin/id_cards/'));
        } elseif (str_starts_with($qp, 'admin/')) {
            $qp = '../' . substr($qp, 6);
        } else {
            $qp = '../' . $qp;
        }
        $candidate = __DIR__ . '/' . $qp;
        if (is_file($candidate) && filesize($candidate) >= 32) {
            $resolvedDisk = $candidate;
            $resolvedRel = $qp;
        }
    }

    if ($resolvedDisk === null && is_file($canonicalDisk) && filesize($canonicalDisk) >= 32) {
        $resolvedDisk = $canonicalDisk;
        $resolvedRel = $canonicalRel;
    }

    if ($resolvedDisk === null && $memberCode !== '') {
        require_once __DIR__ . '/libs/qr_loader.php';
        if (class_exists('QRcode') && extension_loaded('gd') && function_exists('imagepng')) {
            $qrDir = __DIR__ . '/assets/qr';
            if (!is_dir($qrDir)) {
                @mkdir($qrDir, 0755, true);
            }
            if (is_dir($qrDir) && is_writable($qrDir)) {
                $qrContent = rtrim((string)SITE_URL, '/') . '/member.php?code=' . rawurlencode($memberCode);
                $tmp = tempnam($qrDir, '.qr-');
                if ($tmp !== false) {
                    try {
                        QRcode::png($qrContent, $tmp, QR_ECLEVEL_L, 4, 2);
                        if (is_file($tmp) && filesize($tmp) >= 32) {
                            @chmod($tmp, 0644);
                            if (@rename($tmp, $canonicalDisk) || @copy($tmp, $canonicalDisk)) {
                                $resolvedDisk = $canonicalDisk;
                                $resolvedRel = $canonicalRel;
                                $sync = $conn->prepare('UPDATE members SET qr_code_path = ? WHERE id = ?');
                                if ($sync) {
                                    $web = '/admin/id_cards/' . $canonicalRel;
                                    $sync->bind_param('si', $web, $memberId);
                                    $sync->execute();
                                    $sync->close();
                                }
                            }
                        }
                    } catch (\Throwable $e) {
                        error_log('ID-card print QR self-heal failed: ' . $e->getMessage());
                    } finally {
                        if (is_file($tmp)) {
                            @unlink($tmp);
                        }
                    }
                }
            }
        }
    }

    if ($resolvedDisk === null || $resolvedRel === '') {
        return '';
    }
    $ver = (int)@filemtime($resolvedDisk);
    $url = str_starts_with($resolvedRel, '../')
        ? ssms_app_url('admin/' . ltrim(substr($resolvedRel, 3), '/'))
        : ssms_app_url('admin/id_cards/' . ltrim($resolvedRel, '/'));
    return $url . ($ver > 0 ? ('?v=' . $ver) : '');
}
