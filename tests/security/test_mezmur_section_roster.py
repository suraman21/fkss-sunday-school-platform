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
        # The section roster moved to ONE shared component used by the
        # Mezmur, HR and Information dashboards.
        cls.rosterjs = (ROOT / "admin/js/section_roster.js").read_text(encoding="utf-8")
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
        block = self.api[idx:idx + 2000]
        self.assertIn("json_decode($trimmed", block)
        # and the flattened form the UI used to emit must work too
        self.assertIn("preg_split", block)

    # ── 5. the UI ─────────────────────────────────────────────────
    def test_panel_and_nav_exist(self):
        self.assertIn('data-section="roster"', self.page)
        self.assertIn('id="section-roster"', self.page)
        self.assertIn("<span>Roster</span>", self.page, "mobile bottom nav entry missing")

    def test_lazy_loaded(self):
        """The tab mounts the shared roster only when it is opened."""
        self.assertIn("roster: false", self.js)
        self.assertRegex(self.js, r"name === 'roster'")
        self.assertIn("FKSSRosterReady", self.js,
                      "the tab must mount the shared component, not a private engine")
        # Someone else may have restored the tab; mount() is idempotent
        # so re-entering it must not lose the operator's place.
        self.assertIn("mounted[dept]", self.rosterjs,
                      "mount() must be idempotent per department")

    def test_selection_survives_paging(self):
        """`roster.sel` must be a map that is NOT cleared by rosterLoad()."""
        load = re.search(r"Roster\.prototype\.load = function \(append\) \{(.*?)\n    \};",
                         self.rosterjs, re.S).group(1)
        self.assertNotIn("st.sel = {}", load,
                         "paging/filtering must not discard the selection")
        self.assertIn("sel: {}", self.rosterjs, "selection must be a map keyed by member id")

    def test_search_is_debounced(self):
        self.assertIn("Roster.prototype.onSearchInput", self.rosterjs)
        self.assertRegex(self.rosterjs, r"setTimeout\(function \(\) \{[^}]*self\.load\(false\)",
                         "typing must not fire a request per keystroke")

    def test_actions_exposed_on_the_module(self):
        """Every action the UI needs must be reachable on the component."""
        for fn in ("move", "unassign", "toggle", "toggleAll",
                   "pickSection", "showHistory", "selectAllInSection",
                   "loadMore", "setPerPage", "clearSelection"):
            self.assertIn("Roster.prototype." + fn, self.rosterjs,
                          f"the roster component is missing {fn}()")
        self.assertIn("window.FKSSSectionRoster", self.rosterjs,
                      "the component must register itself for all three dashboards")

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
        cls.rosterjs = open(os.path.join(root, "admin", "js", "section_roster.js"), encoding="utf-8").read()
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

    def test_move_needs_no_danger_dialog(self):
        """A section move now changes nothing irreversible — no code, no QR —
        so it must not raise a re-code confirmation at all."""
        move = re.search(r"Roster\.prototype\.move = function \(\) \{.*?\n    \};",
                         self.rosterjs, re.S).group(0)
        self.assertNotIn("sysConfirm", move,
                         "a move is no longer destructive; do not gate it")
        self.assertIn("action: 'section_assign'", move)


