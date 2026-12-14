"""ID card PRINTING system — batch A4 sheets + tracking + Analytics.

Plan: docs/ID_CARD_PRINT_SYSTEM_PLAN.md (approved 2026-12-14).
Scope decisions (owner): same-page pairs (front|mirrored back on one
sheet), full A4 PVC sheets cut by hand, full tracking + Analytics tab,
tabs inside the existing HR ID-card section only.

  MIG-01  sql/111 is unique-numbered, non-destructive, idempotent
  MIG-02  members stamp + job tables with FKs, manifest shape
  GEO-01  geometry constants are the locked contract (CR80 @300 DPI)
  GEO-02  layout() harness: grid fits A4, margins printable, 10 slots,
          front col0 / back col1, bleed grows every edge, art never
          touches a neighbour's trim, partial-sheet helpers
  DIST-01 distribute() harness: position → honorary → category →
          default precedence with rule-order tie-breaks (pure, no DB)
  API-01  session + three ID-card roles + CSRF before the switch
  API-02  five actions; DomainException 422 / Throwable 500, no leak
  API-03  render_batch gates on readiness + printable-members SQL
  API-04  mark_printed: transaction, audit, sheet/slot manifest rows
  API-05  members action is PaginatedList-compatible + bound filters
  RND-01  fragments reuse the ONE renderer, local paths only, QR heal
  JS-01   capture at scale 1 (300 DPI), mirrored back, jsPDF mm/A4,
          lazy CDN with the viewer's SRI, dcAsk (no confirm/prompt)
  UI-01   three tabs in section-idcards, Directory markup preserved
  RBAC-01 ROLE_MAP grants api_id_card_print.php to the three roles
  DOC-01  OPERATIONS §8.5 runbook + DATABASE.md migration 111 + plan
  PHP-01  lint all new files; layout/distribute harness passes
"""

import os
import re
import shutil
import subprocess
import tempfile
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
PHP = shutil.which("php")
NODE = shutil.which("node")


def rd(rel: str) -> str:
    return (ROOT / rel).read_text(encoding="utf-8")


