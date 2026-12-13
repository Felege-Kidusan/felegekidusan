"""ID-card findings patch batch R1 — contracts from docs/audits/id-card-system-deep-analysis.md.

  SEC-01  viewer passes member_code-derived values into JS only via json_encode
  BUG-01  member.php resolves R2 photo URLs before falling back to local paths
  BUG-02  card age uses MemberAge::years — same algorithm as the verify page
  BUG-03  verification badge never claims "Active Member" for non-active accounts
  BUG-04  qr_diagnostic encodes a real URL (and loads config absolutely)
  DEBT-01 eligibility rule single-sourced in MemberDirectoryService
  DEBT-02 expiry (+4 years) single-sourced in eth_date_helper for both PHP pages
  DEBT-03 class_exists('QRcode') spelling consistent with every other call site
  OPS-01  web renumbering audit runs on the OPEN connection (before close)
  DOC-01  member.php header no longer describes sequential codes
  DOC-03  sql/017 documents both renumbering runners (CLI + web)
"""

import shutil
import subprocess
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
PHP = shutil.which("php")


def rd(rel: str) -> str:
    return (ROOT / rel).read_text(encoding="utf-8")


class IdCardFindingsR1Tests(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.view = rd("admin/id_cards/view_id_card.php")
        cls.generate = rd("admin/id_cards/generate_id_card.php")
        cls.member_page = rd("member.php")
        cls.helper = rd("admin/id_cards/libs/eth_date_helper.php")
        cls.directory_js = rd("admin/js/id-card-directory.js")
        cls.directory_svc = rd("admin/backend/services/MemberDirectoryService.php")
        cls.identity = rd("admin/backend/services/IdentityCodeService.php")
        cls.diagnostic = rd("admin/id_cards/qr_diagnostic.php")
        cls.migration = rd("admin/api_identity_migration.php")
        cls.sql017 = rd("sql/017_identity_codes.sql")

    # ── SEC-01: no raw echo into the inline JS string ───────────────
    def test_viewer_member_code_reaches_js_via_json_encode(self):
        self.assertIn("json_encode($filename", self.view)
        self.assertNotIn('const memberCode = "<?php echo', self.view)
        self.assertNotIn('echo $filename; ?>', self.view)

    # ── BUG-02: shared age service on the card ──────────────────────
    def test_viewer_uses_shared_age_service(self):
        self.assertIn("MemberAge.php", self.view)
        self.assertIn("MemberAge::years($member)", self.view)
        # The old Ethiopian-year heuristic is gone from the viewer.
        self.assertNotIn("$currentYearEth", self.view)
        self.assertNotIn("$gcMonth", self.view)

    # ── DEBT-02: one PHP expiry implementation + JS parity ──────────
    def test_expiry_single_sourced_in_php_helper(self):
        self.assertIn("function idCardExpiryDate", self.helper)
        self.assertIn("+4 years", self.helper)
        # isExpired delegates to the shared helper.
        self.assertIn("idCardExpiryDate($generatedDate)", self.helper)
        # Both PHP surfaces call it; neither does its own date math.
        self.assertIn("idCardExpiryDate($issueDateGregorian)", self.view)
        self.assertIn("idCardExpiryDate($member['id_card_generated_at'])", self.member_page)
        self.assertNotIn("' + 4 years'", self.view)
        self.assertNotIn("' + 4 years'", self.member_page)

    def test_directory_js_expiry_mirrors_php_rule(self):
        # Client-side mirror of the +4y rule — parity is by pin, not by share.
        self.assertIn("getFullYear() + 4", self.directory_js)
        self.assertIn("+4 years", self.helper)

    # ── BUG-01: R2-aware photo on the public verification page ──────
    def test_member_page_resolves_r2_photo_urls(self):
        self.assertIn("MemberPhotoMediaService.php", self.member_page)
        self.assertIn("MemberPhotoMediaService::publicUrl", self.member_page)
        # Local path normalization remains as the non-R2 fallback.
        self.assertIn("'admin/' . $p", self.member_page)

    # ── BUG-03: status-aware verification badge ─────────────────────
    def test_member_page_badge_respects_account_status(self):
        self.assertIn("($member['status'] ?? 'active') === 'active'", self.member_page)
        self.assertIn("fa-circle-minus", self.member_page)
        self.assertIn("htmlspecialchars(ucfirst((string)$member['status']", self.member_page)

    # ── DOC-01: stale header wording removed ────────────────────────
    def test_member_page_header_not_describing_sequential_codes(self):
        self.assertNotIn("short sequential values", self.member_page)
        # The hardening rationale itself must stay.
        self.assertIn("rate-limits lookups per client IP", self.member_page)

    # ── DEBT-01: eligibility single-sourced ─────────────────────────
    def test_eligibility_rule_has_one_definition(self):
        self.assertIn("public const ID_CARD_ELIGIBLE_STATUS = 'active'", self.directory_svc)
        self.assertIn("function idCardEligibilitySql", self.directory_svc)
        self.assertIn("self::idCardEligibilitySql()", self.directory_svc)
        self.assertIn("self::ID_CARD_ELIGIBLE_STATUS", self.directory_svc)
        # generate embeds the shared rule instead of re-implementing it.
        self.assertIn("MemberDirectoryService::idCardEligibilitySql()", self.generate)
        self.assertIn("MemberDirectoryService::ID_CARD_ELIGIBLE_STATUS", self.generate)
        self.assertNotIn("in_array($member['registration_type']", self.generate)
        # The old sync-by-comment copies are gone from both sides.
        self.assertNotIn("Keep in sync with", self.generate)
        self.assertNotIn("Keep in sync with generate_id_card", self.directory_svc)

    def test_generate_keeps_its_runtime_guards(self):
        self.assertIn("$pdo instanceof PDO", self.generate)
        self.assertIn("IdentityCodeService::", self.generate)
        self.assertIn("libs/qr_loader.php", self.generate)

    # ── BUG-04: diagnostic QR content + absolute config include ─────
    def test_qr_diagnostic_encodes_a_real_url(self):
        self.assertIn("rtrim((string)SITE_URL, '/') . '/test'", self.diagnostic)
        self.assertNotIn("\"' . SITE_URL . '/test\"", self.diagnostic)
        self.assertIn("require_once __DIR__ . '/../config.php'", self.diagnostic)

    # ── DEBT-03: consistent QRcode class probe ──────────────────────
    def test_identity_service_class_probe_spelling(self):
        self.assertIn("class_exists('QRcode')", self.identity)
        self.assertNotIn("class_exists('\\\\QRcode')", self.identity)

    # ── OPS-01: audit before close in the web renumbering runner ────
    def test_migration_audit_runs_on_open_connection(self):
        record_at = self.migration.find("SecurityAuditService::record(")
        close_at = self.migration.find("$conn->close()")
        self.assertGreater(record_at, 0)
        self.assertGreater(close_at, 0)
        self.assertLess(record_at, close_at, "audit must be recorded before the connection closes")
        self.assertNotIn("$GLOBALS['conn']", self.migration)

    # ── DOC-03: sql/017 documents both runners ─────────────────────
    def test_sql017_documents_both_renumbering_runners(self):
        self.assertIn("admin/tools/migrate_identity_codes.php", self.sql017)
        self.assertIn("admin/api_identity_migration.php", self.sql017)

    # ── untouched contracts that must survive the batch ─────────────
    def test_unchanged_contracts_survive(self):
        self.assertIn("MemberCodeFormat::html", self.member_page)
        self.assertIn("isLoggedIn()", self.view)
        self.assertIn("'qr_member_' . (int)$member_id . '.png'", self.view)
        self.assertIn("'/member.php?code='", self.generate)

    def test_php_syntax(self):
        if not PHP:
            self.skipTest("php CLI not available")
        for rel in [
            "admin/id_cards/view_id_card.php",
            "admin/id_cards/generate_id_card.php",
            "admin/id_cards/qr_diagnostic.php",
            "admin/id_cards/libs/eth_date_helper.php",
            "admin/backend/services/IdentityCodeService.php",
            "admin/backend/services/MemberDirectoryService.php",
            "admin/api_identity_migration.php",
            "member.php",
        ]:
            with self.subTest(file=rel):
                result = subprocess.run([PHP, "-l", str(ROOT / rel)], capture_output=True, text=True)
                self.assertEqual(result.returncode, 0, result.stdout + result.stderr)


if __name__ == "__main__":
    unittest.main()
