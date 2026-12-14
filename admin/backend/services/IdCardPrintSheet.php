<?php
/**
 * FILE: /admin/backend/services/IdCardPrintSheet.php
 *
 * ID Card Printing System — ONE source of truth for sheet geometry
 * (docs/ID_CARD_PRINT_SYSTEM_PLAN.md §2.1) plus the pure per-design
 * distribution used by the Analytics tab.
 *
 * Why geometry lives here: the Print tab receives layout() as JSON at
 * page render, the API re-emits it (action=sheet_layout), and the tests
 * pin the same constants — the browser can never print a grid the
 * server did not agree to.
 *
 * The math, in one place:
 *   grid  = COLS×TRIM_W + (COLS−1)×GUTTER  ×  ROWS×TRIM_H + (ROWS−1)×GUTTER
 *         = 173.7 × 280.0 mm
 *   margins = (PAGE − grid) / 2            = 18.15 × 8.5 mm
 *   (≥ the ~3 mm unprintable edge of inkjet printers; requires the
 *    "Margins: None" print setting — see OPERATIONS §8.5.)
 *   art box = trim grown by bleed on every side, centered on trim —
 *   a ±bleed cut drift never shows white.
 *
 * Canvas pin: CANVAS_W×CANVAS_H = CR80 at exactly 300 DPI
 * (85.6 mm × 300 / 25.4 = 1011.0 px), so scale-1 html2canvas capture
 * lands on print resolution with no resampling.
 */
declare(strict_types=1);

namespace App\Services;

final class IdCardPrintSheet
{
    /* ── Page (A4 portrait, millimetres) ─────────────────────────── */
    public const PAGE_W = 210.0;
    public const PAGE_H = 297.0;

    /* ── Card trim (CR80 / ISO 7810 ID-1) ────────────────────────── */
    public const TRIM_W = 85.6;
    public const TRIM_H = 54.0;

    /* ── Grid: 2 columns × 5 rows, one ROW per member ────────────── */
    public const COLS = 2;
    public const ROWS = 5;
    public const MEMBERS_PER_SHEET = 5; // ROWS: one member per row
    public const GUTTER = 2.5;
    public const BLEED_DEFAULT = 1.0;
    public const BLEED_OPTIONS = [0.0, 1.0, 2.0];

    /* ── Renderer canvas = trim @ 300 DPI ────────────────────────── */
    public const CANVAS_W = 1011;
    public const CANVAS_H = 638;
    public const DPI = 300;

    /* ── Batch caps ──────────────────────────────────────────────── */
    public const MAX_MEMBERS_PER_JOB = 150;   // 30 sheets per package
    public const MAX_RENDER_BATCH = 50;       // ids per render_batch call

    /** Members on a full sheet = ROWS (one row per member). */
    public const GRID_W = self::COLS * self::TRIM_W + (self::COLS - 1) * self::GUTTER; // 173.7
    public const GRID_H = self::ROWS * self::TRIM_H + (self::ROWS - 1) * self::GUTTER;  // 280.0
    public const MARGIN_X = (self::PAGE_W - self::GRID_W) / 2; // 18.15
    public const MARGIN_Y = (self::PAGE_H - self::GRID_H) / 2; // 8.5

    /**
     * Clamp a requested bleed onto the supported set (0 / 1 / 2 mm).
     * Anything else falls back to the default — never trust the client.
     */
    public static function bleed(float $requested): float
    {
        foreach (self::BLEED_OPTIONS as $option) {
            if (abs($requested - $option) < 0.001) {
                return $option;
            }
        }
        return self::BLEED_DEFAULT;
    }

    /** A4 sheets needed for N members (partial last sheet allowed). */
    public static function sheetCount(int $memberCount): int
    {
        if ($memberCount <= 0) {
            return 0;
        }
        return (int)ceil($memberCount / self::MEMBERS_PER_SHEET);
    }

    /** 1-based sheet that member index (0-based, job order) sits on. */
    public static function sheetNoForMember(int $index): int
    {
        return intdiv(max(0, $index), self::MEMBERS_PER_SHEET) + 1;
    }

    /** 0..4 row inside that sheet. */
    public static function slotRowForMember(int $index): int
    {
        return max(0, $index) % self::MEMBERS_PER_SHEET;
    }