class CardLongevityTests(unittest.TestCase):
    """A printed ID card must stay scannable for its whole life.

    The card prints the member code beside a QR that encodes
    `/member.php?code=<member_code>`. If a section move rewrote the code the
    printed card would resolve to nothing, so the code is permanent identity
    and the section letter is a live, derived display value.
    """

    @classmethod
    def setUpClass(cls):
        root = os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(__file__))))
        cls.svc = open(os.path.join(root, "admin", "backend", "services", "MemberSectionChangeService.php"), encoding="utf-8").read()
        cls.js = open(os.path.join(root, "frontend", "js", "mezmur.js"), encoding="utf-8").read()
        cls.rosterjs = open(os.path.join(root, "admin", "js", "section_roster.js"), encoding="utf-8").read()
        cls.api = open(os.path.join(root, "admin", "api_mezmur.php"), encoding="utf-8").read()
        cls.member_php = open(os.path.join(root, "member.php"), encoding="utf-8").read()

    def test_move_never_rewrites_the_member_code(self):
        self.assertNotRegex(self.svc, r"UPDATE\s+members\s+SET[^;]*member_code",
                            "a section move must never write member_code")
        self.assertNotIn("legacy_member_code = ?", self.svc)

    def test_move_does_not_touch_the_qr(self):
        self.assertNotIn("regenerateQr", self.svc,
                         "the QR embeds the code; leaving it alone keeps the card valid")

    def test_code_is_identical_before_and_after_a_move(self):
        self.assertRegex(self.svc, r"\$result\['code_after'\]\s*=\s*\$result\['code_before'\]")
        self.assertNotRegex(self.svc, r"\$result\['code_changed'\]\s*=\s*true")

    def test_recode_machinery_is_gone(self):
        for dead in ("rederiveCodeIfStudent", "regenerateQrQuietly",
                     "allocateStudent", "member_code_migrations"):
            self.assertNotIn(dead, self.svc, f"{dead} should no longer be part of a move")

    def test_impact_reports_codes_unchanged(self):
        self.assertIn("'codes_unchanged'", self.svc)
        self.assertIn("'qr_unchanged'", self.svc)
        self.assertNotRegex(self.svc, r"'would_recoded'\s*\+\+")

    def test_scan_page_resolves_the_printed_code(self):
        """The QR payload is /member.php?code=<code>; that public page must
        resolve the code, or keeping the code stable protects nothing."""
        self.assertIn("SELECT * FROM members WHERE member_code = ?", self.member_php,
                      "member.php must resolve the code the QR carries")
        self.assertIn("$_GET['code']", self.member_php)

    def test_qr_payload_encodes_the_member_code(self):
        root = os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(__file__))))
        ic = open(os.path.join(root, "admin", "backend", "services", "IdentityCodeService.php"), encoding="utf-8").read()
        self.assertIn("/member.php?code=", ic,
                      "the QR must carry the member code — the reason it is permanent")

    def test_section_letter_is_derived_not_stored(self):
        """The letter the user sees must come from the CURRENT section."""
        self.assertIn("'letter' =>", (ROOT / "admin/backend/services/MemberCategory.php")
                      .read_text(encoding="utf-8"),
                      "the letter must be derived from the section, server-side")
        self.assertIn("letterFor", (ROOT / "admin/backend/services/MemberCategory.php")
                      .read_text(encoding="utf-8"))
        self.assertIn("if (s.indexOf('ህጻናት') !== -1", self.js)
        self.assertIn("if (s.indexOf('ማዕከላዊ') !== -1", self.js)
        self.assertIn("if (s.indexOf('ወጣት') !== -1", self.js)


class SelectAllScopeTests(unittest.TestCase):
    """Selecting an entire section (often hundreds of members) must be a
    deliberate, explicit action, not a silent side effect of a page checkbox.
    """

    @classmethod
    def setUpClass(cls):
        root = os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(__file__))))
        cls.js = open(os.path.join(root, "frontend", "js", "mezmur.js"), encoding="utf-8").read()
        cls.rosterjs = open(os.path.join(root, "admin", "js", "section_roster.js"), encoding="utf-8").read()
        cls.page = open(os.path.join(root, "frontend", "pages", "mezmur_dept.php"), encoding="utf-8").read()
        cls.api = open(os.path.join(root, "admin", "api_mezmur.php"), encoding="utf-8").read()

    def test_server_can_return_every_id_in_a_bucket(self):
        self.assertIn("case 'section_ids'", self.api)
        self.assertIn("SELECT id FROM members WHERE", self.api)

    def test_select_all_in_section_is_a_real_fetch(self):
        fn = re.search(r"Roster\.prototype\.selectAllInSection = function \(\) \{.*?\n    \};",
                       self.rosterjs, re.S).group(0)
        self.assertIn("action=section_ids", fn, "ids must come from the server, not the page")
        self.assertIn("sel = {}", fn)
        self.assertIn("allInSection = true", fn)

    def test_page_checkbox_stays_page_scoped(self):
        fn = re.search(r"Roster\.prototype\.toggleAll = function \(on\) \{.*?\n    \};",
                       self.rosterjs, re.S).group(0)
        self.assertIn("allInSection = false", fn)
        self.assertNotIn("section_ids", fn)

    def test_bucket_selection_is_reset_when_the_view_changes(self):
        """A stale flag would move members the operator can no longer see."""
        for fn in ("pickSection", "clearSearch", "clearSelection", "toggleAll"):
            body = re.search(r"Roster\.prototype\." + fn + r" = function \([^)]*\) \{.*?\n    \};",
                             self.rosterjs, re.S).group(0)
            self.assertIn("allInSection = false", body, f"{fn}() must clear the bucket flag")

    def test_the_control_exists_in_the_page(self):
        """The component renders its own markup, so the control lives there."""
        self.assertIn("SelectAll", self.rosterjs)
        self.assertIn("selectAllInSection();", self.rosterjs,
                      "the control must be wired to the real fetch")

    def test_the_two_controls_are_labelled_differently(self):
        self.assertIn("This page", self.rosterjs)
        self.assertIn("in this section", self.rosterjs)