class PrintMigrationTests(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.sql = rd("sql/111_id_card_print_jobs.sql")

    # ── MIG-01 ──────────────────────────────────────────────────────
    def test_migration_numbering_is_clean(self):
        proc = subprocess.run(
            ["python3", str(ROOT / "scripts/check_migration_numbering.py")],
            capture_output=True, text=True, cwd=str(ROOT),
        )
        self.assertEqual(proc.returncode, 0, proc.stdout + proc.stderr)

    def test_migration_is_non_destructive(self):
        for banned in ("TRUNCATE", "DELETE FROM", "DROP TABLE", "DROP DATABASE"):
            self.assertNotIn(banned, self.sql)

    def test_migration_is_idempotent(self):
        self.assertEqual(self.sql.count("CREATE TABLE IF NOT EXISTS"), 2)
        # Guarded ALTER: information_schema probe + IF(...) + PREPARE.
        self.assertIn("information_schema.columns", self.sql)
        self.assertIn("SET @sql := IF(@has = 0,", self.sql)
        self.assertIn("PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;", self.sql)
        self.assertIn("SET @db := DATABASE();", self.sql)

    # ── MIG-02 ──────────────────────────────────────────────────────
    def test_member_stamp_column(self):
        self.assertIn("ADD COLUMN `id_card_printed_at` DATETIME NULL DEFAULT NULL", self.sql)
        self.assertIn("AFTER `id_card_generated_at`", self.sql)

    def test_job_and_manifest_tables(self):
        self.assertIn("CREATE TABLE IF NOT EXISTS `id_card_print_jobs`", self.sql)
        self.assertIn("CREATE TABLE IF NOT EXISTS `id_card_print_job_members`", self.sql)
        self.assertIn("`printed_by` INT UNSIGNED NOT NULL", self.sql)
        self.assertIn("`sheet_count` INT UNSIGNED NOT NULL DEFAULT 0", self.sql)
        self.assertIn("`bleed_mm` DECIMAL(3,1) NOT NULL DEFAULT 1.0", self.sql)
        self.assertIn("`sheet_no` INT UNSIGNED NOT NULL", self.sql)
        self.assertIn("`slot_row` TINYINT UNSIGNED NOT NULL", self.sql)
        self.assertIn("PRIMARY KEY (`job_id`, `member_id`)", self.sql)
        self.assertIn(
            "REFERENCES `members` (`id`) ON DELETE CASCADE", self.sql
        )
        self.assertIn(
            "REFERENCES `id_card_print_jobs` (`id`) ON DELETE CASCADE", self.sql
        )
        # No backfill: the feature starts with NULL print dates.
        self.assertNotIn("UPDATE members SET id_card_printed_at", self.sql)


class PrintGeometryTests(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.svc = rd("admin/backend/services/IdCardPrintSheet.php")

    # ── GEO-01: locked constants ────────────────────────────────────
    def test_geometry_constants(self):
        for pin in (
            "public const PAGE_W = 210.0;",
            "public const PAGE_H = 297.0;",
            "public const TRIM_W = 85.6;",
            "public const TRIM_H = 54.0;",
            "public const COLS = 2;",
            "public const ROWS = 5;",
            "public const MEMBERS_PER_SHEET = 5;",
            "public const GUTTER = 2.5;",
            "public const BLEED_DEFAULT = 1.0;",
            "public const CANVAS_W = 1011;",
            "public const CANVAS_H = 638;",
            "public const DPI = 300;",
            "public const MAX_MEMBERS_PER_JOB = 150;",
            "public const MAX_RENDER_BATCH = 50;",
        ):
            self.assertIn(pin, self.svc)

    def test_derived_grid_math_is_pinned(self):
        # 2×85.6 + 2.5 = 173.7 ; 5×54 + 4×2.5 = 280 ; centered margins.
        self.assertIn(
            "public const GRID_W = self::COLS * self::TRIM_W + (self::COLS - 1) * self::GUTTER; // 173.7",
            self.svc,
        )
        self.assertIn(
            "public const GRID_H = self::ROWS * self::TRIM_H + (self::ROWS - 1) * self::GUTTER;  // 280.0",
            self.svc,
        )
        self.assertIn("public const MARGIN_X = (self::PAGE_W - self::GRID_W) / 2; // 18.15", self.svc)
        self.assertIn("public const MARGIN_Y = (self::PAGE_H - self::GRID_H) / 2; // 8.5", self.svc)
        # Canvas ↔ trim @ 300 DPI: 85.6 mm × 300 / 25.4 = 1011.02 px → 1011;
        # 54.0 mm × 300 / 25.4 = 637.80 px → 638 (the pinned canvas height).
        self.assertEqual(round(85.6 * 300 / 25.4), 1011)
        self.assertEqual(round(54.0 * 300 / 25.4), 638)

    def test_back_is_the_right_column_contract(self):
        self.assertIn("'side' => $col === 0 ? 'front' : 'back',", self.svc)


class PrintGeometryHarnessTests(unittest.TestCase):
    """GEO-02: behavioural layout checks (runs where php-cli exists)."""

    HARNESS = r"""<?php
require '%(root)s/admin/backend/services/IdCardPrintSheet.php';
use App\Services\IdCardPrintSheet;
$ok = true;
function chk($c, $m){ global $ok; if(!$c){ $ok=false; echo "FAIL: $m\n"; } }

foreach ([0.0, 1.0, 2.0] as $b) {
    $L = IdCardPrintSheet::layout($b);
    chk(abs($L['margin_x'] * 2 + $L['grid']['w'] - 210) < 0.001, "grid fills width b=$b");
    chk(abs($L['margin_y'] * 2 + $L['grid']['h'] - 297) < 0.001, "grid fills height b=$b");
    chk($L['margin_x'] >= 3 && $L['margin_y'] >= 3, "margins printable b=$b");
    chk(count($L['slots']) === 10, "ten slots b=$b");
    foreach ([0, 1, 2, 3, 4] as $row) {
        $f = $L['slots'][$row * 2]; $k = $L['slots'][$row * 2 + 1];
        chk($f['col'] === 0 && $f['side'] === 'front', "row $row front is left");
        chk($k['col'] === 1 && $k['side'] === 'back', "row $row back is right");
        chk(abs($f['trim']['y'] - $k['trim']['y']) < 0.001, "row $row shares y");
    }
    foreach ($L['slots'] as $i => $s) {
        chk($s['art']['w'] >= $s['trim']['w'] + 2 * $b - 0.001, "art width grows b=$b slot $i");
        chk($s['art']['h'] >= $s['trim']['h'] + 2 * $b - 0.001, "art height grows b=$b slot $i");
        // bleed box centred on trim
        chk(abs(($s['art']['x'] + $s['art']['w'] / 2) - ($s['trim']['x'] + $s['trim']['w'] / 2)) < 0.01, "art x centred slot $i");
        chk(abs(($s['art']['y'] + $s['art']['h'] / 2) - ($s['trim']['y'] + $s['trim']['h'] / 2)) < 0.01, "art y centred slot $i");
        // inside the page
        chk($s['art']['x'] >= 0 && $s['art']['x'] + $s['art']['w'] <= 210.001, "art in page x slot $i");
        chk($s['art']['y'] >= 0 && $s['art']['y'] + $s['art']['h'] <= 297.001, "art in page y slot $i");
        // art must never cover ANOTHER slot's trim line (bleeds may
        // overlap each other in the gutter, never the cut rectangle)
        foreach ($L['slots'] as $j => $t) {
            if ($i === $j) continue;
            $ox = min($s['art']['x'] + $s['art']['w'], $t['trim']['x'] + $t['trim']['w']) - max($s['art']['x'], $t['trim']['x']);
            $oy = min($s['art']['y'] + $s['art']['h'], $t['trim']['y'] + $t['trim']['h']) - max($s['art']['y'], $t['trim']['y']);
            chk(!($ox > 0.001 && $oy > 0.001), "art $i must not cover trim $j (b=$b)");
        }
    }
}

// clamp + sheet math
chk(IdCardPrintSheet::bleed(1.5) === 1.0, "bleed clamp 1.5 -> default set");
chk(IdCardPrintSheet::bleed(9.0) === 1.0, "bleed clamp 9 -> default");
chk(IdCardPrintSheet::bleed(0.0) === 0.0 && IdCardPrintSheet::bleed(2.0) === 2.0, "bleed keeps valid");
chk(IdCardPrintSheet::sheetCount(0) === 0, "no members no sheets");
chk(IdCardPrintSheet::sheetCount(1) === 1 && IdCardPrintSheet::sheetCount(5) === 1, "5 = one sheet");
chk(IdCardPrintSheet::sheetCount(6) === 2 && IdCardPrintSheet::sheetCount(150) === 30, "cap 30 sheets");
chk(IdCardPrintSheet::sheetNoForMember(0) === 1 && IdCardPrintSheet::slotRowForMember(0) === 0, "idx0");
chk(IdCardPrintSheet::sheetNoForMember(4) === 1 && IdCardPrintSheet::slotRowForMember(4) === 4, "idx4");
chk(IdCardPrintSheet::sheetNoForMember(5) === 2 && IdCardPrintSheet::slotRowForMember(5) === 0, "idx5");
chk(IdCardPrintSheet::sheetNoForMember(149) === 30 && IdCardPrintSheet::slotRowForMember(149) === 4, "idx149");

// canvas pin inside the service matches the constant contract
chk(IdCardPrintSheet::CANVAS_W === 1011 && IdCardPrintSheet::CANVAS_H === 638, "canvas");
chk(IdCardPrintSheet::MEMBERS_PER_SHEET === IdCardPrintSheet::ROWS, "row per member");

echo $ok ? "ALL CHECKS PASSED\n" : "SOME CHECKS FAILED\n";
"""

    @unittest.skipUnless(PHP, "php-cli is required")
    def test_layout_harness(self):
        with tempfile.NamedTemporaryFile(
            "w", suffix=".php", delete=False, encoding="utf-8"
        ) as fh:
            fh.write(self.HARNESS % {"root": str(ROOT)})
            path = fh.name
        try:
            proc = subprocess.run(
                [PHP, path], capture_output=True, text=True, cwd=str(ROOT), timeout=60
            )
        finally:
            os.unlink(path)
        self.assertEqual(proc.returncode, 0, proc.stdout + proc.stderr)
        self.assertIn("ALL CHECKS PASSED", proc.stdout)
        self.assertNotIn("FAIL:", proc.stdout)


class PrintDistributionTests(unittest.TestCase):
    """DIST-01: the Analytics distribution mirrors resolve() precedence."""

    @classmethod
    def setUpClass(cls):
        cls.svc = rd("admin/backend/services/IdCardPrintSheet.php")
        cls.design_svc = rd("admin/backend/services/IdCardDesignService.php")

    def test_distribute_is_pure_and_precedence_ordered(self):
        body = self.svc.split("function distribute(", 1)[1]
        # No DB inside the pure function.
        for banned in ("$conn", "mysqli", "SELECT ", "->query"):
            self.assertNotIn(banned, body, banned)
        # The four steps in documented order.
        pos = body.index("// 1) POSITION")
        hon = body.index("// 2) HONORARY")
        cat = body.index("// 3) CATEGORY")
        dft = body.index("// 4) DEFAULT")
        self.assertLess(pos, hon)
        self.assertLess(hon, cat)
        self.assertLess(cat, dft)
        # resolve() in the service keeps the same documented order.
        self.assertIn("position → honorary → category → default", self.design_svc)

    HARNESS = r"""<?php
require '%(root)s/admin/backend/services/IdCardPrintSheet.php';
use App\Services\IdCardPrintSheet;
$ok = true;
function chk($c, $m){ global $ok; if(!$c){ $ok=false; echo "FAIL: $m\n"; } }

$members = [
  ['id' => 1, 'member_type' => 'regular',   'category_letter' => 'A'],  // position hit
  ['id' => 2, 'member_type' => 'honorary',  'category_letter' => 'A'],  // honorary beats category
  ['id' => 3, 'member_type' => 'regular',   'category_letter' => 'B'],  // category
  ['id' => 4, 'member_type' => 'regular',   'category_letter' => 'C'],  // no C rule -> default
  ['id' => 5, 'member_type' => 'regular',   'category_letter' => ''],   // no letter -> default
  ['id' => 6, 'member_type' => 'regular',   'category_letter' => 'A'],  // first position rule wins
];
$positionRules = [
  ['rule_id' => 1, 'position_id' => 10, 'design_id' => 50],
  ['rule_id' => 2, 'position_id' => 11, 'design_id' => 60],
];
$memberPositions = [
  1 => [10],
  6 => [10, 11],   // both match; rule_id order must pick design 50
];
$counts = IdCardPrintSheet::distribute($members, $positionRules, $memberPositions, 4, ['A'=>1,'B'=>2], 9);
chk($counts[50] === 2, "position rules (incl. first-rule tie-break) -> 2");
chk($counts[4] === 1, "honorary beats category -> 1");
chk($counts[2] === 1, "category -> 1");
chk($counts[9] === 2, "default catches letter C + empty letter -> 2");
chk(($counts[0] ?? 0) === 0, "default configured -> nobody unassigned");
chk(array_sum($counts) === count($members), "everyone counted exactly once");

// no default configured -> unassigned
$counts2 = IdCardPrintSheet::distribute($members, [], [], null, [], null);
chk(($counts2[0] ?? 0) === count($members), "no rules at all -> all unassigned");

// inactive-design filtering happens in the API, not here: rule order only
$counts3 = IdCardPrintSheet::distribute(
  [['id'=>9,'member_type'=>'honorary','category_letter'=>'']],
  [], [], 7, [], null);
chk($counts3[7] === 1, "honorary-only membership");

echo $ok ? "ALL CHECKS PASSED\n" : "SOME CHECKS FAILED\n";
"""

    @unittest.skipUnless(PHP, "php-cli is required")
    def test_distribute_harness(self):
        with tempfile.NamedTemporaryFile(
            "w", suffix=".php", delete=False, encoding="utf-8"
        ) as fh:
            fh.write(self.HARNESS % {"root": str(ROOT)})
            path = fh.name
        try:
            proc = subprocess.run(
                [PHP, path], capture_output=True, text=True, cwd=str(ROOT), timeout=60
            )
        finally:
            os.unlink(path)
        self.assertEqual(proc.returncode, 0, proc.stdout + proc.stderr)
        self.assertIn("ALL CHECKS PASSED", proc.stdout)
        self.assertNotIn("FAIL:", proc.stdout)


class PrintApiTests(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.api = rd("admin/api_id_card_print.php")

    # ── API-01: security posture ────────────────────────────────────
    def test_auth_and_role_chain(self):
        self.assertIn("empty($_SESSION['admin_id'])", self.api)
        self.assertIn(
            "in_array($userRole, ['super_admin', 'school_admin', 'hr_dept'], true)", self.api
        )
        self.assertIn("require_once __DIR__ . '/config.php';", self.api)
        self.assertIn("if (!validateCsrf($_POST['csrf_token'] ?? ''))", self.api)

    def test_csrf_sits_before_the_action_switch(self):
        self.assertLess(self.api.index("validateCsrf("), self.api.index("switch ($action)"))

    # ── API-02: action surface + error mapping ──────────────────────
    def test_five_actions_exist(self):
        for action in (
            "case 'stats'",
            "case 'sheet_layout'",
            "case 'members'",
            "case 'render_batch'",
            "case 'mark_printed'",
        ):
            self.assertIn(action, self.api)
        self.assertIn("default:", self.api)

    def test_error_mapping_does_not_leak(self):
        self.assertIn("catch (DomainException $error)", self.api)
        self.assertIn("http_response_code(422)", self.api)
        self.assertIn("$safeMessage = $error->getMessage();", self.api)
        self.assertIn("catch (Throwable $error)", self.api)
        self.assertIn("reportInternalError('ID Card Print API error: '", self.api)
        self.assertNotIn(
            "getMessage()", self.api.split("catch (Throwable $error)", 1)[1]
        )

    def test_post_actions_require_method_and_ids_are_bounded(self):
        self.assertIn("function idcp_ids(mixed $raw, int $max): array", self.api)
        self.assertIn("IdCardPrintSheet::MAX_RENDER_BATCH", self.api)
        self.assertIn("IdCardPrintSheet::MAX_MEMBERS_PER_JOB", self.api)
        self.assertIn("throw new DomainException('Too many members in one request (max '", self.api)
        self.assertEqual(self.api.count("http_response_code(405);"), 2)

    # ── API-03: render_batch gates ──────────────────────────────────
    def test_render_batch_gates_on_readiness_and_printability(self):
        seg = self.api.split("case 'render_batch':", 1)[1].split("case 'mark_printed':", 1)[0]
        self.assertIn("IdCardDesignService::readiness($conn)", seg)
        self.assertIn("'Printing blocked: artwork incomplete — '", seg)
        self.assertIn("idcp_printable_members($conn, $ids)", seg)
        self.assertIn("fkssIdCardFragments($conn, $member)", seg)
        self.assertIn("'ready' => $fragment['ready'],", seg)
        self.assertIn("'reason' => $fragment['reason'],", seg)

    def test_printable_members_sql_reuses_the_shared_predicate(self):
        seg = self.api.split("function idcp_printable_members(", 1)[1]
        self.assertIn("MemberDirectoryService::idCardEligibilitySql()", seg)
        self.assertIn("AND status = 'active'", seg)
        self.assertIn("AND id_card_status = 'generated'", seg)
        self.assertIn("$stmt->bind_param(", seg)
        # Missing ids are refused with an actionable, id-naming message.
        self.assertIn("are no longer printable", seg)

    # ── API-04: mark_printed ────────────────────────────────────────
    def test_mark_printed_is_transactional_audited_and_manifested(self):
        seg = self.api.split("case 'mark_printed':", 1)[1].split("default:", 1)[0]
        self.assertIn("$conn->begin_transaction()", seg)
        self.assertIn("$conn->rollback()", seg)
        self.assertIn("$conn->commit()", seg)
        self.assertIn("UPDATE members SET id_card_printed_at = ?", seg)
        self.assertIn("INSERT INTO id_card_print_jobs", seg)
        self.assertIn("INSERT INTO id_card_print_job_members", seg)
        self.assertIn("IdCardPrintSheet::sheetNoForMember($index)", seg)
        self.assertIn("IdCardPrintSheet::slotRowForMember($index)", seg)
        self.assertIn("IdCardPrintSheet::bleed(", seg)
        # Audited with counts, exactly once.
        self.assertIn("'ID Card Print Job'", seg)
        self.assertEqual(self.api.count("SecurityAuditService::record("), 1)
        self.assertIn("require_once __DIR__ . '/backend/services/SecurityAuditService.php';", self.api)

    # ── API-05: members list contract ───────────────────────────────
    def test_members_action_matches_paginated_list(self):
        seg = self.api.split("case 'members':", 1)[1].split("case 'stats':", 1)[0]
        self.assertIn("'status' => 'success'", seg)
        self.assertIn("'members' => $members,", seg)
        self.assertIn("'total' => $total,", seg)
        self.assertIn("'pages' => $pages,", seg)
        self.assertIn("`id_card_printed_at` IS NOT NULL", seg)   # printed filter
        self.assertIn("`id_card_printed_at` IS NULL", seg)       # pending filter
        self.assertIn("(`student_name` LIKE ? OR `father_name` LIKE ? OR `member_code` LIKE ?)", seg)
        self.assertIn("$stmt->bind_param($types, ...$params);", seg)
        # ORDER BY / LIMIT come from validated ints only.
        self.assertIn("LIMIT $limit OFFSET $offset", seg)
        self.assertRegex(seg, r"\$limit = min\(200, max\(1")

    # ── stats: three queries for the distribution, no N+1 ───────────
    def test_stats_distribution_is_three_queries_plus_pure_helper(self):
        seg = self.api.split("case 'stats':", 1)[1].split("case 'render_batch':", 1)[0]
        self.assertIn("IdCardPrintSheet::distribute(", seg)
        self.assertIn("MemberCategory::letterFor(", seg)
        self.assertIn("FROM member_staff_positions", seg)
        self.assertIn("FROM id_card_design_rules", seg)
        self.assertIn("LEFT JOIN users u ON u.id = j.printed_by", seg)
        self.assertIn("DATE_FORMAT(created_at, '%Y-%m')", seg)
        # Fixed query budget: the whole distribution path is a handful of
        # set-based queries + the pure helper — never one query per member.
        self.assertLessEqual(seg.count("$conn->query("), 8, "stats must stay O(1) queries")
        self.assertNotIn("->prepare(", seg)  # stats reads only, no writes


class PrintFragmentRendererTests(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.frag = rd("admin/id_cards/render_card_fragments.php")

    def test_reuses_the_one_renderer(self):
        self.assertIn("function fkssIdCardFragments(", self.frag)
        self.assertIn("include __DIR__ . '/id_card_design_renderer.php';", self.frag)
        self.assertIn("$idDesignSide = $side;", self.frag)
        self.assertIn("IdCardDesignService::resolve($conn, $member)", self.frag)

    def test_canvas_safety_local_paths_only(self):
        # No cross-origin photo resolution — html2canvas must stay untainted.
        self.assertNotIn("MemberPhotoMediaService::publicUrl", self.frag)
        self.assertIn("is_file($absCheck) ? '/admin/' . $p : ''", self.frag)
        # Artwork keeps the viewer's data-local swap chain (renderer emits it).
        self.assertIn("require_once __DIR__ . '/../backend/services/MemberPhotoMediaService.php';", self.frag)

    def test_qr_self_heal_and_reason_contract(self):
        self.assertIn("function fkssPrintQrUrl(", self.frag)
        self.assertIn("'qr_member_' . $memberId . '.png'", self.frag)
        self.assertIn("QRcode::png(", self.frag)
        for reason in ("'no_design'", "'missing_front'", "'missing_back'", "'missing_qr'"):
            self.assertIn(reason, self.frag)

    def test_viewer_context_parity(self):
        # Same dates / age / branding context as view_id_card.php.
        self.assertIn("idCardExpiryDate($issueDateGregorian)", self.frag)
        self.assertIn("toEthiopianDate(", self.frag)
        self.assertIn("MemberAge::years($member)", self.frag)
        self.assertIn("BrandingAssetService::assetUrl($conn, 'logo'", self.frag)
        self.assertIn("IdCardLayout::load($conn)", self.frag)


@unittest.skipUnless(PHP, "php-cli is required for the fragment harness")
class PrintFragmentHarnessTests(unittest.TestCase):
    """Behavioural: the API include chain is silent and fails closed.

    Regression caught by this harness (2026-12-14): requiring
    id_card_design_renderer.php at file scope ECHOES a full card into
    the render_batch JSON response (its render body runs on include —
    that is how view_id_card.php uses it). The fragments file must
    include it only inside ob_start().
    """

    HARNESS = r"""<?php
mysqli_report(MYSQLI_REPORT_OFF);
$ok = true;
function chk($c, $m){ global $ok; if(!$c){ $ok=false; echo "FAIL: $m\n"; } }

// 1) Including the fragments file must produce ZERO output.
ob_start();
require '%(root)s/admin/id_cards/render_card_fragments.php';
$leak = ob_get_clean();
chk($leak === '', 'include leak bytes=' . strlen($leak));
chk(function_exists('fkssIdCardFragments'), 'fragments function defined');
chk(function_exists('fkssPrintQrUrl'), 'qr helper defined');

$conn = mysqli_init();   // unconnected: queries fail gracefully (report OFF)

// 2) Fail-closed paths without a database.
$r = fkssIdCardFragments($conn, ['id' => 0]);
chk($r['ready'] === false && $r['reason'] === 'no_design', 'id 0 -> no_design');

$r = fkssIdCardFragments($conn, ['id' => 5, 'student_photo_path' => 'uploads/missing.jpg']);
chk($r['ready'] === false && $r['reason'] === 'missing_qr', 'no QR + no code -> missing_qr');
chk($r['front'] === '' && $r['back'] === '', 'not-ready fragments stay empty');

// 3) QR helper refuses to invent a QR without a member code.
chk(fkssPrintQrUrl($conn, 5, '', '') === '', 'empty code -> empty qr url');

echo $ok ? "ALL CHECKS PASSED\n" : "SOME CHECKS FAILED\n";
"""

    def test_include_is_silent_and_fails_closed(self):
        with tempfile.NamedTemporaryFile(
            "w", suffix=".php", delete=False, encoding="utf-8"
        ) as fh:
            fh.write(self.HARNESS % {"root": str(ROOT)})
            path = fh.name
        try:
            proc = subprocess.run(
                [PHP, path], capture_output=True, text=True, cwd=str(ROOT), timeout=60
            )
        finally:
            os.unlink(path)
        self.assertEqual(proc.returncode, 0, proc.stdout + proc.stderr)
        self.assertIn("ALL CHECKS PASSED", proc.stdout)
        self.assertNotIn("FAIL:", proc.stdout)
        # The renderer must be included ONLY inside the capture closure:
        # no require/include STATEMENT of it may exist at file scope
        # (prose mentions in the header comment are fine).
        frag = rd("admin/id_cards/render_card_fragments.php")
        top = frag.split("function fkssIdCardFragments(", 1)[0]
        self.assertNotIn("'id_card_design_renderer.php';", top)
        self.assertIn(
            "include __DIR__ . '/id_card_design_renderer.php';",
            frag.split("function fkssIdCardFragments(", 1)[1],
        )


class PrintJsTests(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.js = rd("admin/js/id_card_print.js")
        cls.view = rd("admin/id_cards/view_id_card.php")
        cls.hr = rd("admin/dashboards/hr-dept.php")

    def test_capture_pipeline_contract(self):
        # scale 1 = 1011×638 px = CR80 @ exactly 300 DPI.
        self.assertIn("scale: 1,", self.js)
        self.assertIn("width: 1011,", self.js)
        self.assertIn("height: 638,", self.js)
        # Back printed mirrored via canvas flip (deterministic, no
        # html2canvas transform quirk): flip right piece after cutting.
        self.assertIn("function mirrorCanvas(canvas)", self.js)
        self.assertIn("ctx.scale(-1, 1);", self.js)
        self.assertIn("var mirrored = mirrorCanvas(backCanvas);", self.js)
        # jsPDF in millimetres on A4 — the format that cannot silently rescale.
        self.assertIn("new jsPDF({ unit: 'mm', format: 'a4'", self.js)
        self.assertIn("window.jspdf.jsPDF", self.js)
        self.assertIn("addImage(", self.js)

    def test_lazy_cdn_uses_the_viewer_urls_and_sri(self):
        self.assertIn("html2canvas/1.4.1/html2canvas.min.js", self.js)
        self.assertIn("jspdf/2.5.1/jspdf.umd.min.js", self.js)
        # SRI hashes must stay identical to the proven viewer tags.
        view_sri = set(re.findall(r'integrity="([^"]+)"', self.view))
        js_sri = set(re.findall(r"'(sha384-[^']+)'", self.js))
        self.assertTrue(js_sri, "no SRI pins found in id_card_print.js")
        for sri in js_sri:
            self.assertIn(sri, view_sri)

    def test_canvas_swap_and_font_wait(self):
        self.assertIn("function swapArtworkToLocal(doc)", self.js)
        self.assertIn(".id-design-art[data-local]", self.js)
        self.assertIn("document.fonts && document.fonts.ready", self.js)

    def test_confirmations_go_through_dangerconfirm_only(self):
        self.assertIn("DangerConfirm.ask", self.js)
        self.assertIn("function dcAsk(o)", self.js)
        for banned in ("window.confirm(", "confirm(", "prompt(", "alert("):
            self.assertNotIn(banned, self.js, banned)

    def test_job_flows(self):
        # Generate: render chunks → capture → save → THEN mark printed.
        self.assertIn("chunks(ids, 50)", self.js)
        self.assertIn("postIds('render_batch'", self.js)
        save_at = self.js.index("pdf.save(name);")
        mark_at = self.js.index("postIds('mark_printed'")
        self.assertLess(save_at, mark_at, "PDF must save before the printed stamp")
        self.assertIn("tier: 'medium'", self.js)
        self.assertIn("Generate a print package for", self.js)
        # Manifest + calibration test sheet.
        self.assertIn("FKSS_ID_Card_Manifest_", self.js)
        self.assertIn("FKSS_ID_Card_Test_Sheet.pdf", self.js)
        self.assertIn("100 mm", self.js)
        # Settings persist; geometry always comes from the server.
        self.assertIn("fkss_idc_print_settings_v1", self.js)
        self.assertIn("action: 'members'", self.js)
        self.assertIn("get('sheet_layout'", self.js)
        # Readiness gate disables generate.
        self.assertIn("designsReady", self.js)
        self.assertIn("Printing blocked", self.js)

    def test_chart_and_stats_widgets(self):
        for token in ("idcChartStatus", "idcChartDesigns", "idcChartJobs",
                      "idcRecentJobs", "idcKpis", "loadStats"):
            self.assertIn(token, self.js)
        self.assertIn("new window.Chart(", self.js)
        self.assertIn("existing.destroy()", self.js)


class PrintDashboardUiTests(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.hr = rd("admin/dashboards/hr-dept.php")

    def test_three_tabs_inside_the_existing_section(self):
        self.assertIn('<section id="section-idcards"', self.hr)
        for tab in ("directory", "print", "analytics"):
            self.assertIn(f'data-idc-tab="{tab}"', self.hr)
            self.assertIn(f'id="idc-tab-{tab}"', self.hr)
        self.assertIn('id="idCardTabs"', self.hr)

    def test_directory_markup_is_preserved(self):
        for token in (
            'id="idCardMemberSearch"', 'id="idCardMembersBody"',
            'id="idCardMembersPagination"', "loadIdCardMembers()",
            "id-card-directory.js", 'name="fkss_card_search"',
        ):
            self.assertIn(token, self.hr)

    def test_print_and_analytics_panes_exist(self):
        for token in (
            'id="printMembersBody"', 'id="printMembersPagination"',
            'id="printSelectAll"', 'id="printTray"', 'id="printTrayCount"',
            'id="btnGeneratePackage"', 'id="btnMarkPrinted"',
            'id="btnManifest"', 'id="btnTestSheet"',
            'id="printBleed"', 'id="printMarks"', 'id="printFooter"',
            'id="printProgress"', 'id="printInstructions"',
            'id="idcPrintBanner"',
            'id="idcKpis"', 'id="idcChartStatus"', 'id="idcChartDesigns"',
            'id="idcChartJobs"', 'id="idcRecentJobs"',
            "How to print", "እንዴት ማተም ይቻላል",
        ):
            self.assertIn(token, self.hr)

    def test_capture_dependencies_are_declared(self):
        self.assertIn("id_card_print.js", self.hr)
        # Card look + Ethiopic font must match view_id_card exports.
        self.assertIn("/admin/css/id_card.css?v=20260823c", self.hr)
        self.assertIn("Noto+Sans+Ethiopic", self.hr)
        self.assertIn("/admin/js/chart.umd.min.js", self.hr)

    def test_placement_is_hr_only(self):
        # Scope decision 2026-12-14: tabs live only in the HR dashboard.
        for other in ("super-admin.php", "school_admin.php"):
            self.assertNotIn("data-idc-tab", rd(f"admin/dashboards/{other}"))


class PrintRbacTests(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.access = rd("admin/access_control.php")

    def test_role_map_entry(self):
        self.assertIn(
            "'api_id_card_print.php' => ['super_admin', 'school_admin', 'hr_dept']",
            self.access,
        )


class PrintDocsTests(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.ops = rd("docs/OPERATIONS.md")
        cls.db = rd("docs/DATABASE.md")
        cls.plan = rd("docs/ID_CARD_PRINT_SYSTEM_PLAN.md")

    def test_operations_runbook(self):
        self.assertIn("### 8.5 Batch printing", self.ops)
        for token in (
            "sql/111_id_card_print_jobs.sql",
            "Actual Size", "100%", "Margins: None", "Background graphics: ON",
            "85.6 mm", "10–15 minutes", "left-to-right",
            "Test sheet", "Manifest CSV", "guillotine",
            "mirror", "Photo / Thick",
        ):
            self.assertIn(token, self.ops)

    def test_database_migration_row(self):
        self.assertIn("Migration `111`", self.db)
        self.assertIn("id_card_print_jobs", self.db)
        self.assertIn("id_card_print_job_members", self.db)
        self.assertIn("id_card_printed_at", self.db)
        # 110 files after this migration (001–111 with historical gaps);
        # the count is cross-checked by test_documentation_source_facts.
        self.assertIn("110 numbered migration files", self.db)

    def test_plan_document_is_committed(self):
        for token in (
            "pairs", "85.6", "1011", "ctx.scale(-1, 1)", "jsPDF",
            "IdCardPrintSheet", "hr-dept", "tracking + Analytics",
        ):
            self.assertIn(token, self.plan)


@unittest.skipUnless(PHP, "php-cli is required for lint")
class PrintPhpLintTests(unittest.TestCase):
    def test_php_lint_new_files(self):
        for rel in (
            "admin/api_id_card_print.php",
            "admin/backend/services/IdCardPrintSheet.php",
            "admin/id_cards/render_card_fragments.php",
            "admin/dashboards/hr-dept.php",
            "admin/access_control.php",
        ):
            proc = subprocess.run(
                [PHP, "-l", rel], capture_output=True, text=True, cwd=str(ROOT), timeout=60
            )
            self.assertEqual(proc.returncode, 0, rel + ": " + proc.stdout + proc.stderr)
            self.assertIn("No syntax errors detected", proc.stdout)

    @unittest.skipUnless(NODE, "node is required for JS syntax check")
    def test_js_syntax(self):
        proc = subprocess.run(
            [NODE, "--check", str(ROOT / "admin/js/id_card_print.js")],
            capture_output=True, text=True,
        )
        self.assertEqual(proc.returncode, 0, proc.stderr)


if __name__ == "__main__":
    unittest.main()
