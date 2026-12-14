<?php
/**
 * ID Card Designs hub API — Super Admin / School Admin only.
 *
 * Manages the v2 multi-design system (docs/ID_CARD_DESIGNS_V2_DESIGN.md):
 * artwork upload (front/back), per-side field-alignment JSON, position
 * mapping for the leadership design, activation and default selection.
 * JSON contract and security posture mirror api_identity.php: session
 * auth + role re-check, FeatureGate, CSRF on POST, prepared statements,
 * audit logging, DomainException → 422 / Throwable → 500.
 */
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/backend/services/SecurityAuditService.php';
require_once __DIR__ . '/backend/services/IdCardDesignService.php';

use App\Services\IdCardDesignService;
use App\Services\SecurityAuditService;

if (empty($_SESSION['admin_id'])) {
    http_response_code(401);
    echo json_encode(['status' => 'error', 'message' => 'Unauthorized'], JSON_UNESCAPED_UNICODE);
    exit;
}
$userRole = (string)($_SESSION['admin_role'] ?? '');
if (!in_array($userRole, ['super_admin', 'school_admin'], true)) {
    http_response_code(403);
    echo json_encode(
        ['status' => 'error', 'message' => 'Access denied — only Super Admin and School Admin can manage ID card designs.'],
        JSON_UNESCAPED_UNICODE
    );
    exit;
}
if (!\App\Services\FeatureGate::isEnabled('id_cards')) {
    http_response_code(403);
    echo json_encode(['status' => 'error', 'message' => 'This feature is not enabled for this deployment.'], JSON_UNESCAPED_UNICODE);
    exit;
}

$action = is_scalar($_REQUEST['action'] ?? '') ? (string)($_REQUEST['action'] ?? '') : '';
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (!validateCsrf($_POST['csrf_token'] ?? '')) {
        http_response_code(403);
        echo json_encode(['status' => 'error', 'message' => 'Security token expired. Please refresh.']);
        exit;
    }
}

/** Validated side → field-JSON column (whitelist — never user input). */
function idcd_fields_column(string $side): string
{
    if ($side === 'front') {
        return 'front_fields';
    }
    if ($side === 'back') {
        return 'back_fields';
    }
    throw new DomainException('Invalid side.');
}

/** Validated side → artwork path column (whitelist — never user input). */
function idcd_image_column(string $side): string
{
    if ($side === 'front') {
        return 'front_image_path';
    }
    if ($side === 'back') {
        return 'back_image_path';
    }
    throw new DomainException('Invalid side.');
}

function idcd_valid_side(mixed $side): string
{
    $side = (string)$side;
    if ($side !== 'front' && $side !== 'back') {
        throw new DomainException('Invalid side.');
    }
    return $side;
}

/** @return array<string,mixed> */
function idcd_design(mysqli $conn, int $designId): array
{
    $stmt = $conn->prepare('SELECT * FROM id_card_designs WHERE id = ? LIMIT 1');
    if (!$stmt) {
        throw new RuntimeException('Could not load the ID card design.');
    }
    $stmt->bind_param('i', $designId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$row) {
        throw new DomainException('Unknown ID card design.');
    }
    return $row;
}

