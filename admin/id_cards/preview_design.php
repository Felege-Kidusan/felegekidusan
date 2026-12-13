<?php
/**
 * FILE: /admin/id_cards/preview_design.php
 *
 * ID Card Designs v2 — draft renderer for the editor canvas (plan §8.2).
 * Session/role gated like preview.php; renders the SAME
 * id_card_design_renderer.php the real card uses, with SAMPLE data only
 * (no member PII) and the editor's draft field geometry, so what the
 * admin aligns is byte-for-byte the markup that prints.
 *
 * POST: design_id, side (front|back), fields (JSON draft, optional).
 * Responds with an HTML fragment (the card div(s)) for innerHTML injection.
 */
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../backend/services/IdCardLayout.php';
require_once __DIR__ . '/../backend/services/IdCardDesignService.php';
require_once __DIR__ . '/id_card_design_renderer.php';

$role = (string)($_SESSION['admin_role'] ?? '');
if (!in_array($role, ['super_admin', 'school_admin'], true)) {
    http_response_code(403);
    echo 'Not allowed.';
    exit;
}

$side = ($_REQUEST['side'] ?? 'front') === 'back' ? 'back' : 'front';
$designId = filter_var($_REQUEST['design_id'] ?? null, FILTER_VALIDATE_INT, [
    'options' => ['min_range' => 1],
]) ?: 0;
if ($designId === 0) {
    http_response_code(422);
    echo 'Unknown design.';
    exit;
}

$statement = $conn->prepare('SELECT * FROM id_card_designs WHERE id = ? LIMIT 1');
$statement->bind_param('i', $designId);
$statement->execute();
$design = $statement->get_result()->fetch_assoc();
$statement->close();
if (!$design) {
    http_response_code(404);
    echo 'Unknown design.';
    exit;
}

// Draft geometry (sanitized with the exact production rules) — when the
// editor sends nothing we fall back to stored fields, then to defaults.
$idDesignFields = null;
$rawDraft = $_REQUEST['fields'] ?? null;
if (is_string($rawDraft) && $rawDraft !== '') {
    $decodedDraft = json_decode($rawDraft, true);
    if (!is_array($decodedDraft)) {
        http_response_code(422);
        echo 'Field layout must be a JSON object.';
        exit;
    }
    $idDesignFields = IdCardDesignService::sanitizeFields($decodedDraft);
}

// ── Sample member + context (dummy set from preview.php; no real PII) ──
$member = [
    'gender' => 'male',
    'member_code' => 'A-76392',
    'phone_number' => '+251911000000',
    'address' => 'Addis Ababa, Bole',
    'student_photo_path' => '',
    'qr_code_path' => '',
    'emergency_name' => 'መስፍን ታደሰ',
    'emergency_phone' => '+251922000000',
];
$layout = \App\Services\IdCardLayout::load($conn);
$idDesignCtx = [
    'full_name' => 'መስፍን መስፍን መስፍን',
    'christian_name' => 'መስፍን',
    'age' => '18',
    'issue_eth' => 'ሰኔ 12 ቀን 2018 ዓ.ም',
    'expiry_eth' => 'ሰኔ 12 ቀን 2022 ዓ.ም',
    'config' => [
        'logo' => \App\Services\BrandingAssetService::assetUrl($conn, 'logo', '', true),
        'seal' => \App\Services\BrandingAssetService::assetUrl($conn, 'seal', '', true),
        'sig_head' => \App\Services\BrandingAssetService::assetUrl($conn, 'sig_head', '', true),
        'sig_admin' => \App\Services\BrandingAssetService::assetUrl($conn, 'sig_admin', '', true),
    ],
    'layout' => $layout,
];

// Legacy-back fallback (D2) reads these template variables directly.
$issueDateEth = $idDesignCtx['issue_eth'];
$expiryDateEth = $idDesignCtx['expiry_eth'];

$idDesignSide = $side;
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
include __DIR__ . '/id_card_design_renderer.php';