    /**
     * Full sheet geometry in millimetres — the JSON contract consumed by
     * admin/js/id_card_print.js and pinned by tests.
     *
     * Slot order is row-major: [row0front, row0back, row1front, row1back…].
     * col 0 = FRONT (left), col 1 = BACK (right) — the back is captured
     * mirrored, so flipping the right-hand cut piece left-to-right lands
     * it exactly behind its front.
     *
     * @param float $requestedBleed mm (0 / 1 / 2 — clamped)
     * @return array<string,mixed>
     */
    public static function layout(float $requestedBleed = self::BLEED_DEFAULT): array
    {
        $bleed = self::bleed($requestedBleed);
        $artW = self::TRIM_W + 2 * $bleed;
        $artH = self::TRIM_H + 2 * $bleed;

        $slots = [];
        for ($row = 0; $row < self::ROWS; $row++) {
            for ($col = 0; $col < self::COLS; $col++) {
                $trimX = self::MARGIN_X + $col * (self::TRIM_W + self::GUTTER);
                $trimY = self::MARGIN_Y + $row * (self::TRIM_H + self::GUTTER);
                $slots[] = [
                    'row' => $row,
                    'col' => $col,
                    'side' => $col === 0 ? 'front' : 'back',
                    'trim' => ['x' => round($trimX, 3), 'y' => round($trimY, 3),
                               'w' => self::TRIM_W, 'h' => self::TRIM_H],
                    'art' => ['x' => round($trimX - $bleed, 3), 'y' => round($trimY - $bleed, 3),
                              'w' => round($artW, 3), 'h' => round($artH, 3)],
                ];
            }
        }

        return [
            'page' => ['w' => self::PAGE_W, 'h' => self::PAGE_H],
            'trim' => ['w' => self::TRIM_W, 'h' => self::TRIM_H],
            'cols' => self::COLS,
            'rows' => self::ROWS,
            'members_per_sheet' => self::MEMBERS_PER_SHEET,
            'gutter' => self::GUTTER,
            'margin_x' => self::MARGIN_X,
            'margin_y' => self::MARGIN_Y,
            'grid' => ['w' => self::GRID_W, 'h' => self::GRID_H],
            'bleed' => $bleed,
            'art_w' => round($artW, 3),
            'art_h' => round($artH, 3),
            'canvas' => ['w' => self::CANVAS_W, 'h' => self::CANVAS_H],
            // Footer baseline in the bottom margin (below row-4 art @ bleed).
            'footer_y' => 293.0,
            'slots' => $slots,
        ];
    }

    /* ================================================================
     * ANALYTICS — per-design distribution (pure, no DB)
     * ================================================================ */

    /**
     * Count eligible members per design using the EXACT resolver
     * precedence (IdCardDesignService::resolve, decision D1):
     *   position → honorary → category → default
     *
     * Pure on purpose: the API loads rules + mappings + member rows with
     * three queries (no N+1) and this function proves the counting in
     * unit tests against resolve() semantics.
     *
     * @param array<int,array<string,mixed>> $members rows with keys:
     *        id, member_type, age_group, category_letter (precomputed
     *        via MemberCategory::letterFor — keeps THIS pure of the
     *        age-group normalization rules)
     * @param array<int,array<string,int>> $positionRules ordered by
     *        rule_id ASC: keys rule_id, position_id, design_id
     * @param array<int,array<int>> $memberPositions member_id => position ids
     * @param int|null $honoraryDesignId design of the FIRST honorary rule
     * @param array<string,int> $categoryRules letter => design_id
     * @param int|null $defaultDesignId active design with is_default = 1
     * @return array<int,int> design_id => count; key 0 = unassigned
     *         (no rule matched AND no default configured)
     */
    public static function distribute(
        array $members,
        array $positionRules,
        array $memberPositions,
        ?int $honoraryDesignId,
        array $categoryRules,
        ?int $defaultDesignId
    ): array {
        $counts = [];
        foreach ($members as $member) {
            $designId = 0;

            // 1) POSITION — first matching rule in rule_id order wins.
            $memberId = (int)($member['id'] ?? 0);
            $positions = $memberPositions[$memberId] ?? [];
            foreach ($positionRules as $rule) {
                if (in_array((int)$rule['position_id'], $positions, true)) {
                    $designId = (int)$rule['design_id'];
                    break;
                }
            }

            // 2) HONORARY — membership type beats category.
            if ($designId === 0 && (string)($member['member_type'] ?? '') === 'honorary') {
                $designId = $honoraryDesignId ?? 0;
            }

            // 3) CATEGORY — A/B/C letter (precomputed by the caller).
            if ($designId === 0) {
                $letter = (string)($member['category_letter'] ?? '');
                if ($letter !== '' && isset($categoryRules[$letter])) {
                    $designId = (int)$categoryRules[$letter];
                }
            }

            // 4) DEFAULT — dashboard-chosen fallback.
            if ($designId === 0) {
                $designId = $defaultDesignId ?? 0;
            }

            $counts[$designId] = ($counts[$designId] ?? 0) + 1;
        }
        ksort($counts);
        return $counts;
    }
}