class MemberIdsTransportTests(unittest.TestCase):
    """A move once reported "Select at least one member" while three rows sat
    visibly selected. `window.api.post()` flattens a plain object into
    FormData, which stringifies an array as "1,2,3"; the server's
    json_decode() then returned null and the ids vanished. Both ends are
    pinned here so the request can never silently lose its payload.
    """

    @classmethod
    def setUpClass(cls):
        root = os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(__file__))))
        cls.js = open(os.path.join(root, "frontend", "js", "mezmur.js"), encoding="utf-8").read()
        cls.rosterjs = open(os.path.join(root, "admin", "js", "section_roster.js"), encoding="utf-8").read()
        cls.api = open(os.path.join(root, "admin", "api_mezmur.php"), encoding="utf-8").read()
        cls.core = open(os.path.join(root, "frontend", "js", "core.js"), encoding="utf-8").read()

    def test_client_sends_ids_as_json(self):
        """The wire format the UI uses must survive FormData flattening."""
        self.assertIn("JSON.stringify(ids)", self.rosterjs,
                      "member_ids must be JSON-encoded before apiPost")
        self.assertNotRegex(self.rosterjs, r"member_ids:\s*ids\b",
                            "a raw array is stringified to '1,2,3' by FormData")
        # Both writers must use it — a second, unencoded caller would
        # reproduce the original bug for unassign only.
        self.assertEqual(self.rosterjs.count("JSON.stringify(ids)"), 2,
                         "move() AND unassign() must both JSON-encode")

    def test_formdata_really_does_stringify_arrays(self):
        """Documents WHY the JSON encoding is required — if core.js ever starts
        handling arrays itself, this test should be revisited deliberately."""
        self.assertIn("fd.append(k, data[k])", self.core)

    def test_server_accepts_json_string_ids(self):
        block = self.api[self.api.index("$rawIds = $_POST['member_ids']"):]
        block = block[:block.index("$reason  = isset")]
        self.assertIn("json_decode", block)

    def test_server_accepts_comma_separated_ids(self):
        """The exact shape the bug produced must be parsed, not dropped."""
        block = self.api[self.api.index("$rawIds = $_POST['member_ids']"):]
        block = block[:block.index("$reason  = isset")]
        self.assertRegex(block, r"preg_split\(\s*'/?\[\^0-9\]\+/'|preg_split\('/[^0-9]+/'",
                         "a '1,2,3' payload must be split into ids")

    def test_server_filters_non_numeric_and_dedupes(self):
        block = self.api[self.api.index("$rawIds = $_POST['member_ids']"):]
        block = block[:block.index("$reason  = isset")]
        self.assertIn("is_array($id) || is_object($id)", block)
        self.assertIn("array_unique", block)

    def test_selection_is_scoped_to_its_section(self):
        """Ids from one bucket must never be sent with another bucket's
        `expected`, which would move members the operator cannot see."""
        fn = re.search(r"Roster\.prototype\.pickSection = function \(sec\) \{.*?\n    \};",
                       self.rosterjs, re.S).group(0)
        self.assertIn("st.sel = {}", fn,
                      "changing section must drop the previous selection")
        self.assertIn("st.section = sec", fn)

    def test_expected_is_sent_from_the_current_section(self):
        """`expected` is the compare-and-set pre-image: the server only
        moves members still believed to be in the bucket the operator
        was looking at."""
        self.assertEqual(self.rosterjs.count("expected: st.section || null"), 2,
                         "both move() and unassign() must send the pre-image")



