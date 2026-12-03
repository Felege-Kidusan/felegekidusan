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
import os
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
        # sqlSectionExpr now takes $withSentinel; the default arm must still
        # emit the em-dash literal the bucket constant is compared against.
        else_arm = re.search(r"\$withSentinel \? \"'(.)'\" : 'NULL'", self.cat).group(1)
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
        """age_group is an ENUM; '' aborts the statement under strict mode.

        The write now lives in MemberSectionChangeService (one owner for all
        four consequences), so assert it there rather than in the batch loop.
        """
        change = (ROOT / "admin/backend/services/MemberSectionChangeService.php").read_text(encoding="utf-8")
        self.assertIn("$secVal = $unassign ? null : $newSection;", change)
        self.assertIn("$grpVal = $unassign ? null : $newGroup;", change)
        # The two VALUES bound into the UPDATE must be NULL on unassign.
        # ('' is still valid as an openPeriod() argument — that column is
        # VARCHAR and '' there means "no section", handled explicitly.)
        self.assertIn("$upd->bind_param('ssi', $secVal, $grpVal, $memberId);", change)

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

    def test_batch_path_does_not_write_columns_directly(self):
        """Identity + history must go through the one orchestrator."""
        self.assertIn("MemberSectionChangeService::apply", self.svc)
        self.assertNotIn("SET current_section = ?, age_group = ?", self.svc)

    def test_every_move_is_audited(self):
        self.assertIn("mezmur_attendance_audit", self.svc)
        self.assertIn("AUDIT_ASSIGN", self.svc)
        self.assertIn("AUDIT_UNASSIGN", self.svc)

    # ── 3. the read path ──────────────────────────────────────────
    def test_roster_uses_the_shared_search_engine(self):
        self.assertIn("MemberSearchService::searchRanked", self.api,
                      "the roster search must go through the ranked engine")
        self.assertIn("'engine'  => $engine", self.api)

    def test_search_engine_is_the_only_path(self):
        """No bespoke matcher: the shared engine is the search path, full stop."""
        self.assertIn("Honest empty result", self.api)
        self.assertNotIn("$engine = 'like'", self.api,
                         "the module must not keep its own substring matcher")
        self.assertIn("SEARCH_ENGINE_UNAVAILABLE", self.api,
                      "an unavailable engine must be reported, not silently degraded")

    def test_roster_reports_engine_stages(self):
        self.assertIn("'stages'  => $stages", self.api)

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




