"""
Mezmur section roster — assign / promote / unassign contract
═════════════════════════════════════════════════════════════════════════════
Pins the behaviour of the section-management feature added to the Mezmur
dashboard, and the invariants that make it safe:

  • "Unassigned" is a COMPUTED bucket (the '—' fall-through arm of
    MemberCategory::sqlSectionExpr), not a new enum value
  • moving a member writes NULL — never '' — because age_group is an ENUM
  • every move is audited and compares against a pre-image, so a
    concurrent move cannot be silently stolen
  • the roster read uses the shared ranked search engine and degrades to
    LIKE only when the engine is genuinely unavailable
  • the member code is never rewritten by a section move

Import-only: the suite asserts on source text, like the sibling
test_section_source_of_truth.py, so it needs no database.
"""
import re
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]


class SectionRosterContractTests(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.svc = (ROOT / "admin/backend/services/MezmurSectionService.php").read_text(encoding="utf-8")
        cls.api = (ROOT / "admin/api_mezmur.php").read_text(encoding="utf-8")
        cls.page = (ROOT / "frontend/pages/mezmur_dept.php").read_text(encoding="utf-8")
        cls.js = (ROOT / "frontend/js/mezmur.js").read_text(encoding="utf-8")
        cls.cat = (ROOT / "admin/backend/services/MemberCategory.php").read_text(encoding="utf-8")
        cls.css = (ROOT / "themes/components.css").read_text(encoding="utf-8")

    # ── 1. the unassigned bucket is computed, not stored ──────────
    def test_unassigned_is_the_sql_fallthrough_sentinel(self):
        """The bucket must be the same literal sqlSectionExpr() emits."""
        else_arm = re.search(r"ELSE '([^']*)'\s*END", self.cat).group(1)
        const = re.search(r"const UNASSIGNED = '([^']*)';", self.svc).group(1)
        self.assertEqual(
            const, else_arm,
            "MezmurSectionService::UNASSIGNED must equal the sqlSectionExpr() ELSE literal",
        )
        self.assertEqual(ord(const), 0x2014, "the sentinel must be an em dash")

    def test_unassigned_is_never_written_into_a_section_column(self):
        """'unassigned' is a label, not a value any column may hold."""
        # Any SQL statement that sets the section columns must not mention it.
        for stmt in re.findall(r"(?:UPDATE|INSERT INTO)\s+members.*?(?:\"|;)", self.svc, re.S):
            self.assertNotIn("unassigned", stmt.lower(),
                             "the bucket must stay computed, never persisted")
        # And the update really binds NULL, not a sentinel string.
        seg = self.svc[self.svc.index("foreach ($toMove"):][:900]
        self.assertNotIn("'unassigned'", seg)

    def test_roster_filters_on_the_sentinel_not_null(self):
        """sqlSectionExpr never returns NULL, so an IS NULL test would be empty."""
        self.assertIn("$secExpr = '—'", self.api,
                      "the unassigned roster filter must compare against '—'")
        self.assertIn("$secExpr IS NULL", self.api,
                      "keep the NULL fallback for older installations")

    # ── 2. the write path ─────────────────────────────────────────
    def test_unassign_writes_null_never_empty_string(self):
        """age_group is an ENUM; '' aborts the statement under strict mode."""
        seg = self.svc[self.svc.index("foreach ($toMove"):]
        self.assertIn("$unassigning ? null : $toSection", seg)
        self.assertIn("$unassigning ? null : (string)$toGroup", seg)
        self.assertNotRegex(
            seg[:1200], r"\$unassigning \? '' :",
            "writing '' into an ENUM column would roll back the batch",
        )

    def test_move_is_transactional(self):
        self.assertIn("begin_transaction()", self.svc)
        self.assertIn("$conn->commit()", self.svc)
        self.assertIn("$conn->rollback()", self.svc)

    def test_move_compares_against_a_preimage(self):
        self.assertIn("expectedSection", self.svc)
        self.assertIn("moved by someone else", self.svc)

    def test_batch_is_capped(self):
        self.assertIn("MAX_BATCH", self.svc)
        self.assertRegex(self.svc, r"const MAX_BATCH = \d+;")

    def test_member_code_is_never_rewritten(self):
        """A section move must not touch identity — printed cards depend on it."""
        upd = re.search(
            r"UPDATE members\s+SET ([^;]*?)WHERE", self.svc, re.S,
        ).group(1)
        self.assertNotIn("member_code", upd)
        self.assertIn("current_section", upd)
        self.assertIn("age_group", upd)

    def test_every_move_is_audited(self):
        self.assertIn("mezmur_attendance_audit", self.svc)
        self.assertIn("AUDIT_ASSIGN", self.svc)
        self.assertIn("AUDIT_UNASSIGN", self.svc)

    # ── 3. the read path ──────────────────────────────────────────
    def test_roster_uses_the_shared_search_engine(self):
        self.assertIn("MemberSearchService::searchRanked", self.api,
                      "the roster search must go through the ranked engine")
        self.assertIn("'engine'  => $engine", self.api)

    def test_search_degrades_but_never_lies(self):
        """An empty engine result must stay empty — never an unfiltered list."""
        self.assertIn("Honest empty result", self.api)
        self.assertIn("$engine = 'like'", self.api)

    def test_roster_scopes_to_active_and_department_exclusions(self):
        self.assertIn(
            "DepartmentStatusService::exclusionSql($conn, 'mezmur'", self.api,
            "the roster must honour the same department-exclusion predicate",
        )

    def test_roster_is_paginated(self):
        self.assertIn("LIMIT ? OFFSET ?", self.api)

    # ── 4. the API surface ────────────────────────────────────────
    def test_actions_are_post_guarded(self):
        self.assertIn("'section_assign'", self.api)
        self.assertIn("'section_unassign'", self.api)
        guard = re.search(r"\$__postActions = \[(.*?)\];", self.api, re.S).group(1)
        self.assertIn("'section_assign'", guard)
        self.assertIn("'section_unassign'", guard)

    def test_actions_are_role_gated(self):
        idx = self.api.index("case 'section_assign':")
        window = self.api[idx:idx + 900]
        self.assertIn("super_admin", window)
        self.assertIn("mezmur_dept", window)
        self.assertIn("permission", window)

    def test_member_ids_may_arrive_json_encoded(self):
        idx = self.api.index("case 'section_assign':")
        self.assertIn("json_decode($rawIds", self.api[idx:idx + 1500])

    # ── 5. the UI ─────────────────────────────────────────────────
    def test_panel_and_nav_exist(self):
        self.assertIn('data-section="roster"', self.page)
        self.assertIn('id="section-roster"', self.page)
        self.assertIn("<span>Roster</span>", self.page, "mobile bottom nav entry missing")

    def test_lazy_loaded(self):
        self.assertIn("roster: false", self.js)
        self.assertRegex(self.js, r"name === 'roster' && !tabLoaded\.roster")

    def test_selection_survives_paging(self):
        """`roster.sel` must be a map that is NOT cleared by rosterLoad()."""
        load = re.search(r"function rosterLoad\(\)\s*\{(.*?)\n    \}", self.js, re.S).group(1)
        self.assertNotIn("roster.sel = {}", load,
                         "paging/filtering must not discard the selection")
        self.assertIn("sel: {}", self.js, "roster.sel must be a map keyed by member id")

    def test_search_is_debounced(self):
        self.assertIn("function rosterSearchInput", self.js)
        self.assertRegex(self.js, r"setTimeout\(function \(\) \{[^}]*rosterLoad\(\)")

    def test_actions_exposed_on_the_module(self):
        for fn in ("rosterMove", "rosterUnassign", "rosterToggle",
                   "rosterToggleAll", "rosterPickSection", "rosterHistory"):
            self.assertIn(fn + ":", self.js, f"Mezmur.{fn} is not exported")

    def test_css_is_mobile_first(self):
        self.assertIn(".mz-sec-board", self.css)
        self.assertIn(".mz-roster-bar", self.css)
        self.assertIn("@media (max-width: 720px)", self.css)


if __name__ == "__main__":
    unittest.main(verbosity=2)