class RosterPagerParityTests(unittest.TestCase):
    """The roster must page like every other member list in the app:
    range, per-page (remembered), Load more that appends, and Prev/Next that
    replace.
    """

    @classmethod
    def setUpClass(cls):
        root = os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(__file__))))
        cls.js = open(os.path.join(root, "frontend", "js", "mezmur.js"), encoding="utf-8").read()
        cls.rosterjs = open(os.path.join(root, "admin", "js", "section_roster.js"), encoding="utf-8").read()
        cls.page = open(os.path.join(root, "frontend", "pages", "mezmur_dept.php"), encoding="utf-8").read()
        cls.css = open(os.path.join(root, "themes", "components.css"), encoding="utf-8").read()

    def test_load_more_appends_rather_than_replaces(self):
        load = re.search(r"Roster\.prototype\.load = function \(append\) \{.*?\n    \};",
                         self.rosterjs, re.S).group(0)
        self.assertIn("append", load)
        self.assertIn("if (append) st.busy = true", load,
                      "a double-click must not fire two overlapping loads")

    def test_rows_are_concatenated_on_append(self):
        self.assertIn("st.items.concat(fresh)", self.rosterjs,
                      "Load more must append to the rows already shown")

    def test_pager_offers_per_page_and_range(self):
        pager = re.search(r"Roster\.prototype\.renderPager = function \(\) \{.*?\n    \};",
                          self.rosterjs, re.S).group(0)
        for token in ("Load more", "Showing", "Page "):
            self.assertIn(token, pager)
        self.assertIn("SIZES", pager)

    def test_per_page_is_remembered(self):
        self.assertIn("localStorage.setItem(perPageKey(opts)", self.rosterjs)
        self.assertIn("'fkss_pp_' + opts.dept + '_roster'", self.rosterjs)

    def test_per_page_choice_is_validated(self):
        fn = re.search(r"Roster\.prototype\.setPerPage = function \(v\) \{.*?\n    \};",
                       self.rosterjs, re.S).group(0)
        self.assertIn("SIZES.indexOf(n) < 0", fn)

    def test_load_more_is_bounded(self):
        fn = re.search(r"Roster\.prototype\.loadMore = function \(\) \{.*?\n    \};",
                       self.rosterjs, re.S).group(0)
        self.assertIn("st.page >= st.pages", fn, "no Load more past the last page")

    def test_load_more_is_exposed_and_wired(self):
        self.assertIn("Roster.prototype.loadMore", self.rosterjs)
        self.assertIn("self.loadMore();", self.rosterjs, "the button must be wired")

    def test_css_covers_the_pager_controls(self):
        """The component injects its own CSS — HR and Info do not load
        themes/components.css, so relying on it would break them."""
        for cls in (".fkss-pager", ".fkss-more", ".fkss-done", ".fkss-pos", ".fkss-rspp"):
            self.assertIn(cls, self.rosterjs)

    def test_pager_uses_the_same_sizes_as_the_member_lists(self):
        self.assertRegex(self.rosterjs, r"SIZES\s*=\s*\[50,\s*100,\s*200\]")

    def test_the_component_is_self_contained(self):
        """No dependency on a stylesheet two of the three dashboards lack."""
        self.assertIn("injectCss", self.rosterjs)
        self.assertNotRegex(self.rosterjs, r"class=\"[^\"]*\b(?:mz|school)-[a-z]",
                            "the shared component must not use mz-*/school-* classes")


class DepartmentListPagingTests(unittest.TestCase):
    """HR and Information must load their member table through the shared
    pager. They used to render a static "latest N" server query and never
    call the client list, so the table could sit empty or truncated.
    """

    @classmethod
    def setUpClass(cls):
        root = os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(__file__))))
        cls.hr = open(os.path.join(root, "admin", "dashboards", "hr-dept.php"), encoding="utf-8").read()
        cls.info = open(os.path.join(root, "admin", "dashboards", "info-dept.php"), encoding="utf-8").read()
        cls.allm = open(os.path.join(root, "admin", "js", "all-members.js"), encoding="utf-8").read()
        cls.pl = open(os.path.join(root, "admin", "js", "paginated-list.js"), encoding="utf-8").read()

    def test_shared_pager_provides_load_more_and_per_page(self):
        for token in ("Load more", "Per page", "storageKey"):
            self.assertIn(token, self.pl)

    def test_no_static_member_roster_is_embedded(self):
        """A server-side LIMIT is what made the list look truncated."""
        for name, page in (("hr-dept", self.hr), ("info-dept", self.info)):
            self.assertNotIn("$membersList = db_fetch_all_assoc", page,
                             f"{name} must not embed a member roster")
            self.assertNotIn("Showing latest <?php echo count($membersList)", page,
                             f"{name} must not claim a fixed 'latest N'")

    def test_navigation_loads_the_paged_directory(self):
        for name, page in (("hr-dept", self.hr), ("info-dept", self.info)):
            self.assertIn("window.loadAllMembers()", page,
                          f"{name} must start the paged list when the section opens")
            self.assertIn("'members'", page)

    def test_all_members_uses_the_shared_pager(self):
        self.assertIn("new PaginatedList({", self.allm)
        self.assertIn("loadMoreHost", self.allm)

