"""ID-card multi-design update — PR A (backend) + PR B (render + gate) contract.

Plan: docs/ID_CARD_DESIGNS_V2_DESIGN.md (approved 2026-12-13).
PR A added the migration, service, hub API, RBAC entry and artwork
storage rules. PR B adds the shared renderer, the editor preview, the
generate/viewer hard gate (D3) and the super-admin Designs manager.
These pins freeze that contract:

  MIG-01  sql/110 is unique-numbered, idempotent, non-destructive
  MIG-02  both tables exist with MEDIUMTEXT field JSON + rule ENUM + FKs
  MIG-03  five designs + 3 category rules + 1 honorary rule are seeded
  SVC-01  canvas/artwork/ratio/upload constants are the locked contract
  SVC-02  FIELD_KEYS is the exact documented alignable-field registry
  SVC-03  resolve() precedence order is position → honorary → category → default
  SVC-04  everything feature-detects the sql/110 tables (no-op pre-migration)
  SVC-05  assertReady hard-blocks (DomainException) until artwork exists
  SVC-06  sanitizeFields strips unknown keys and clamps to the canvas
  SVC-07  artwork storage is atomic (temp→rename, 0644) inside assets/designs
  API-01  session + role + FeatureGate('id_cards') + CSRF on every POST
  API-02  the seven v2 actions exist; DomainException → 422, Throwable → 500
  API-03  audit trail via SecurityAuditService::record on every mutation
  API-04  column names come from whitelists, never from raw user input
  API-05  upload path double-checks is_uploaded_file + validateArtwork
  RBAC-01 ROLE_MAP grants api_id_card_designs.php to super_admin+school_admin
  AST-01  assets/designs ships the deny-everything .htaccess + gitignore
  LEG-01  legacy slider designer (D4) and the id-card-template renderer survive
  PHP-01  both new PHP files lint on PHP 8.x and sanitizeFields passes harness
  GATE-01 generate calls assertReady before the first write; resolver-null 422
  GATE-02 view branches renderer/legacy twice; export buttons disabled while
          readiness.available && !ready (pre-migration never blocks)
  REND-01 renderer keeps the id-card-template export contract + 1011×638
  REND-02 every value escaped (htmlspecialchars / MemberCodeFormat::html)
  REND-03 back without artwork renders the shared legacy template (D2)
  PREV-01 preview_design is role-gated, sample-only, sanitize-checks drafts
  UI-01   super-admin boots the manager, labels the legacy designer
  UI-02   JS field registry is ordered-identical to the PHP FIELD_KEYS
  UI-03   JS drives every editor action, debounced preview, CSRF, 1011/1.5846
  DOC-01  OPERATIONS.md documents artwork spec + hard block + upload dir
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


def rd(rel: str) -> str:
    return (ROOT / rel).read_text(encoding="utf-8")


class IdCardDesignsV2MigrationTests(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.sql = rd("sql/110_id_card_designs.sql")

    # ── MIG-01: unique number, idempotent, non-destructive ─────────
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
        # 5 design seeds (WHERE NOT EXISTS) + 4 rule seeds (AND NOT EXISTS).
        self.assertGreaterEqual(self.sql.count("NOT EXISTS"), 9)

    # ── MIG-02: schema shape ───────────────────────────────────────
    def test_design_table_schema(self):
        self.assertIn("CREATE TABLE IF NOT EXISTS `id_card_designs`", self.sql)
        self.assertIn("`front_fields` MEDIUMTEXT DEFAULT NULL", self.sql)
        self.assertIn("`back_fields` MEDIUMTEXT DEFAULT NULL", self.sql)
        self.assertIn("`is_active` TINYINT(1) NOT NULL DEFAULT 1", self.sql)
        self.assertIn("`is_default` TINYINT(1) NOT NULL DEFAULT 0", self.sql)
        self.assertIn("UNIQUE KEY `uq_id_card_designs_key` (`design_key`)", self.sql)

    def test_rules_table_schema(self):
        self.assertIn("CREATE TABLE IF NOT EXISTS `id_card_design_rules`", self.sql)
        self.assertIn("ENUM('position','honorary','category')", self.sql)
        self.assertIn("REFERENCES `id_card_designs` (`id`) ON DELETE CASCADE", self.sql)
        self.assertIn("REFERENCES `staff_positions` (`id`) ON DELETE CASCADE", self.sql)
        self.assertIn("UNIQUE KEY `uq_id_card_rule_category`", self.sql)
        self.assertIn("UNIQUE KEY `uq_id_card_rule_position`", self.sql)

    def test_tables_are_utf8mb4(self):
        self.assertEqual(self.sql.count("CHARSET=utf8mb4"), 2)

    # ── MIG-03: the five designs + starter rules ───────────────────
    def test_five_designs_seeded(self):
        for key, label in (
            ("category_a", "ህጻናት"),
            ("category_b", "ማዕከላዊያን"),
            ("category_c", "ወጣቶቹ"),
            ("honorary", "የክብር አባላት"),
            ("leadership", "ኃላፊት"),
        ):
            self.assertIn(f"'{key}', '{label}'", self.sql)

    def test_starter_rules_are_category_and_honorary_only(self):
        # Positions are dashboard-selected later (no seeded position rules).
        self.assertEqual(self.sql.count("'category', '"), 3)
        self.assertEqual(self.sql.count("SELECT d.`id`, 'honorary'"), 1)
        inserts = self.sql.split("INSERT INTO `id_card_design_rules`")[1:]
        self.assertEqual(len(inserts), 4)
        for block in inserts:
            self.assertNotIn("'position'", block)


class IdCardDesignsV2ServiceTests(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.svc = rd("admin/backend/services/IdCardDesignService.php")
        cls.api = rd("admin/api_id_card_designs.php")

    # ── SVC-01: locked constants ───────────────────────────────────
    def test_canvas_and_artwork_constants(self):
        for pin in (
            "public const CANVAS_W = 1011;",
            "public const CANVAS_H = 638;",
            "public const ARTWORK_W = 2022;",
            "public const ARTWORK_H = 1276;",
            "public const ASPECT_RATIO = 1.5846;",
            "public const ASPECT_TOLERANCE = 0.02;",
            "public const MIN_SOURCE_W = 1011;",
            "public const MIN_SOURCE_H = 638;",
            "public const MAX_SOURCE_PX = 8000;",
            "public const MAX_UPLOAD_BYTES = 5242880;",
        ):
            self.assertIn(pin, self.svc)

    def test_allowed_mime_is_strict(self):
        self.assertIn(
            "public const ALLOWED_MIME = ['image/png', 'image/jpeg', 'image/webp'];",
            self.svc,
        )
        self.assertNotIn("image/gif", self.svc)
        self.assertNotIn("image/svg", self.svc)
        self.assertNotIn("image/bmp", self.svc)

    # ── SVC-02: field registry ─────────────────────────────────────
    def test_field_keys_match_documented_registry(self):
        expected = {
            # front
            "photo", "full_name", "christian_name", "gender", "age",
            "member_code", "logo", "seal", "sig_head", "sig_admin",
            "sig_head_text", "sig_admin_text",
            # back
            "phone", "address", "emergency_name", "emergency_phone",
            "issue_date", "expiry_date", "qr", "qr_hint", "foot_back",
        }
        block = self.svc.split("public const FIELD_KEYS = [", 1)[1].split("];", 1)[0]
        actual = {w.strip().strip("',") for w in block.replace("\n", " ").split(",") if w.strip()}
        self.assertEqual(actual, expected)

    # ── SVC-03: precedence order, resolved inside resolve() only ───
    def test_resolve_precedence_is_position_honorary_category_default(self):
        body = self.svc.split("function resolve(", 1)[1].split("function sanitizeFields(", 1)[0]
        pos = body.index("r.rule_type = \\'position\\'")
        hon = body.index("r.rule_type = \\'honorary\\'")
        cat = body.index("r.rule_type = \\'category\\'")
        dft = body.index("d.is_default = 1")
        self.assertLess(pos, hon)
        self.assertLess(hon, cat)
        self.assertLess(cat, dft)
        # Deterministic tie-breaks on every rule query.
        self.assertGreaterEqual(body.count("ORDER BY r.id ASC"), 3)

    def test_resolve_uses_shared_member_category_letter(self):
        body = self.svc.split("function resolve(", 1)[1].split("function sanitizeFields(", 1)[0]
        self.assertIn("MemberCategory::letterFor(", body)
        self.assertIn("require_once __DIR__ . '/MemberCategory.php';", self.svc)

    # ── SVC-04: feature detection (PR A must be inert pre-migration)
    def test_feature_detection_gates_every_entry_point(self):
        self.assertIn("information_schema.tables", self.svc)
        for fn in ("function readiness(", "function assertReady(", "function resolve("):
            seg = self.svc.split(fn, 1)[1]
            self.assertIn("tableExists($conn)", seg[:1500], fn)

    # ── SVC-05: hard readiness gate ────────────────────────────────
    def test_assert_ready_blocks_with_actionable_message(self):
        seg = self.svc.split("function assertReady(", 1)[1].split("function resolve(", 1)[0]
        self.assertIn("throw new \\DomainException", seg)
        self.assertIn("'ID card designs are not ready. Upload front and back artwork for: '", seg)
        self.assertIn("Super Admin → Branding → ID Card Designs", self.svc)
        self.assertIn("return; // before sql/110 the migration-less flow is untouched", seg)

    def test_readiness_requires_front_and_back(self):
        # Scope 2026-12-13: back artwork is REQUIRED (no legacy back).
        self.assertIn(
            "'SELECT label_am, front_image_path, back_image_path FROM id_card_designs", self.svc
        )
        self.assertIn("'with_back' => $withBack,", self.svc)
        self.assertIn("if ($front === '' || $back === '') {", self.svc)

    def test_artwork_goes_to_r2_with_local_fallback(self):
        # Upload pushes to R2 (fail-open); serving prefers the CDN via a
        # memoized HEAD, falling back to the local path.
        self.assertIn("MemberPhotoMediaService::storeKey(", self.svc)
        self.assertIn("MemberPhotoMediaService::deleteKey(", self.svc)
        self.assertIn("MemberPhotoMediaService::urlForKey(", self.svc)
        self.assertIn("function artworkPublicUrl(", self.svc)
        self.assertIn("id_cards/designs/", self.svc)
        # The manager list resolves artwork URLs the same way and keeps
        # the raw path for the browser-side onerror fallback.
        self.assertIn("IdCardDesignService::artworkPublicUrl(", self.api)
        self.assertIn("front_image_local", self.api)
        self.assertIn("back_image_local", self.api)

    # ── SVC-06: sanitization contract ──────────────────────────────
    def test_sanitize_fields_gates_and_clamps(self):
        seg = self.svc.split("function sanitizeFields(", 1)[1].split("function fieldsFor(", 1)[0]
        self.assertIn("in_array($name, self::FIELD_KEYS, true)", seg)
        self.assertIn("preg_match('/^[a-z][a-z0-9_]{0,40}$/'", seg)
        self.assertIn("self::clampInt($cfg['x'] ?? null, 0, self::CANVAS_W)", seg)
        self.assertIn("self::clampInt($cfg['y'] ?? null, 0, self::CANVAS_H)", seg)
        self.assertIn("self::clampInt($cfg['size'] ?? null, 8, 120)", seg)
        self.assertIn("/^#[0-9A-Fa-f]{6}$/", seg)
        self.assertIn("['left', 'center', 'right']", seg)
        self.assertIn("['normal', 'bold']", seg)
        self.assertIn("count($out) >= 200", seg)

    # ── SVC-07: artwork storage rules ──────────────────────────────
    def test_artwork_storage_is_atomic_and_confined(self):
        self.assertIn("public const ARTWORK_DIR = '/admin/id_cards/assets/designs'", self.svc)
        self.assertIn("'design_' . $designId . '_' . $side", self.svc)
        self.assertIn("@chmod($tmpOut, 0644)", self.svc)
        self.assertIn("if (!@rename($tmpOut, $disk))", self.svc)
        self.assertIn("strpos($webPath, self::ARTWORK_DIR . '/') !== 0", self.svc)
        self.assertIn("strpos($webPath, '..') !== false", self.svc)

    def test_artwork_validation_uses_double_mime_check(self):
        seg = self.svc.split("function validateArtwork(", 1)[1].split("function storeArtwork(", 1)[0]
        self.assertIn("finfo_open(FILEINFO_MIME_TYPE)", seg)
        self.assertIn("getimagesize($tmpPath)", seg)
        self.assertIn("$imgMime !== $mime", seg)  # both sources must agree
        self.assertIn("abs($ratio - self::ASPECT_RATIO) > self::ASPECT_TOLERANCE", seg)


class IdCardDesignsV2ApiTests(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.api = rd("admin/api_id_card_designs.php")
        cls.access = rd("admin/access_control.php")
        cls.service = rd("admin/backend/services/IdCardDesignService.php")

    # ── API-01: security posture ───────────────────────────────────
    def test_auth_and_gate_chain(self):
        self.assertIn("empty($_SESSION['admin_id'])", self.api)
        self.assertIn("['super_admin', 'school_admin']", self.api)
        self.assertIn("\\App\\Services\\FeatureGate::isEnabled('id_cards')", self.api)
        self.assertIn("if (!validateCsrf($_POST['csrf_token'] ?? ''))", self.api)
        self.assertIn("require_once __DIR__ . '/config.php';", self.api)

    def test_every_action_guards_post_with_csrf(self):
        # The CSRF block sits before the single switch that handles all actions.
        csrf_at = self.api.index("validateCsrf(")
        switch_at = self.api.index("switch ($action)")
        self.assertLess(csrf_at, switch_at)

    # ── API-02: action surface + error mapping ─────────────────────
    def test_seven_v2_actions_exist(self):
        for action in (
            "case 'list'",
            "case 'save_fields'",
            "case 'upload_artwork'",
            "case 'clear_artwork'",
            "case 'save_positions'",
            "case 'set_active'",
            "case 'set_default'",
        ):
            self.assertIn(action, self.api)
        self.assertIn("default:", self.api)

    def test_error_mapping(self):
        self.assertIn("catch (DomainException $error)", self.api)
        self.assertIn("http_response_code(422)", self.api)
        self.assertIn("catch (Throwable $error)", self.api)
        self.assertIn("reportInternalError('ID Card Designs API error: '", self.api)
        self.assertNotIn("getMessage()", self.api.split("catch (Throwable $error)", 1)[1])

    def test_default_design_rules(self):
        seg = self.api.split("case 'set_default':", 1)[1].split("default:", 1)[0]
        self.assertIn("Cannot make an inactive design the default.", seg)
        self.assertIn("is_default = 0 WHERE is_default = 1 AND id <> ?", seg)
        self.assertIn("is_default = 1 WHERE id = ?", seg)

    def test_set_active_clears_dangling_default(self):
        seg = self.api.split("case 'set_active':", 1)[1].split("case 'set_default':", 1)[0]
        self.assertIn(
            "($active === 0 && (int)$design['is_default'] === 1) ? 0",
            seg,
        )

    def test_position_rules_replace_atomically(self):
        seg = self.api.split("case 'save_positions':", 1)[1].split("case 'set_active':", 1)[0]
        self.assertIn("$conn->begin_transaction()", seg)
        self.assertIn("$conn->rollback()", seg)
        self.assertIn("$conn->commit()", seg)
        self.assertIn("DELETE FROM id_card_design_rules WHERE design_id = ? AND rule_type = 'position'", seg)
        self.assertIn("staff_positions WHERE is_active = 1 AND id IN", seg)

    # ── API-03: audit trail ────────────────────────────────────────
    def test_mutations_are_audited(self):
        self.assertIn("require_once __DIR__ . '/backend/services/SecurityAuditService.php';", self.api)
        self.assertGreaterEqual(self.api.count("SecurityAuditService::record("), 6)
        for label in (
            "'ID Card Design Fields Saved'",
            "'ID Card Design Artwork Uploaded'",
            "'ID Card Design Artwork Cleared'",
            "'ID Card Design Positions Mapped'",
            "'ID Card Design Set Default'",
        ):
            self.assertIn(label, self.api)

    # ── API-04: whitelisted SQL identifiers ────────────────────────
    def test_columns_come_from_whitelists(self):
        self.assertIn("function idcd_fields_column(string $side): string", self.api)
        self.assertIn("function idcd_image_column(string $side): string", self.api)
        self.assertIn("SET ' . $column . ' = ?", self.api)
        # Raw side input is validated before any column is chosen.
        self.assertIn("function idcd_valid_side(mixed $side): string", self.api)
        self.assertNotIn("$_POST['side']", self.api.replace("idcd_valid_side($_POST['side'] ?? '')", ""))

    # ── API-05: upload hardening ───────────────────────────────────
    def test_upload_path_is_hardened(self):
        seg = self.api.split("case 'upload_artwork':", 1)[1].split("case 'clear_artwork':", 1)[0]
        self.assertIn("is_uploaded_file($tmpPath)", seg)
        self.assertIn("IdCardDesignService::validateArtwork($tmpPath)", seg)
        self.assertIn("IdCardDesignService::storeArtwork($tmpPath, $designId, $side, $info['mime'])", seg)
        # Previous artwork is removed only after the new row is recorded.
        self.assertIn("IdCardDesignService::deleteArtwork($oldPath)", seg)
        self.assertIn("if ($oldPath !== '' && $oldPath !== $newPath)", seg)

    def test_position_ids_are_int_filtered(self):
        seg = self.api.split("case 'save_positions':", 1)[1].split("case 'set_active':", 1)[0]
        self.assertIn("FILTER_VALIDATE_INT", seg)
        self.assertIn("count($ids) > 500", seg)


class IdCardDesignsV2RbacAndAssetTests(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.access = rd("admin/access_control.php")
        cls.htaccess = rd("admin/id_cards/assets/designs/.htaccess")
        cls.gitignore = rd(".gitignore")

    # ── RBAC-01 ────────────────────────────────────────────────────
    def test_role_map_entry(self):
        self.assertIn(
            "'api_id_card_designs.php' => ['super_admin', 'school_admin']",
            self.access,
        )

    # ── AST-01 ─────────────────────────────────────────────────────
    def test_artwork_htaccess_serves_images_but_denies_execution(self):
        # Regression: the original FilesMatch DENIED jpg|png|webp, so every
        # uploaded artwork 403'd and the editor showed a broken-image icon.
        self.assertIn("Options -ExecCGI -Indexes", self.htaccess)
        self.assertIn("(php|phtml|phar|cgi|pl|py|sh|htaccess)", self.htaccess)
        self.assertIn("Require all denied", self.htaccess)
        self.assertNotIn("(jpg|jpeg|png|webp|gif)", self.htaccess)

    def test_artwork_gitignore_keeps_htaccess_tracked(self):
        self.assertIn("admin/id_cards/assets/designs/*", self.gitignore)
        self.assertIn("!admin/id_cards/assets/designs/.htaccess", self.gitignore)


class IdCardDesignsV2LegacyPreservationTests(unittest.TestCase):
    """Scope 2026-12-13: every legacy UI surface is removed from the
    dashboard/viewer, while the pinned legacy FILES (template, layout
    service, designer script, settings endpoint) stay untouched for
    their own contract tests."""

    @classmethod
    def setUpClass(cls):
        cls.super_admin = rd("admin/dashboards/super-admin.php")
        cls.template = rd("admin/id_cards/id_card_template_layout.php")

    def test_legacy_ui_removed_from_dashboard(self):
        self.assertNotIn("bootIdDesigner()", self.super_admin)
        self.assertNotIn("Legacy design (background + sliders)", self.super_admin)
        self.assertNotIn("id_card_designer", self.super_admin)
        self.assertNotIn("'card_bg'", self.super_admin)
        self.assertNotIn("reloadIdDesignerPreview", self.super_admin)
        # Files + endpoints stay (their own tests include them directly).
        self.assertTrue((ROOT / "admin/js/id_card_designer.js").is_file())
        self.assertIn("_id_card_settings", rd("admin/api_branding.php"))
        self.assertIn("class IdCardLayout", rd("admin/backend/services/IdCardLayout.php"))

    def test_legacy_template_renderer_untouched(self):
        # Kept as a pinned legacy artifact; the viewer no longer includes it.
        self.assertIn("<div class=\"id-card-template", self.template)
        layout = rd("admin/backend/services/IdCardLayout.php")
        self.assertIn("public const CANVAS_W = 1011;", layout)
        self.assertIn("public const CANVAS_H = 638;", layout)


@unittest.skipUnless(PHP, "php-cli is required for lint + sanitize harness")
class IdCardDesignsV2PhpExecutionTests(unittest.TestCase):
    """PHP-01: real lint + behavioural harness (runs in CI, skips without php)."""

    HARNESS = r"""<?php
