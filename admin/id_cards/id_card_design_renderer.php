<?php
/**
 * FILE: /admin/id_cards/id_card_design_renderer.php
 *
 * ID Card Designs v2 — the ONE overlay renderer (plan §4.1). Included by:
 *   • view_id_card.php        — real member card (preview + export containers)
 *   • preview_design.php      — editor draft with sample data
 * What you align in the editor is what prints, because both callers run
 * this exact file.
 *
 * Inputs (caller scope):
 *   $design         — id_card_designs row (artwork paths + fields JSON) [required]
 *   $member         — member data: photo, qr, phone, address, emergency, code
 *   $idDesignCtx    — display values: full_name, christian_name, age,
 *                     issue_eth, expiry_eth, config[logo|seal|sig_head|sig_admin],
 *                     layout[...] (gender label derives from $member)
 *   $idDesignSide   — 'both' (default) | 'front' | 'back'
 *   $idDesignFields — optional decoded draft fields for ONE side (editor);
 *                     overrides the stored JSON for that side
 *
 * Contract: every card keeps class "id-card-template" so the existing
 * html2canvas export JS (getExportElement → .id-card-template cards[0]/[1])
 * works unchanged. Canvas is exactly 1011×638 CSS px.
 *
 * Function definitions are guarded (file is included twice per page).
 */
require_once __DIR__ . '/../backend/services/MemberCodeFormat.php';
require_once __DIR__ . '/../backend/services/IdCardDesignService.php';

if (!function_exists('idCardDesignValues')) {
    /**
     * Field-key → display value map for the design overlay. Values are raw;
     * idCardDesignFieldHtml() escapes everything it prints.
     *
     * @param array<string,mixed> $member
     * @param array<string,mixed> $ctx
     * @return array<string,string>
     */
    function idCardDesignValues(array $member, array $ctx): array
    {
        $config = is_array($ctx['config'] ?? null) ? $ctx['config'] : [];
        $layout = is_array($ctx['layout'] ?? null) ? $ctx['layout'] : [];
        $txt = static function (string $key, string $fallback) use ($layout): string {
            $v = trim((string)($layout[$key] ?? ''));
            return $v !== '' ? $v : $fallback;
        };

        // Same gender mapping as id_card_template_layout.php so the overlay
        // label can never disagree with the legacy card.
        $genderLabel = '--';
        $g = strtolower(trim((string)($member['gender'] ?? '')));
        if ($g === 'male' || $g === 'm' || $g === 'ወንድ') {
            $genderLabel = 'ወንድ';
        } elseif ($g === 'female' || $g === 'f' || $g === 'ሴት') {
            $genderLabel = 'ሴት';
        }

        return [
            'photo' => (string)($member['student_photo_path'] ?? ''),
            'full_name' => (string)($ctx['full_name'] ?? ''),
            'christian_name' => (string)($ctx['christian_name'] ?? ''),
            'gender' => $genderLabel,
            'age' => (string)($ctx['age'] ?? '--'),
            'member_code' => (string)($member['member_code'] ?? ''),
            'logo' => (string)($config['logo'] ?? ''),
            'seal' => (string)($config['seal'] ?? ''),
            'sig_head' => (string)($config['sig_head'] ?? ''),
            'sig_admin' => (string)($config['sig_admin'] ?? ''),
            'sig_head_text' => $txt(
                'sig_head_text',
                defined('ID_CARD_SIG_HEAD_AM') ? ID_CARD_SIG_HEAD_AM : 'የሰንበት ት/ቤትቱ ሃላፊ ስምና ፊርማ'
            ),
            'sig_admin_text' => $txt(
                'sig_admin_text',
                defined('ID_CARD_SIG_ADMIN_AM') ? ID_CARD_SIG_ADMIN_AM : 'የደብሩ አስተዳደር ስምና ፊርማ'
            ),
            'phone' => (string)($member['phone_number'] ?? ''),
            'address' => (string)($member['address'] ?? ''),
            'emergency_name' => (string)($member['emergency_name'] ?? '---'),
            'emergency_phone' => (string)($member['emergency_phone'] ?? '---'),
            'issue_date' => (string)($ctx['issue_eth'] ?? ''),
            'expiry_date' => (string)($ctx['expiry_eth'] ?? ''),
            'qr' => (string)($member['qr_code_path'] ?? ''),
            'qr_hint' => 'የመታወቂያውን ትክክለኛነት' . "\n" . 'ለማረጋገጥ ስካን ያድርጉ',
            'foot_back' => $txt(
                'foot_back_text',
                defined('ID_CARD_DISCLAIMER_AM') ? ID_CARD_DISCLAIMER_AM : ''
            ),
        ];
    }
}