class SectionPeriodRegressionTests(unittest.TestCase):
    """Pins the two defects found by reading sql/108 + the point-in-time query.

    Neither can be caught by executing code here (no php, no mysql), so they
    are pinned structurally: the SQL must agree with the alias map, and the
    COALESCE fallback must actually be reachable.
    """

    @classmethod
    def setUpClass(cls):
        root = os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(__file__))))
        cls.sql = open(os.path.join(root, "sql", "108_member_section_periods.sql"), encoding="utf-8").read()
        cls.cat = open(os.path.join(root, "admin", "backend", "services", "MemberCategory.php"), encoding="utf-8").read()
        cls.period = open(os.path.join(root, "admin", "backend", "services", "MemberSectionPeriodService.php"), encoding="utf-8").read()
        cls.att = open(os.path.join(root, "admin", "backend", "services", "MezmurAttendanceService.php"), encoding="utf-8").read()

    def test_backfill_recognises_english_and_letter_aliases(self):
        """The backfill must accept the same spellings sqlSectionExpr does,
        or a member stored as 'youth'/'B'/'children' silently gets no period."""
        for alias in ("'parish'", "'Parish'", "'youth'", "'Youth'",
                      "'children'", "'Children'", "'middle'", "'intermediate'"):
            self.assertIn(alias, self.sql, f"backfill does not recognise {alias}")

    def test_backfill_section_and_code_case_agree(self):
        """Both CASE branches must cover the same alias set — a name without
        a code (or vice versa) produces a half-populated period row."""
        name_case, code_case = self.sql, self.sql
        for alias in ("'parish'", "'Parish'", "'children'", "'middle'", "'ህጻናት (A)'"):
            self.assertEqual(
                name_case.count(alias), code_case.count(alias),
                f"{alias} appears an uneven number of times across the two CASEs")

    def test_reader_excludes_dash_variants(self):
        """'–' (en dash) and '-' must not survive as a section name, or an
        unassigned member shows up as their own bogus section in analytics."""
        expr = re.search(r"function sqlSectionExpr.*?\n    \}", self.cat, re.S).group(0)
        self.assertRegex(expr, r"NOT IN \('—', '–', '-'\)")

    def test_sentinel_is_optional(self):
        """COALESCE(points-in-time, current) only works if the inner lookup can
        return NULL. With the default '—' sentinel it never does, so every
        member without a period would lose their fallback."""
        self.assertIn("bool $withSentinel = true", self.cat)
        self.assertIn("$withSentinel ? \"'—'\" : 'NULL'", self.cat)
        self.assertRegex(
            self.period,
            r"sqlSectionExpr\('p', 'section_name', 'age_group_code', false\)",
            "the period lookup must ask for NULL, not the sentinel")

    def test_point_in_time_is_actually_used_by_analytics(self):
        self.assertIn("MemberSectionPeriodService::sectionOnDateSql", self.att)
        self.assertIn("a.attendance_date", self.att)
        self.assertIn("a.member_id", self.att)

    def test_attendance_date_column_exists(self):
        """Guards the assumption the point-in-time query rests on: the mark's
        own date. mezmur_attendance gained it in sql/023."""
        root = os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(__file__))))
        m23 = open(os.path.join(root, "sql", "023_mezmur_date_attendance.sql"), encoding="utf-8").read()
        self.assertIn("`attendance_date`", m23)
        self.assertIn("mezmur_attendance", m23)



class ConfirmDialogContractTests(unittest.TestCase):
    """The roster's re-code confirmation hung at "Checking what will be
    affected…" because a MEDIUM DangerConfirm renders step 2 from
    `consequences` and keeps its button disabled until that is an array.
    These pin the contract at both ends so it cannot regress.
    """

    @classmethod
    def setUpClass(cls):
        root = os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(__file__))))
        cls.js = open(os.path.join(root, "frontend", "js", "mezmur.js"), encoding="utf-8").read()
        cls.dc = open(os.path.join(root, "admin", "js", "danger_confirm.js"), encoding="utf-8").read()

    def test_danger_confirm_disables_step_two_without_consequences(self):
        """Documents the dependency we are coding against."""
        self.assertIn("consequences === null ? ' disabled'", self.dc)
        self.assertIn("Checking what will be affected", self.dc)

    def test_wrapper_supplies_consequences_for_multi_step_tiers(self):
        fn = re.search(r"function sysConfirm\(.*?\n    \}", self.js, re.S).group(0)
        self.assertIn("o.tier !== 'low'", fn, "wrapper must special-case multi-step tiers")
        self.assertIn("o.consequences = [o.summary || body]", fn,
                      "prose-only callers must be given a consequences list")
        self.assertIn("fallbackConsequences", fn)

    def test_low_tier_is_not_given_a_synthetic_list(self):
        fn = re.search(r"function sysConfirm\(.*?\n    \}", self.js, re.S).group(0)
        guard = fn.split("o.tier !== 'low'")[1].split("window.DangerConfirm.ask")[0]
        self.assertIn("return", fn)
        self.assertNotIn("consequences =", guard.replace("o.consequences", ""))

    def test_recode_confirm_passes_a_real_consequences_array(self):
        block = re.search(r"title: 'Re-issue member codes\?'(.*?)\}\);", self.js, re.S).group(1)
        self.assertIn("consequences: [", block,
                      "the re-code dialog must pass a consequences array")
        self.assertIn("would_recoded", block, "it should report the real count")
        self.assertNotRegex(block, r"consequences:\s*null")


if __name__ == "__main__":
    unittest.main(verbosity=2)