require '%(root)s/admin/backend/services/IdCardDesignService.php';
use App\Services\IdCardDesignService;
$in = [
  'full_name' => ['enabled'=>true,'x'=>50.7,'y'=>99.2,'size'=>28.4,'color'=>'#aabbcc','align'=>'center','weight'=>'bold'],
  'photo'     => ['enabled'=>false,'x'=>-30,'y'=>700,'w'=>299,'h'=>422,'size'=>200],
  'bogus_key' => ['x'=>10,'y'=>10],
  'age'       => ['x'=>500,'y'=>400,'color'=>'red','align'=>'middle','weight'=>'heavy'],
  'phone'     => ['x'=>10,'y'=>10,'color'=>'javascript:alert(1)'],
  'logo'      => ['x'=>10],
  '<script>'  => ['x'=>10,'y'=>10],
];
$out = IdCardDesignService::sanitizeFields($in);
$ok = true;
function chk($c, $m){ global $ok; if(!$c){ $ok=false; echo "FAIL: $m\n"; } }
chk(!isset($out['bogus_key']), 'unknown key stripped');
chk(!isset($out['<script>']), 'malformed key stripped');
chk(!isset($out['logo']), 'missing y stripped');
chk($out['full_name']['x']===50 && $out['full_name']['y']===99, 'float clamp');
chk($out['full_name']['size']===28, 'size cast');
chk($out['full_name']['color']==='#AABBCC', 'color upper');
chk($out['photo']['x']===0 && $out['photo']['y']===638, 'canvas clamp');
chk($out['photo']['size']===120, 'size max');
chk(!isset($out['age']['color']) && !isset($out['age']['align']) && !isset($out['age']['weight']), 'invalid enums dropped');
chk(!isset($out['phone']['color']), 'invalid color dropped');
chk($out['phone']['x']===10, 'registry key kept');
chk(count($out)===4, 'four surviving keys');
chk(IdCardDesignService::sanitizeFields(null)===[], 'null -> []');
chk(IdCardDesignService::CANVAS_W===1011 && IdCardDesignService::ARTWORK_W===2022, 'constants');
chk(IdCardDesignService::ALLOWED_MIME===['image/png','image/jpeg','image/webp'], 'mime list');
$front = IdCardDesignService::fieldsFor(['front_fields'=>'{"full_name":{"enabled":true,"x":10,"y":20}}'], 'front');
chk(isset($front['full_name']) && $front['full_name']['x']===10, 'fieldsFor decode');
chk(IdCardDesignService::fieldsFor(['front_fields'=>'not-json'], 'front')===[], 'bad json -> []');
echo $ok ? "ALL CHECKS PASSED\n" : "SOME CHECKS FAILED\n";
"""

    def _run(self, args):
        return subprocess.run(
            [PHP] + args, capture_output=True, text=True, cwd=str(ROOT), timeout=120
        )

    def test_php_lint_new_files(self):
        for rel in (
            "admin/backend/services/IdCardDesignService.php",
            "admin/api_id_card_designs.php",
            "admin/id_cards/id_card_design_renderer.php",
            "admin/id_cards/preview_design.php",
            "admin/id_cards/view_id_card.php",
            "admin/id_cards/generate_id_card.php",
            "admin/dashboards/super-admin.php",
        ):
            proc = self._run(["-l", rel])
            self.assertEqual(proc.returncode, 0, proc.stdout + proc.stderr)
            self.assertIn("No syntax errors detected", proc.stdout)

    def test_sanitize_fields_behaviour(self):
        with tempfile.NamedTemporaryFile(
            "w", suffix=".php", delete=False, encoding="utf-8"
        ) as fh:
            fh.write(self.HARNESS % {"root": str(ROOT)})
            path = fh.name
        try:
            proc = self._run([path])
        finally:
            os.unlink(path)
        self.assertEqual(proc.returncode, 0, proc.stdout + proc.stderr)
        self.assertIn("ALL CHECKS PASSED", proc.stdout)
        self.assertNotIn("FAIL:", proc.stdout)


class IdCardDesignsV2GateTests(unittest.TestCase):
    """GATE-01/02: hard-block wiring (decision D3)."""

    @classmethod
    def setUpClass(cls):
        cls.generate = rd("admin/id_cards/generate_id_card.php")
        cls.view = rd("admin/id_cards/view_id_card.php")

    def test_generate_gates_before_any_write(self):
        gate = self.generate.index("IdCardDesignService::assertReady($conn);")
        self.assertLess(gate, self.generate.index("UPDATE members SET member_code"))
        self.assertLess(gate, self.generate.index("QRcode::png("))
        self.assertIn("No ID card design matches this member", self.generate)
        # The resolver-null branch runs only post-migration (pre-migration
        # resolve() returns null too — tableExists() keeps legacy flow alive).
        self.assertIn(
            "IdCardDesignService::tableExists($conn) && IdCardDesignService::resolve($conn, $member) === null",
            self.generate,
        )
        self.assertIn("use App\\Services\\IdCardDesignService;", self.generate)

    def test_view_renders_design_or_not_ready_panel(self):
        # preview-wrapper AND export-container each carry the same branch.
        self.assertEqual(self.view.count("include 'id_card_design_renderer.php';"), 2)
        # No legacy fallback anywhere in the viewer (scope 2026-12-13).
        self.assertEqual(self.view.count("include 'id_card_template_layout.php';"), 0)
        self.assertNotIn("id_card_template_layout", self.view)
        self.assertIn(
            "$idDesignRow = \\App\\Services\\IdCardDesignService::resolve($conn, $member);",
            self.view,
        )
        self.assertIn("$idDesignFront = $idDesignRow !== null", self.view)
        # Unrenderable member → professional bilingual panel, never a card.
        self.assertIn("idCardDesignNotReadyHtml('member')", self.view)
        # Exports pre-swap CDN artwork to the local copy (same-origin canvas).
        self.assertIn("function swapArtworkToLocal(doc)", self.view)
        self.assertEqual(self.view.count("swapArtworkToLocal(clonedDoc)"), 2)
        # R2 photo resolution stays BEFORE the renderer branch (order pin).
        self.assertLess(
            self.view.index("MemberPhotoMediaService::publicUrl"),
            self.view.index("include 'id_card_design_renderer.php';"),
        )

    def test_viewer_export_is_gated_until_ready(self):
        # The pinned readiness formula; unrenderability is OR-ed on top so
        # a member with no design/artwork can never export either.
        self.assertIn(
            "$idPrintBlocked = $idDesignReadiness['available'] && !$idDesignReadiness['ready'];",
            self.view,
        )
        self.assertIn("if (!$idDesignFront) {", self.view)
        self.assertIn("$idPrintBlocked = true;", self.view)
        self.assertEqual(self.view.count("<?= $idPrintBlocked ? 'disabled"), 3)
        self.assertIn("Printing blocked:", self.view)
        self.assertIn("$idDesignReadiness['with_back']", self.view)
        self.assertIn("front and back artworks to unlock printing", self.view)
        # The gate message names the exact dashboard destination.
        self.assertIn("Super Admin → Branding → ID Card Designs", self.view)


class IdCardDesignsV2RendererTests(unittest.TestCase):
    """REND-01/02/03 + PREV-01: the shared renderer and its editor preview."""

    @classmethod
    def setUpClass(cls):
        cls.renderer = rd("admin/id_cards/id_card_design_renderer.php")
        cls.preview = rd("admin/id_cards/preview_design.php")

    def test_renderer_keeps_export_contract(self):
        self.assertIn("id-card-template id-design id-front", self.renderer)
        self.assertIn("id-card-template id-design id-back", self.renderer)
        self.assertIn("width:1011px;height:638px", self.renderer)
        self.assertIn('crossOrigin="anonymous"', self.renderer)

    def test_renderer_escapes_every_value(self):
        self.assertIn("htmlspecialchars($value, ENT_QUOTES, 'UTF-8')", self.renderer)
        self.assertIn("MemberCodeFormat::html", self.renderer)
        # No short-echo tags at all — every echo goes through helpers above.
        self.assertNotIn("<?=", self.renderer)

    def test_renderer_back_never_falls_back_to_legacy(self):
        # Scope 2026-12-13: no legacy back; a bilingual panel explains it.
        self.assertNotIn("include __DIR__ . '/id_card_template_layout.php'", self.renderer)
        self.assertNotIn("$ID_CARD_SIDE", self.renderer)
        self.assertIn("idCardDesignNotReadyHtml('back')", self.renderer)
        self.assertIn("function_exists('idCardDesignNotReadyHtml')", self.renderer)
        self.assertIn("የመታወቂያ ካርድ አልተዘጋጀም", self.renderer)
        # Artwork URLs resolve through the R2-aware helper, and every
        # artwork <img> can fall back to the local file in the browser.
        self.assertIn("IdCardDesignService::artworkPublicUrl($path)", self.renderer)
        self.assertIn("data-local=", self.renderer)
        self.assertIn("onerror=", self.renderer)
        self.assertIn("$idDesignLocal", self.renderer)
        self.assertIn("$idDesignFallback", self.renderer)
        # Double-include safe (view includes the renderer twice per page).
        self.assertIn("function_exists('idCardDesignValues')", self.renderer)
        self.assertIn("function_exists('idCardDesignFieldHtml')", self.renderer)

    def test_renderer_geometry_single_sourced(self):
        self.assertIn("IdCardDesignService::fieldsFor($design, $side)", self.renderer)
        self.assertIn("IdCardDesignService::defaultFields($side)", self.renderer)

    def test_preview_design_is_role_gated_and_sample_only(self):
        self.assertIn("in_array($role, ['super_admin', 'school_admin'], true)", self.preview)
        self.assertIn("IdCardDesignService::sanitizeFields($decodedDraft)", self.preview)
        self.assertIn("include __DIR__ . '/id_card_design_renderer.php'", self.preview)
        self.assertIn("መስፍን መስፍን መስፍን", self.preview)
        self.assertIn("'A-76392'", self.preview)
        self.assertIn("Cache-Control: no-store", self.preview)
        # No real member lookup — sample row only.
        self.assertNotIn("FROM members", self.preview)


class IdCardDesignsV2ManagerUiTests(unittest.TestCase):
    """UI-01..03 + DOC-01: super-admin manager, JS/CSS contracts, ops doc."""

    @classmethod
    def setUpClass(cls):
        cls.super_admin = rd("admin/dashboards/super-admin.php")
        cls.js = rd("admin/js/id_card_designs.js")
        cls.css = rd("admin/css/id_card_design.css")
        cls.ops = rd("docs/OPERATIONS.md")
        cls.api = rd("admin/api_id_card_designs.php")
        cls.svc = rd("admin/backend/services/IdCardDesignService.php")
        cls.access = rd("admin/access_control.php")

    def test_super_admin_boots_manager_and_drops_legacy(self):
        self.assertGreaterEqual(self.super_admin.count("bootIdDesigns()"), 2)
        self.assertIn("id_card_designs.js", self.super_admin)
        self.assertIn("window.ID_DESIGNS", self.super_admin)
        self.assertIn("id_card_design.css", self.super_admin)
        self.assertIn('id="idcDesigns"', self.super_admin)
        # Legacy designer + Card background card are gone (2026-12-13).
        self.assertNotIn("Legacy design (background + sliders)", self.super_admin)
        self.assertNotIn("bootIdDesigner", self.super_admin)

    def test_manager_upload_is_modern_and_bilingual(self):
        # Drag & drop + progress + inline bilingual validation (2026-12-13).
        self.assertIn("addEventListener('drop'", self.js)
        self.assertIn("addEventListener('dragover'", self.js)
        self.assertIn("xhr.upload.onprogress", self.js)
        self.assertIn("URL.createObjectURL", self.js)
        self.assertIn("data-prog", self.js)
        self.assertIn("data-err", self.js)
        self.assertIn("/ እባክዎ ትክክለኛ ሥዕል ይምረጡ።", self.js)
        # Broken-image safety net: thumbs swap CDN → local on error.
        self.assertIn("function fbAttr(path, local)", self.js)
        self.assertIn("data-local=", self.js)
        self.assertIn("onerror=", self.js)
        # Per-design independent states on the grid cards.
        self.assertIn("needs front", self.js)
        self.assertIn("needs back", self.js)
        self.assertIn("'ready'", self.js)

    def test_preview_design_is_role_mapped(self):
        self.assertIn("'preview_design.php'   => ['super_admin', 'school_admin']", self.access)

    def test_js_registry_matches_php_field_keys(self):
        # Ordered identity: FRONT_FIELDS + BACK_FIELDS === FIELD_KEYS.
        front = re.findall(r"'([a-z_]+)'", re.search(r"var FRONT_FIELDS = \[(.*?)\];", self.js, re.S).group(1))
        back = re.findall(r"'([a-z_]+)'", re.search(r"var BACK_FIELDS = \[(.*?)\];", self.js, re.S).group(1))
        svc = re.findall(r"'([a-z_]+)'", re.search(r"public const FIELD_KEYS = \[(.*?)\];", self.svc, re.S).group(1))
        self.assertEqual(front + back, svc)

    def test_js_drives_every_editor_action(self):
        for action in (
            "upload_artwork", "clear_artwork", "save_fields",
            "save_positions", "set_active", "set_default",
        ):
            self.assertIn("'" + action + "'", self.js)
        self.assertIn("preview_design.php", self.js)
        self.assertIn("api_identity.php?action=list_positions", self.js)
        self.assertIn("setTimeout(loadPreview, 250)", self.js)
        self.assertIn("csrf_token", self.js)
        self.assertIn("CANVAS_W = 1011", self.js)
        self.assertIn("CANVAS_H = 638", self.js)
        self.assertIn("ASPECT = 1.5846", self.js)
        # Client-side ratio hint mirrors the server tolerance (±0.02 absolute).
        self.assertIn("ASPECT_TOLERANCE = 0.02", self.js)

    def test_js_matches_ids_type_agnostically(self):
        # Production bug (2026-12-13): mysqli returns STRING ids, so
        # `parseInt(...) === x.id` was always false — Edit silently did
        # nothing and the whole editor (upload/fields/positions) was
        # unreachable. Every id match must go through String(). Proven
        # end-to-end with a jsdom click harness (15 checks) before pinning.
        self.assertNotIn("x.id === id", self.js)
        self.assertNotIn("x.id === S.cur.id", self.js)
        self.assertIn("String(x.id) === id", self.js)
        self.assertIn("String(x.id) === String(S.cur.id)", self.js)
        self.assertNotIn("parseInt(card.getAttribute('data-id')", self.js)

    def test_api_list_returns_native_json_types_for_ids(self):
        # The API side of the same bug: list must emit JSON numbers, not
        # mysqli's stringified columns.
        self.assertIn("$row['id'] = (int)$row['id'];", self.api)

    def test_css_pins_the_1011x638_canvas(self):
        self.assertIn("width: 1011px; height: 638px", self.css)
        self.assertIn(".idc-d-chip", self.css)

    def test_default_fields_single_sourced(self):
        self.assertIn("public static function defaultFields(string $side): array", self.svc)
        self.assertIn("'default_fields'", self.api)
        self.assertIn("IdCardDesignService::defaultFields('front')", self.api)

    def test_operations_doc_covers_artwork_and_hard_block(self):
        for token in (
            "1.5846", "2022×1276", "sql/110_id_card_designs.sql",
            "Hard block", "admin/id_cards/assets/designs/", "position → honorary → category",
        ):
            self.assertIn(token, self.ops)

    @unittest.skipUnless(shutil.which("node"), "node is required for JS syntax check")
    def test_js_syntax(self):
        proc = subprocess.run(
            ["node", "--check", str(ROOT / "admin/js/id_card_designs.js")],
            capture_output=True, text=True,
        )
        self.assertEqual(proc.returncode, 0, proc.stderr)


if __name__ == "__main__":
    unittest.main()