if (!function_exists('idCardDesignFieldHtml')) {
    /**
     * One absolutely-positioned field element. All text through
     * htmlspecialchars; member codes through MemberCodeFormat::html.
     *
     * @param array<string,mixed> $cfg sanitized field geometry
     * @param array<string,string> $values
     */
    function idCardDesignFieldHtml(string $key, array $cfg, array $values): string
    {
        $x = (int)($cfg['x'] ?? 0);
        $y = (int)($cfg['y'] ?? 0);
        $style = 'position:absolute;left:' . $x . 'px;top:' . $y . 'px;';
        if (isset($cfg['w'])) {
            $style .= 'width:' . (int)$cfg['w'] . 'px;';
        }
        if (isset($cfg['h'])) {
            $style .= 'height:' . (int)$cfg['h'] . 'px;';
        }
        $value = (string)($values[$key] ?? '');

        // Photo box — dashed outline until a photo exists.
        if ($key === 'photo') {
            $style .= 'background-size:cover;background-position:center top;background-repeat:no-repeat;';
            if ($value !== '') {
                $style .= 'background-image:url(' . htmlspecialchars($value, ENT_QUOTES, 'UTF-8') . ');';
            } else {
                $style .= 'border:2px dashed rgba(0,0,0,.45);';
            }
            return '<div class="id-design-field id-design-photo" data-idc="photo" style="' . $style . '"></div>';
        }

        // QR — real <img crossOrigin> (html2canvas needs it) or a placeholder box.
        if ($key === 'qr') {
            $w = (int)($cfg['w'] ?? 240);
            $h = (int)($cfg['h'] ?? 240);
            $box = 'position:absolute;left:' . $x . 'px;top:' . $y . 'px;width:' . $w . 'px;height:' . $h
                . 'px;background:#fff;display:flex;align-items:center;justify-content:center;overflow:hidden;';
            if ($value !== '') {
                $inner = '<img src="' . htmlspecialchars($value, ENT_QUOTES, 'UTF-8')
                    . '" crossOrigin="anonymous" alt="" style="max-width:calc(100% - 12px);max-height:calc(100% - 12px);"'
                    . ' onerror="this.style.display=\'none\'">';
            } else {
                $inner = '<span style="font-size:14px;font-weight:800;color:#600000;text-align:center;">QR ኮድ አልተፈጠረም</span>';
            }
            return '<div class="id-design-field id-design-qr" data-idc="qr" style="' . $box . '">' . $inner . '</div>';
        }

        // Image overlays (logo/seal/signatures) — skip silently when unset.
        if (in_array($key, ['logo', 'seal', 'sig_head', 'sig_admin'], true)) {
            if ($value === '') {
                return '';
            }
            $style .= 'object-fit:contain;';
            return '<img class="id-design-field" data-idc="' . $key . '" src="'
                . htmlspecialchars($value, ENT_QUOTES, 'UTF-8')
                . '" alt="" style="' . $style . '" onerror="this.style.display=\'none\'">';
        }

        // Text fields.
        $size = max(8, min(120, (int)($cfg['size'] ?? 24)));
        $color = preg_match('/^#[0-9A-Fa-f]{6}$/', (string)($cfg['color'] ?? '')) ? (string)$cfg['color'] : '#111827';
        $align = in_array($cfg['align'] ?? '', ['left', 'center', 'right'], true) ? (string)$cfg['align'] : 'left';
        $weight = ($cfg['weight'] ?? '') === 'bold' ? 'bold' : 'normal';
        $style .= 'font-size:' . $size . 'px;color:' . $color . ';text-align:' . $align . ';font-weight:' . $weight . ';';
        $style .= 'line-height:1.25;word-break:break-word;overflow:hidden;';

        if ($key === 'member_code') {
            $html = \App\Services\MemberCodeFormat::html($value);
        } else {
            $html = htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
            if ($key === 'qr_hint') {
                $html = nl2br($html);
            }
        }
        return '<div class="id-design-field" data-idc="' . $key . '" style="' . $style . '">' . $html . '</div>';
    }
}