try {
    switch ($action) {

        /* ── List designs + rules + readiness ─────────────────────── */

        case 'list':
            $designs = [];
            $result = $conn->query('SELECT * FROM id_card_designs ORDER BY sort_order ASC, id ASC');
            if (!$result) {
                throw new RuntimeException('Could not load ID card designs.');
            }
            while ($row = $result->fetch_assoc()) {
                // Native JSON types — mysqli hands back strings, and the
                // manager UI matches ids with strict equality.
                $row['id'] = (int)$row['id'];
                $row['is_active'] = (int)$row['is_active'];
                $row['is_default'] = (int)$row['is_default'];
                $row['front_fields'] = IdCardDesignService::fieldsFor($row, 'front');
                $row['back_fields'] = IdCardDesignService::fieldsFor($row, 'back');
                // Artwork thumbs load from the R2 CDN when configured;
                // *_local keeps the raw path for the browser-side onerror
                // fallback (see artworkPublicUrl).
                $row['front_image_local'] = (string)($row['front_image_path'] ?? '');
                $row['back_image_local'] = (string)($row['back_image_path'] ?? '');
                $row['front_image_path'] = IdCardDesignService::artworkPublicUrl(
                    $row['front_image_local']
                );
                $row['back_image_path'] = IdCardDesignService::artworkPublicUrl(
                    $row['back_image_local']
                );
                $row['rules'] = ['positions' => [], 'category' => [], 'honorary' => false];
                $designs[(int)$row['id']] = $row;
            }
            $result->free();

            $rulesResult = $conn->query(
                'SELECT r.design_id, r.rule_type, r.position_id, r.category_letter,
                        sp.role_code, sp.title_am, sp.title_en, dept.code AS dept_code
                 FROM id_card_design_rules r
                 LEFT JOIN staff_positions sp ON sp.id = r.position_id
                 LEFT JOIN departments dept ON dept.id = sp.department_id
                 ORDER BY r.id ASC'
            );
            if ($rulesResult) {
                while ($rule = $rulesResult->fetch_assoc()) {
                    $target = (int)($rule['design_id'] ?? 0);
                    if (!isset($designs[$target])) {
                        continue;
                    }
                    if ($rule['rule_type'] === 'position') {
                        $designs[$target]['rules']['positions'][] = [
                            'position_id' => (int)$rule['position_id'],
                            'role_code' => (string)($rule['role_code'] ?? ''),
                            'title_am' => (string)($rule['title_am'] ?? ''),
                            'title_en' => (string)($rule['title_en'] ?? ''),
                            'dept_code' => (string)($rule['dept_code'] ?? ''),
                        ];
                    } elseif ($rule['rule_type'] === 'category') {
                        $designs[$target]['rules']['category'][] = (string)$rule['category_letter'];
                    } elseif ($rule['rule_type'] === 'honorary') {
                        $designs[$target]['rules']['honorary'] = true;
                    }
                }
                $rulesResult->free();
            }

            echo json_encode(
                [
                    'status' => 'success',
                    'designs' => array_values($designs),
                    'readiness' => IdCardDesignService::readiness($conn),
                    // Single source for the editor's empty-state grid (plan §4.2).
                    'default_fields' => [
                        'front' => IdCardDesignService::defaultFields('front'),
                        'back' => IdCardDesignService::defaultFields('back'),
                    ],
                ],
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            );
            break;

        /* ── Save field alignment for one side ────────────────────── */

        case 'save_fields':
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                http_response_code(405);
                header('Allow: POST');
                exit;
            }
            $designId = filter_var($_POST['design_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 0;
            $side = idcd_valid_side($_POST['side'] ?? '');
            $decoded = json_decode((string)($_POST['fields'] ?? ''), true);
            if (!is_array($decoded)) {
                throw new DomainException('Field layout must be a JSON object.');
            }
            $fields = IdCardDesignService::sanitizeFields($decoded);
            idcd_design($conn, $designId);

            $column = idcd_fields_column($side);
            $json = json_encode($fields, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $stmt = $conn->prepare('UPDATE id_card_designs SET ' . $column . ' = ? WHERE id = ?');
            if (!$stmt) {
                throw new RuntimeException('Could not save the field layout.');
            }
            $stmt->bind_param('si', $json, $designId);
            if (!$stmt->execute()) {
                $stmt->close();
                throw new RuntimeException('Could not save the field layout.');
            }
            $stmt->close();

            SecurityAuditService::record(
                $conn,
                'ID Card Design Fields Saved',
                ['side' => $side, 'fields' => count($fields)],
                'id_card_design',
                $designId
            );
            echo json_encode(
                ['status' => 'success', 'message' => 'Field layout saved.', 'fields' => $fields],
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            );
            break;

        /* ── Upload artwork (front/back) ──────────────────────────── */

        case 'upload_artwork':
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                http_response_code(405);
                header('Allow: POST');
                exit;
            }
            $designId = filter_var($_POST['design_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 0;
            $side = idcd_valid_side($_POST['side'] ?? '');
            $design = idcd_design($conn, $designId);

            if (!isset($_FILES['file'])) {
                throw new DomainException('No image file was received. Please select a PNG, JPG, or WebP file.');
            }
            $file = $_FILES['file'];
            $errCode = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
            if ($errCode !== UPLOAD_ERR_OK) {
                $errMsgs = [
                    UPLOAD_ERR_INI_SIZE   => 'File exceeds the server upload limit (' . (ini_get('upload_max_filesize') ?: '2M') . '). Please use a smaller image.',
                    UPLOAD_ERR_FORM_SIZE  => 'File exceeds the 5 MB form size limit.',
                    UPLOAD_ERR_PARTIAL    => 'Upload was interrupted before completion. Please try again.',
                    UPLOAD_ERR_NO_FILE    => 'Please select an image file to upload.',
                    UPLOAD_ERR_TMP_DIR    => 'Server temporary upload folder is missing. Contact hosting support.',
                    UPLOAD_ERR_CANT_WRITE => 'Server could not write the uploaded file to temporary storage.',
                    UPLOAD_ERR_EXTENSION  => 'Upload was blocked by a server PHP extension.',
                ];
                throw new DomainException($errMsgs[$errCode] ?? ('Upload failed (code ' . $errCode . ').'));
            }
            $tmpPath = (string)($file['tmp_name'] ?? '');
            if ($tmpPath === '' || !is_uploaded_file($tmpPath)) {
                throw new DomainException('Invalid file upload. Please try again.');
            }

            // Validation (MIME + ratio + size) and resize/store live in the
            // service so the contract is test-pinned in one place.
            $info = IdCardDesignService::validateArtwork($tmpPath);
            $newPath = IdCardDesignService::storeArtwork($tmpPath, $designId, $side, $info['mime']);

            $column = idcd_image_column($side);
            $stmt = $conn->prepare('UPDATE id_card_designs SET ' . $column . ' = ? WHERE id = ?');
            if (!$stmt) {
                IdCardDesignService::deleteArtwork($newPath);
                throw new RuntimeException('Could not record the artwork path.');
            }
            $stmt->bind_param('si', $newPath, $designId);
            if (!$stmt->execute()) {
                $stmt->close();
                IdCardDesignService::deleteArtwork($newPath);
                throw new RuntimeException('Could not record the artwork path.');
            }
            $stmt->close();

            $oldPath = (string)($design[$column] ?? '');
            if ($oldPath !== '' && $oldPath !== $newPath) {
                IdCardDesignService::deleteArtwork($oldPath);
            }

            SecurityAuditService::record(
                $conn,
                'ID Card Design Artwork Uploaded',
                ['side' => $side, 'mime' => $info['mime'], 'width' => $info['width'], 'height' => $info['height']],
                'id_card_design',
                $designId
            );
            echo json_encode(
                [
                    'status' => 'success',
                    'message' => 'Artwork uploaded. Every card using this design now shows it.',
                    'path' => $newPath,
                    'readiness' => IdCardDesignService::readiness($conn),
                ],
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            );
            break;

        /* ── Clear artwork ────────────────────────────────────────── */

        case 'clear_artwork':
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                http_response_code(405);
                header('Allow: POST');
                exit;
            }
            $designId = filter_var($_POST['design_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 0;
            $side = idcd_valid_side($_POST['side'] ?? '');
            $design = idcd_design($conn, $designId);
            $column = idcd_image_column($side);
            $oldPath = (string)($design[$column] ?? '');

            $stmt = $conn->prepare('UPDATE id_card_designs SET ' . $column . ' = NULL WHERE id = ?');
            if (!$stmt) {
                throw new RuntimeException('Could not clear the artwork.');
            }
            $stmt->bind_param('i', $designId);
            if (!$stmt->execute()) {
                $stmt->close();
                throw new RuntimeException('Could not clear the artwork.');
            }
            $stmt->close();
            IdCardDesignService::deleteArtwork($oldPath);

            SecurityAuditService::record(
                $conn,
                'ID Card Design Artwork Cleared',
                ['side' => $side],
                'id_card_design',
                $designId
            );
            echo json_encode(
                [
                    'status' => 'success',
                    'message' => 'Artwork cleared.',
                    'readiness' => IdCardDesignService::readiness($conn),
                ],
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            );
            break;

        /* ── Map staff positions to this design (leadership) ──────── */

        case 'save_positions':
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                http_response_code(405);
                header('Allow: POST');
                exit;
            }
            $designId = filter_var($_POST['design_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 0;
            idcd_design($conn, $designId);

            $raw = $_POST['position_ids'] ?? [];
            if (!is_array($raw)) {
                throw new DomainException('Invalid position list.');
            }
            $ids = [];
            foreach ($raw as $value) {
                $n = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                if ($n !== false) {
                    $ids[$n] = $n;
                }
            }
            $ids = array_values($ids);
            if (count($ids) > 500) {
                throw new DomainException('Too many positions selected (maximum 500).');
            }

            if ($ids !== []) {
                $placeholders = implode(',', array_fill(0, count($ids), '?'));
                $sql = 'SELECT id FROM staff_positions WHERE is_active = 1 AND id IN (' . $placeholders . ')';
                $stmt = $conn->prepare($sql);
                if (!$stmt) {
                    throw new RuntimeException('Could not verify the selected positions.');
                }
                $types = str_repeat('i', count($ids));
                $refs = [];
                foreach ($ids as $i => $value) {
                    $refs[] = &$ids[$i];
                }
                $stmt->bind_param($types, ...$refs);
                $stmt->execute();
                $found = $stmt->get_result()->num_rows;
                $stmt->close();
                if ($found !== count($ids)) {
                    throw new DomainException('One or more positions are not active.');
                }
            }

            $conn->begin_transaction();
            try {
                $del = $conn->prepare(
                    "DELETE FROM id_card_design_rules WHERE design_id = ? AND rule_type = 'position'"
                );
                if (!$del) {
                    throw new RuntimeException('Could not replace the position mapping.');
                }
                $del->bind_param('i', $designId);
                if (!$del->execute()) {
                    $del->close();
                    throw new RuntimeException('Could not replace the position mapping.');
                }
                $del->close();

                if ($ids !== []) {
                    $ins = $conn->prepare(
                        "INSERT INTO id_card_design_rules (design_id, rule_type, position_id)
                         VALUES (?, 'position', ?)"
                    );
                    if (!$ins) {
                        throw new RuntimeException('Could not save the position mapping.');
                    }
                    foreach ($ids as $pid) {
                        $ins->bind_param('ii', $designId, $pid);
                        if (!$ins->execute()) {
                            $ins->close();
                            throw new RuntimeException('Could not save the position mapping.');
                        }
                    }
                    $ins->close();
                }
                $conn->commit();
            } catch (Throwable $txError) {
                try {
                    $conn->rollback();
                } catch (Throwable $ignored) {
                    // connection may already be unusable; rethrow the cause
                }
                throw $txError;
            }

            SecurityAuditService::record(
                $conn,
                'ID Card Design Positions Mapped',
                ['count' => count($ids)],
                'id_card_design',
                $designId
            );
            echo json_encode(
                ['status' => 'success', 'message' => 'Position mapping saved.', 'count' => count($ids)],
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            );
            break;

        /* ── Activate / deactivate ────────────────────────────────── */

        case 'set_active':
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                http_response_code(405);
                header('Allow: POST');
                exit;
            }
            $designId = filter_var($_POST['design_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 0;
            $design = idcd_design($conn, $designId);
            $active = ((int)($_POST['is_active'] ?? 0) !== 0) ? 1 : 0;
            // Deactivating the default design must not leave a dangling default.
            $isDefault = ($active === 0 && (int)$design['is_default'] === 1) ? 0 : (int)$design['is_default'];

            $stmt = $conn->prepare('UPDATE id_card_designs SET is_active = ?, is_default = ? WHERE id = ?');
            if (!$stmt) {
                throw new RuntimeException('Could not update the design.');
            }
            $stmt->bind_param('iii', $active, $isDefault, $designId);
            if (!$stmt->execute()) {
                $stmt->close();
                throw new RuntimeException('Could not update the design.');
            }
            $stmt->close();

            SecurityAuditService::record(
                $conn,
                $active === 1 ? 'ID Card Design Activated' : 'ID Card Design Deactivated',
                ['is_active' => $active],
                'id_card_design',
                $designId
            );
            echo json_encode(
                [
                    'status' => 'success',
                    'message' => $active === 1 ? 'Design activated.' : 'Design deactivated.',
                    'readiness' => IdCardDesignService::readiness($conn),
                ],
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            );
            break;

        /* ── Default design (resolver step 4) ─────────────────────── */

        case 'set_default':
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                http_response_code(405);
                header('Allow: POST');
                exit;
            }
            $designId = filter_var($_POST['design_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 0;
            $design = idcd_design($conn, $designId);
            if ((int)$design['is_active'] !== 1) {
                throw new DomainException('Cannot make an inactive design the default.');
            }

            $clear = $conn->prepare('UPDATE id_card_designs SET is_default = 0 WHERE is_default = 1 AND id <> ?');
            if (!$clear) {
                throw new RuntimeException('Could not set the default design.');
            }
            $clear->bind_param('i', $designId);
            $clear->execute();
            $clear->close();

            $set = $conn->prepare('UPDATE id_card_designs SET is_default = 1 WHERE id = ?');
            if (!$set) {
                throw new RuntimeException('Could not set the default design.');
            }
            $set->bind_param('i', $designId);
            if (!$set->execute()) {
                $set->close();
                throw new RuntimeException('Could not set the default design.');
            }
            $set->close();

            SecurityAuditService::record(
                $conn,
                'ID Card Design Set Default',
                [],
                'id_card_design',
                $designId
            );
            echo json_encode(['status' => 'success', 'message' => 'Default design updated.'], JSON_UNESCAPED_UNICODE);
            break;

        default:
            echo json_encode(['status' => 'error', 'message' => 'Unknown action: ' . $action]);
    }
} catch (DomainException $error) {
    http_response_code(422);
    // DomainException messages are authored above and safe to surface
    // (same $safeMessage pattern as api_communication / api_education).
    $safeMessage = $error->getMessage();
    echo json_encode(['status' => 'error', 'message' => $safeMessage], JSON_UNESCAPED_UNICODE);
} catch (Throwable $error) {
    reportInternalError('ID Card Designs API error: ' . $action, $error);
    echo json_encode(['status' => 'error', 'message' => 'Unable to complete the ID card design request.'], JSON_UNESCAPED_UNICODE);
}