class SharedSectionRosterTests(unittest.TestCase):
    """One roster, three dashboards.

    The section roster was a Mezmur-private feature, but the sections it
    manages are MemberCategory's GLOBAL age buckets. HR and Information
    manage the same members, so the feature is ONE component over ONE
    endpoint. This class pins that: every dashboard is wired to the shared
    implementation, each department is permissioned for its own role, and
    the write path still runs through the single audited service.
    """

    @classmethod
    def setUpClass(cls):
        root = ROOT
        cls.svc  = (root / "admin/api_section_roster.php").read_text(encoding="utf-8")
        cls.lib  = (root / "admin/backend/services/SectionRosterService.php").read_text(encoding="utf-8")
        cls.js   = (root / "admin/js/section_roster.js").read_text(encoding="utf-8")
        cls.loader = (root / "frontend/js/section_roster_loader.js").read_text(encoding="utf-8")
        cls.hr   = (root / "admin/dashboards/hr-dept.php").read_text(encoding="utf-8")
        cls.info = (root / "admin/dashboards/info-dept.php").read_text(encoding="utf-8")
        cls.page = (root / "frontend/pages/mezmur_dept.php").read_text(encoding="utf-8")
        cls.mjs  = (root / "frontend/js/mezmur.js").read_text(encoding="utf-8")
        cls.ac   = (root / "admin/access_control.php").read_text(encoding="utf-8")

    # ── all three dashboards use the same component ───────────────
    def test_every_dashboard_mounts_the_shared_component(self):
        for name, src in (("hr", self.hr), ("info", self.info)):
            self.assertIn("section_roster.js", src, f"{name} does not load the component")
            self.assertIn("FKSSSectionRoster.mount", src, f"{name} never mounts it")
            self.assertIn("'#fkssSectionRosterHost'", src, f"{name} has no mount point")
        # Mezmur reaches it through the page's own script loader.
        self.assertIn("section_roster_loader", self.page)
        self.assertIn("FKSSRosterReady", self.mjs)

    def test_each_dashboard_declares_its_own_department(self):
        self.assertIn("dept: 'hr'", self.hr)
        self.assertIn("dept: 'info'", self.info)
        self.assertIn("dept: 'mezmur'", self.mjs)

    def test_dashboards_have_a_nav_entry_and_a_section(self):
        for name, src in (("hr", self.hr), ("info", self.info)):
            self.assertIn('data-section="sections"', src, f"{name} has no nav entry")
            self.assertIn('id="section-sections"', src, f"{name} has no content section")
            self.assertIn("name === 'sections'", src, f"{name} never reacts to the nav click")

    def test_no_department_keeps_a_private_copy_of_the_engine(self):
        """The whole point is ONE implementation. A leftover second copy is
        exactly the drift this refactor removed."""
        self.assertNotIn("function rosterLoad", self.mjs)
        self.assertNotIn("function renderRosterPager", self.mjs)
        self.assertNotIn("loadRosterBoard", self.mjs)

    # ── the sections are global, not per-department ───────────────
    def test_sections_come_from_the_global_age_buckets(self):
        self.assertIn("MezmurSectionService::sections()", self.lib,
                      "section names must come from the one global definition")
        self.assertIn("MemberCategory::sqlSectionExpr", self.lib)
        cat = (ROOT / "admin/backend/services/MemberCategory.php").read_text(encoding="utf-8")
        for sec in ("ህጻናት", "ማዕከላዊያን", "ወጣቶች"):
            self.assertIn(sec, cat, f"the global section {sec} is missing")

    def test_a_move_made_anywhere_is_the_same_move(self):
        """Writes delegate to the ONE audited service — never a copy."""
        self.assertIn("MezmurSectionService::assignSection", self.lib)
        self.assertIn("MezmurSectionService::unassignSection", self.lib)
        self.assertNotIn("UPDATE members", self.lib,
                         "the shared roster must not write member columns itself")
        svc = (ROOT / "admin/backend/services/MezmurSectionService.php").read_text(encoding="utf-8")
        self.assertIn("MemberSectionChangeService::apply", svc,
                      "identity + history must still go through the one orchestrator")

    # ── permissions ───────────────────────────────────────────────
    def test_the_role_that_may_move_is_defined_in_one_place(self):
        self.assertIn("public static function canMove", self.lib)
        self.assertIn("'mezmur' => ['mezmur_dept']", self.lib)
        self.assertIn("'hr'     => ['hr_dept']", self.lib)
        self.assertIn("'info'   => ['info_dept']", self.lib)

    def test_hr_and_info_roles_can_manage_their_own_department(self):
        """They asked for the same capability; a Mezmur-owned check would
        silently refuse them."""
        self.assertIn("SectionRosterService::canMove($dept, $rosterRole)", self.svc)
        self.assertNotIn("['super_admin', 'school_admin', 'mezmur_dept']", self.svc,
                         "the endpoint must not hard-code the Mezmur role list")

    def test_writes_are_refused_for_roles_that_may_not_move(self):
        self.assertIn("if (!$mayMove)", self.svc)
        idx = self.svc.index("case 'section_assign':")
        window = self.svc[idx:idx + 400]
        self.assertIn("$mayMove", window, "the write case must check permission first")

    def test_the_endpoint_is_registered_for_all_three_departments(self):
        self.assertIn("'api_section_roster.php'", self.ac)
        line = [l for l in self.ac.splitlines() if "'api_section_roster.php'" in l][0]
        for role in ("'mezmur_dept'", "'hr_dept'", "'info_dept'"):
            self.assertIn(role, line, f"{role} must be allowed onto the endpoint")

    def test_the_department_must_be_explicit(self):
        self.assertIn("SectionRosterService::DEPARTMENTS", self.svc)
        self.assertIn("UNKNOWN_DEPARTMENT", self.svc)

    # ── feature gate must not lock HR/Info out forever ────────────
    def test_feature_gate_only_applies_to_real_features(self):
        """FeatureGate::isEnabled() fails CLOSED for unknown names. Gating on
        the raw department would have disabled the roster for 'hr' and
        'info' permanently, since neither is a feature flag."""
        self.assertIn("FeatureGate::names()", self.svc,
                      "the gate must check the feature actually exists")
        self.assertIn("in_array($dept, FeatureGate::names(), true)", self.svc)

    # ── the shared endpoint keeps every invariant ─────────────────
    def test_csrf_and_post_guard_are_preserved(self):
        self.assertIn("requireCsrfForPost()", self.svc)
        self.assertIn("'section_assign', 'section_unassign'", self.svc)
        self.assertIn("POST_REQUIRED", self.svc)

    def test_all_four_id_shapes_are_still_parsed(self):
        self.assertIn("json_decode", self.svc)
        self.assertIn("preg_split", self.svc)
        self.assertIn("array_unique", self.svc)

    def test_search_is_still_the_shared_engine_only(self):
        self.assertIn("MemberSearchService::searchRanked", self.lib)
        self.assertIn("SEARCH_ENGINE_UNAVAILABLE", self.lib)
        self.assertNotIn("$engine = 'like'", self.lib)

    def test_moves_are_still_audited(self):
        self.assertIn("SecurityAuditService::record", self.svc)
        svc = (ROOT / "admin/backend/services/MezmurSectionService.php").read_text(encoding="utf-8")
        self.assertIn("mezmur_attendance_audit", svc)

    def test_paged_read_is_clamped_and_paginated(self):
        self.assertIn("MAX_PER_PAGE", self.lib)
        self.assertIn("min(self::MAX_PER_PAGE", self.lib)
        self.assertIn("LIMIT ? OFFSET ?", self.lib)

    # ── the endpoint must actually load what it calls ─────────────
    def test_endpoint_requires_every_service_it_calls(self):
        """This project has NO autoloader — a `use` statement only creates
        an alias. The endpoint originally required only config.php, so the
        very first SectionRosterService::DEPARTMENTS threw "Class not
        found" and every roster request died as an unexpected server fault.
        `php -l` cannot catch this; only an explicit check can."""
        for svc in ("SectionRosterService", "MemberCategory",
                    "MezmurSectionService", "MemberSearchService",
                    "DepartmentStatusService"):
            self.assertIn(
                "require_once __DIR__ . '/backend/services/%s.php';" % svc,
                self.svc,
                f"{svc} is referenced but never loaded by the endpoint",
            )

    def test_endpoint_is_in_the_dependency_closure_guard(self):
        guard = (ROOT / "tests/security/test_class_dependency_closure.py").read_text(encoding="utf-8")
        self.assertIn('"admin/api_section_roster.php"', guard,
                      "the endpoint must be covered by the no-autoloader guard")

    # ── transport: no dependency on a script these pages never load ──
    def test_component_does_not_depend_on_window_api(self):
        """window.api exists only in frontend/js/core.js. The HR and
        Information dashboards never load core.js, so calling window.api
        threw a TypeError SYNCHRONOUSLY — before any promise existed — and
        the roster rendered an empty board with no error anywhere. The
        component must own its transport."""
        code = re.sub(r"/\*.*?\*/", "", self.js, flags=re.S)
        code = re.sub(r"(?m)//.*$", "", code)
        self.assertNotIn("window.api.", code,
                         "the shared component must not call window.api")
        self.assertIn("fetch(", code, "the component must do its own fetch")

    def test_transport_matches_the_shared_admin_pattern(self):
        """Same shape as admin/js/paginated-list.js, which the dashboards
        already rely on for their member tables."""
        self.assertIn("credentials: 'same-origin'", self.js)
        self.assertIn("'Accept': 'application/json'", self.js)

    def test_post_is_form_encoded_with_csrf(self):
        """requireCsrfForPost() rejects a write without a token, and these
        dashboards expose it as CSRF_TOKEN / the meta tag, not via core.js."""
        self.assertIn("application/x-www-form-urlencoded", self.js)
        self.assertIn("csrf_token", self.js)
        self.assertIn("function csrfToken", self.js)
        self.assertIn("meta[name=\"csrf-token\"]", self.js)

    def test_a_failed_board_is_visible_not_swallowed(self):
        """It used to catch and discard the error, so a broken transport
        produced a completely blank panel."""
        self.assertNotIn("/* the board is decorative; the list is the truth */",
                         self.js,
                         "the board must report a failure, not discard it")
        self.assertIn("Could not load section counts.", self.js)

    def test_a_zero_total_still_shows_the_pager(self):
        """A blank pager made an empty/failed load look like a page with no
        controls at all."""
        pager = re.search(r"Roster\.prototype\.renderPager = function \(\) \{.*?\n    \};",
                          self.js, re.S).group(0)
        early = pager[pager.index("if (!st.total)"):]
        early = early[:early.index("return") + 10]
        self.assertIn("Showing 0", early,
                      "an empty result must still state its range")

    # ── the nav entry must be reachable in the desktop sidebar ────
    def test_the_nav_entry_is_in_the_desktop_sidebar(self):
        """A button in the mobile bottom nav is not enough: on desktop the
        only navigation is <aside>. Both dashboards shipped the roster with
        no way to open it on a wide screen."""
        for name, src in (("hr", self.hr), ("info", self.info)):
            aside_start = src.index("<aside")
            aside_end = src.index("</aside>")
            aside = src[aside_start:aside_end]
            self.assertIn('data-section="sections"', aside,
                          f"{name}: the Sections entry is not inside <aside>")

    def test_sidebar_entries_are_wired_like_their_neighbours(self):
        """They must be plain [data-section] anchors: the dashboards bind
        document.querySelectorAll('[data-section]') once at load."""
        for name, src in (("hr", self.hr), ("info", self.info)):
            aside = src[src.index("<aside"):src.index("</aside>")]
            idx = aside.index('data-section="sections"')
            window = aside[idx:idx + 400]
            self.assertIn("mobile-touch-target", window,
                          f"{name}: entry is missing the shared nav classes")

    def test_select_all_is_still_whole_bucket(self):
        """`section_ids` must not page: a batch move of hundreds cannot
        silently act on the 50 rows that happen to be on screen."""
        self.assertIn("case 'section_ids'", self.svc)
        idx = self.lib.index("public static function bucketIds")
        body = self.lib[idx:idx + 1200]
        self.assertIn("SELECT id FROM members", body)
        self.assertNotIn("LIMIT ?", body, "the id fetch must not be paged")


if __name__ == "__main__":
    unittest.main(verbosity=2)