if (!function_exists('idCardDesignNotReadyHtml')) {
    /**
     * Professional bilingual "not configured" panel — the ONLY thing
     * shown where a card cannot be rendered yet (no legacy fallback).
     *
     * @param string $variant 'member' (design/artwork not set up for
     *                         this member) | 'back' (back artwork pending)
     */
    function idCardDesignNotReadyHtml(string $variant = 'member'): string
    {
        if ($variant === 'back') {
            $titleEn = 'Back artwork not uploaded yet';
            $bodyEn = 'Printing stays locked until every design has its front and back artwork. '
                . 'The back of this card will appear here once it is uploaded.';
            $titleAm = 'የጀርባ ሥዕል አልተሰቀለም';
            $bodyAm = 'ሁሉም ንድፎች ፊትና ጀርባ ሥዕል እስኪሆኑ ማተም ይቆማል። ሥዕሉ ከተሰቀለ በኋላ ይህ በኋላይታያል።';
        } else {
            $titleEn = 'ID card not configured';
            $bodyEn = 'This member’s ID card design is not ready yet. Once the Super Admin finishes '
                . 'the artwork in Branding → ID Card Designs, the card and printing options will appear here.';
            $titleAm = 'የመታወቂያ ካርድ አልተዘጋጀም';
            $bodyAm = 'የዚህ አባል የመታወቂያ ካርድ ንድፍ እስካሁን አልተዘጋጀም። አስተዳዳሪው በBranding → ID Card Designs '
                . 'ላይ ሥዕሉን ካጠናቀቀ ከዚያ ካርዱና ማተሙ እዚህ ይታያል።';
        }
        $e = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
        return '<div class="idc-notready" style="width:1011px;box-sizing:border-box;padding:64px 72px;'
            . 'background:#fff;border:2px dashed #b91c1c;border-radius:18px;text-align:center;'
            . 'font-family:\'Noto Sans Ethiopic\',sans-serif;color:#111827;">'
            . '<div style="font-size:54px;line-height:1;color:#b91c1c;opacity:.85;">'
            . '<i class="fa-solid fa-id-card-clip"></i></div>'
            . '<div style="font-size:34px;font-weight:900;margin-top:18px;">' . $e($titleEn) . '</div>'
            . '<div style="font-size:19px;line-height:1.55;margin-top:12px;color:#374151;max-width:760px;margin-left:auto;margin-right:auto;">'
            . $e($bodyEn) . '</div>'
            . '<div style="font-size:22px;font-weight:700;margin-top:20px;color:#600000;">' . $e($titleAm) . '</div>'
            . '<div style="font-size:17px;line-height:1.7;margin-top:8px;color:#4b5563;max-width:760px;margin-left:auto;margin-right:auto;">'
            . $e($bodyAm) . '</div>'
            . '<div style="margin-top:22px;font-size:15px;color:#6b7280;">'
            . '<i class="fa-solid fa-arrow-right" style="color:#b91c1c;"></i> '
            . 'Super Admin → Branding → ID Card Designs</div>'
            . '</div>';
    }
}

/* ─────────────────────────── render body ─────────────────────────── */

$idDesignSide = (string)($idDesignSide ?? 'both');
$idDesignSide = in_array($idDesignSide, ['both', 'front', 'back'], true) ? $idDesignSide : 'both';
// Normalize caller inputs BEFORE closures capture them (undefined-variable
// warnings would pollute the page / export clone).
$design = is_array($design ?? null) ? $design : [];
$idDesignFields = is_array($idDesignFields ?? null) ? $idDesignFields : null;
$idDesignValues = idCardDesignValues(
    is_array($member ?? null) ? $member : [],
    is_array($idDesignCtx ?? null) ? $idDesignCtx : []
);

/** @return array<string,array<string,mixed>> */
$idDesignFieldsFor = static function (string $side) use ($design, $idDesignFields, $idDesignSide): array {
    // Draft override applies to the side being edited only.
    if ($idDesignFields !== null && $idDesignSide === $side) {
        return $idDesignFields;
    }
    $stored = \App\Services\IdCardDesignService::fieldsFor($design, $side);
    return $stored !== [] ? $stored : \App\Services\IdCardDesignService::defaultFields($side);
};

$idDesignArt = static function (string $pathKey) use ($design): string {
    $path = trim((string)($design[$pathKey] ?? ''));
    if ($path === '') {
        return '';
    }
    // R2 CDN when configured, local path otherwise.
    $url = \App\Services\IdCardDesignService::artworkPublicUrl($path);
    return htmlspecialchars($url !== '' ? $url : $path, ENT_QUOTES, 'UTF-8');
};

$idDesignLocal = static function (string $pathKey) use ($design): string {
    $path = trim((string)($design[$pathKey] ?? ''));
    return $path !== '' ? htmlspecialchars($path, ENT_QUOTES, 'UTF-8') : '';
};

// Browser-side safety net: when the display URL is not the file on
// this server (CDN), an onerror swap loads the local copy — a broken
// image can never reach the screen (and exports pre-swap to local in
// the view's onclone, keeping the canvas same-origin).
$idDesignFallback = static function (string $display, string $local): string {
    if ($display === '' || $local === '' || $display === $local) {
        return '';
    }
    return ' data-local="' . $local . '"'
        . ' onerror="this.onerror=null;this.src=this.getAttribute(\'data-local\');"';
};

/** @param array<string,array<string,mixed>> $fields */
$idDesignOverlay = static function (array $fields, array $values): string {
    $html = '';
    foreach ($fields as $key => $cfg) {
        if (!is_array($cfg) || empty($cfg['enabled'])) {
            continue;
        }
        $html .= idCardDesignFieldHtml((string)$key, $cfg, $values);
    }
    return $html;
};

if ($idDesignSide !== 'back') {
    $art = $idDesignArt('front_image_path');
    echo '<div class="id-card-template id-design id-front" style="position:relative;width:1011px;height:638px;overflow:hidden;">';
    if ($art !== '') {
        echo '<img class="id-design-art" src="' . $art . '"'
            . $idDesignFallback($art, $idDesignLocal('front_image_path')) . ' alt=""'
            . ' style="position:absolute;left:0;top:0;width:1011px;height:638px;display:block;">';
    } else {
        echo '<div style="position:absolute;left:0;top:0;width:1011px;height:638px;background:#f3e6c4;"></div>';
    }
    echo $idDesignOverlay($idDesignFieldsFor('front'), $idDesignValues);
    echo '</div>';
}

if ($idDesignSide !== 'front') {
    $art = $idDesignArt('back_image_path');
    if ($art !== '') {
        echo '<div class="id-card-template id-design id-back" style="position:relative;width:1011px;height:638px;overflow:hidden;">';
        echo '<img class="id-design-art" src="' . $art . '"'
            . $idDesignFallback($art, $idDesignLocal('back_image_path')) . ' alt=""'
            . ' style="position:absolute;left:0;top:0;width:1011px;height:638px;display:block;">';
        echo $idDesignOverlay($idDesignFieldsFor('back'), $idDesignValues);
        echo '</div>';
    } else {
        // No legacy fallback: a professional bilingual panel explains
        // that the back artwork is still pending (prints stay locked).
        echo idCardDesignNotReadyHtml('back');
    }
}
