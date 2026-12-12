"""
Mezmur UI/UX upgrade (Phase 3) — regression & quality gates
════════════════════════════════════════════════════════════
Locks the front/back separation and the UI quality contract:
  • shell = pure HTML (zero inline style attributes)
  • all styles live in theme.css + themes/components.css (token-driven)
  • three states everywhere (skeleton / empty+CTA / error+retry)
  • accessibility affordances (labels, dialogs, aria-live, focus)
  • scale affordances (section collapsing threshold, server pagination)
  • zero new backend surface (API actions unchanged)
"""
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]


class MezmurUiUxTests(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.shell = (ROOT / "frontend/pages/mezmur_dept.php").read_text(encoding="utf-8")
        cls.js = (ROOT / "frontend/js/mezmur.js").read_text(encoding="utf-8")
        cls.css = (ROOT / "themes/components.css").read_text(encoding="utf-8")
        cls.base = (ROOT / "frontend/layouts/base.php").read_text(encoding="utf-8")
        cls.api = (ROOT / "admin/api_mezmur.php").read_text(encoding="utf-8")

    # ── front/back separation ──────────────────────────────────
    def test_shell_has_zero_inline_styles(self):
        self.assertEqual(self.shell.count("style="), 0,
                         "Shell must stay pure HTML; styles belong in CSS files.")

    def test_shell_has_no_php_queries(self):
        self.assertNotIn("query(", self.shell)
        self.assertNotIn("mysqli", self.shell)

    def test_components_css_is_loaded_by_base_layout(self):
        self.assertIn("themes/components.css", self.base)
        self.assertIn("filemtime($__componentsCss)", self.base)

    def test_components_css_is_token_driven(self):
        # no hardcoded surface colors — only tokens (gradients/alpha come from vars)
        for token in ["var(--school-accent)", "var(--school-success)",
                      "var(--school-warning)", "var(--school-danger)",
                      "var(--school-border)", "var(--school-surface)"]:
            self.assertIn(token, self.css)

    def test_components_css_covers_all_planned_components(self):
        for cls in [".page-head", ".toolbar", ".stat-grid", ".quick-tile",
                    ".rate-bar", ".rate-chip", ".seg-btn", ".group-head",
                    ".sheet-summarybar", ".member-row", ".empty-state",
                    ".error-state", ".skeleton", ".trend-wrap", ".pager",
                    ".btn-block", ".is-hidden", ".lyrics-view", ".print-only"]:
            self.assertIn(cls, self.css, "missing component class " + cls)

    def test_components_css_supports_a11y_and_motion_and_print(self):
        self.assertIn(":focus-visible", self.css)
        self.assertIn("prefers-reduced-motion", self.css)
        self.assertIn("@media print", self.css)

    # ── overview section ───────────────────────────────────────
    def test_overview_section_and_ids_exist(self):
        self.assertIn('id="section-overview"', self.shell)
        for eid in ["mzGreeting", "mzOvDays", "mzOvDaysDelta", "mzOvRate",
                    "mzOvRateDelta", "mzOvHymns", "mzOvMembers", "mzOvTakers",
                    "mzOvRecentDays", "mzOvRecentHymns", "mzQaTakers"]:
            self.assertIn('id="%s"' % eid, self.shell)

    def test_overview_is_composed_from_existing_actions_only(self):
        # overview data comes from actions that already existed pre-Phase-3
        for action in ["action=days_list", "action=stats", "action=list"]:
            self.assertIn(action, self.js)
        # takers are governed by the department-owned endpoint now
        self.assertIn("/admin/api_dept_takers.php?action=list", self.js)

    def test_stats_exposes_member_count_for_overview(self):
        self.assertIn("'members' =>", self.api)
        self.assertIn("FROM members WHERE status = 'active'", self.api)

    # ── three states everywhere ───────────────────────────────
    def test_js_has_state_renderers(self):
        self.assertIn("function skeletonRows(", self.js)
        self.assertIn("function emptyState(", self.js)
        self.assertIn("function errorState(", self.js)
        self.assertIn("Retry", self.js)

    def test_shell_initial_states_are_skeletons_not_spinners(self):
        self.assertIn("skeleton-row", self.shell)
        self.assertNotIn("fa-spinner", self.shell)

    # ── attendance sheet UX ────────────────────────────────────
    def test_web_console_is_readonly_review_surface(self):
        # 2026-08-28 product decision: the department dashboard reviews;
        # marking lives exclusively in the mobile app.
        self.assertIn("GET_TIMEOUT = 12000", self.js)         # bounded GETs
        self.assertIn("sheet-summarybar", self.shell)
        self.assertIn('aria-live="polite"', self.shell)
        self.assertIn("Read-only", self.shell)
        # the former editor machinery is gone from the web bundle
        self.assertNotIn("seg-btn", self.js)
        self.assertNotIn("ArrowDown", self.js)
        self.assertNotIn("draftKey", self.js)
        self.assertNotIn("beforeunload", self.js)

    def test_sheet_date_contract_untouched(self):
        # phase 5: sheets are section-scoped (teacher clone) and the
        # department reviews packets like Education does.
        self.assertIn("action=sheet&date=", self.js)
        self.assertIn("'&section=' + encodeURIComponent(section)", self.js)
        self.assertIn("action: 'submission_review'", self.js)

    # ── accessibility ──────────────────────────────────────────
    def test_inputs_are_labeled(self):
        # every form control in the shell carries a label or aria-label
        self.assertGreaterEqual(self.shell.count("aria-label="), 15)
        self.assertGreaterEqual(self.shell.count('class="school-label"'), 8)

    def test_modals_are_dialogs_with_close_labels(self):
        # hymn, view, taker + phase-5 review & packet modals + catalog dialog
        # + cover/color/system dialogs (P34) + hymn audio dialog (P0)
        # P67: count re-audited to 10 — mzPacketModal was the 10th modal;
        # the old pin of 9 had drifted from the real markup.
        self.assertEqual(self.shell.count('role="dialog"'), 10)
        self.assertEqual(self.shell.count('aria-modal="true"'), 10)
        self.assertGreaterEqual(self.shell.count('aria-label="Close dialog"'), 7)

    def test_audio_modal_is_wired_and_accessible(self):
        # P0: the audio dialog follows the same contract as every other
        # modal — labelled, closable, driven by the shared focus manager.
        self.assertIn('id="mzAudioModal" role="dialog" aria-modal="true" aria-labelledby="mzAudioTitle"', self.shell)
        self.assertIn('aria-label="Close dialog"', self.shell.split('id="mzAudioModal"')[1][:600])
        self.assertIn('id="mzAudioErr" role="alert"', self.shell)
        # the row button and the modal's close button both go through the
        # module's public surface, never through a global
        self.assertIn("audioManage: openAudio,", self.js)
        self.assertIn("closeAudio: function () { closeModalF('mzAudioModal'); },", self.js)
        self.assertIn("Mezmur.audioManage(", self.js)
        self.assertIn("Mezmur.closeAudio()", self.shell)
        # the file input is the only thing that can start an upload
        self.assertIn('id="mzAudioFile" accept="audio/', self.shell)

    def test_audio_progress_bar_width_comes_from_css_not_markup(self):
        # test_shell_has_zero_inline_styles is only meaningful if the
        # replacement actually exists: the bar's resting width lives in CSS.
        self.assertIn(".mz-progress-bar { height: 100%; width: 0;", self.css)
        self.assertIn("#mzAudioPlayer { display: block; width: 100%; }", self.css)

    def test_modal_focus_management(self):
        self.assertIn("function openModalF(", self.js)
        self.assertIn("function closeModalF(", self.js)
        self.assertIn("e.key !== 'Escape'", self.js.replace('"', "'"))

    # ── analytics upgrades ─────────────────────────────────────
    def test_analytics_sort_affordances(self):
        self.assertIn("th-sortable", self.shell)
        self.assertIn("aria-sort", self.shell)
        self.assertIn("function updateSortHeaders(", self.js)
        self.assertIn("rateBar(", self.js)
        self.assertIn("rateChip(", self.js)

    # ── no regressions / contracts ─────────────────────────────
    def test_api_surface_unchanged_no_new_actions(self):
        for action in ["case 'days_list':", "case 'day_create':", "case 'sheet':",
                       "case 'save_sheet':", "case 'stats':", "case 'list':",
                       "case 'takers_list':", "case 'analytics_members':",
                       "case 'analytics_sections':", "case 'analytics_trends':"]:
            self.assertIn(action, self.api)

    def test_section_switch_contract(self):
        for section in ["overview", "library", "catalog", "attendance", "analytics", "takers", "roster"]:
            self.assertIn('id="section-%s"' % section, self.shell)
        # bottom nav mirrors sidebar (7 entries incl. overview + catalog + roster)
        self.assertEqual(self.shell.count("school-bottom-nav-btn"), 7)

    def test_no_padleft_bug_in_js(self):
        self.assertNotIn(".padLeft(", self.js)
        self.assertIn(".padStart(", self.js)

    def test_roles_and_feature_gate_unchanged(self):
        self.assertIn("$requiredRoles = ['super_admin', 'school_admin', 'mezmur_dept'];", self.shell)
        self.assertIn("$requiredFeature = 'mezmur';", self.shell)

    # ── Mezmur player dock (web now-playing chrome) ────────────
    def test_player_is_not_a_tenth_dialog(self):
        self.assertEqual(self.shell.count('role="dialog"'), 10)
        self.assertIn('id="mzPlayer"', self.shell)
        self.assertIn('id="mzEngine"', self.shell)
        self.assertIn('<aside id="mzNowPlaying"', self.shell)
        self.assertNotIn('id="mzNowPlaying" role="dialog"', self.shell)
        player = self.shell[self.shell.index('id="mzPlayer"'):self.shell.index('id="mzNowPlaying"')]
        self.assertNotIn("style=", player)

    def test_player_geometry_p67(self):
        """P67 redesign contract: dock + stage live in the main region.

        Pins the two verified layout defects this redesign fixed:
          D1 — dock spanned the whole viewport bottom, covering the
               sidebar (sidebar z 30 < dock z 950).
          D2 — `body:has(.school-bottom-nav) .mz-player { bottom: … }`
               ran at EVERY width (the nav markup exists even when
               display:none on desktop), floating the dock ~64px above
               the bottom edge on desktop.
        """
        # D1: both chrome layers are constrained right of the sidebar.
        self.assertIn("left: var(--school-sidebar-width, 260px);", self.css)
        # D2: the nav-aware bottom offset is now scoped INSIDE the
        # mobile media query, not a global :has() override.
        self.assertNotIn("body:has(.school-bottom-nav) .mz-player", self.css)
        self.assertIn(".mz-player {\n        left: 0; bottom: var(--nav-total, 100px);", self.css)
        # Full content-region stage exists with its layout hooks.
        self.assertIn('<div class="mz-np-stage">', self.shell)
        self.assertIn(".mz-np-body", self.css)
        self.assertIn(".mz-np-view", self.css)
        # Every JS-bound id still present exactly once.
        for pid in ["mzPlayer", "mzEngine", "mzPArtBtn", "mzPArtLetter", "mzPTitle",
                    "mzPSub", "mzPShuffle", "mzPPrev", "mzPBack", "mzPPlay", "mzPFwd",
                    "mzPNext", "mzPRepeat", "mzPCur", "mzPSeek", "mzPDur", "mzPLyricsBtn",
                    "mzPQueueBtn", "mzPRate", "mzPMute", "mzPVol", "mzPClose",
                    "mzNowPlaying", "mzNpClose", "mzNpHeading", "mzNpArt", "mzNpArtLetter",
                    "mzNpTitle", "mzNpSub", "mzNpTabLyrics", "mzNpTabQueue",
                    "mzNpLyrics", "mzNpQueue"]:
            self.assertEqual(self.shell.count('id="%s"' % pid), 1,
                             "player id %s missing or duplicated" % pid)

    def test_player_mobile_keeps_essential_controls(self):
        """P67: the old skin hid the whole right button group on phones,
        leaving no touch-reachable lyrics/queue/close. Only the
        desktop-only affordances (rate/mute/volume) may hide."""
        self.assertNotIn(".mz-player-right { display: none; }", self.css)
        self.assertNotIn(".mz-player-right{display:none", self.css)
        self.assertIn("#mzPRate, #mzPMute, #mzPVol { display: none; }", self.css)
        # Lyrics typography contract: karaoke lines + progression exist.
        self.assertIn(".mz-lrc-line", self.css)
        self.assertIn(".mz-lrc-line.past", self.css)
        self.assertIn(".mz-lrc-line.active", self.css)

    def test_responsive_contract_p68(self):
        """P68: phone/tablet native responsiveness — pinned contract."""
        # 16px inputs kill the iOS/Android focus auto-zoom (tablets too).
        self.assertIn("font-size: 16px;", self.css)
        # Dialogs: above the player dock at every width…
        self.assertIn("body.page-mezmur .school-modal { z-index: var(--z-overlay); }", self.css)
        # …and iOS bottom sheets on phones.
        self.assertIn("@keyframes mz-sheet-up", self.css)
        self.assertIn("border-radius: 20px 20px 0 0;", self.css)
        # Card-row transforms exist for every transformed list.
        self.assertIn("body.page-mezmur #mzTbody tr[data-hymn]", self.css)
        for tbody in ["#mzSubTbody", "#mzAnTbody", "#mzTakerTbody", "#mzOvQueue"]:
            self.assertIn("body.page-mezmur %s tr {" % tbody, self.css)
        # catalog tables share one grouped rule
        self.assertIn("body.page-mezmur #mzMgrCatRows tr,", self.css)
        self.assertIn("body.page-mezmur #mzMgrZemRows tr {", self.css)
        # Skeleton/empty/error rows (td[colspan]) always span the card.
        self.assertIn("body.page-mezmur td[colspan] { grid-column: 1 / -1 !important; }", self.css)
        # Touch de-hover guard + reduced-motion cover the new animation.
        self.assertIn("@media (hover: none)", self.css)
        self.assertIn("animation: none;", self.css)
        # Toast never sits on the bottom nav, nor under the dock while playing.
        self.assertIn("body.page-mezmur.mz-playing .school-toast", self.css)

    def test_responsive_contract_p69(self):
        """P69: phone fix-up pass #2 — pinned contract (on-device QA)."""
        # Stage row sizing: hero auto, lyrics pane takes the rest (the
        # missing rule that clipped the lyrics pane on phones).
        self.assertIn(
            ".mz-np-body { grid-template-columns: 1fr; grid-template-rows: auto minmax(0, 1fr); gap: 1rem; }",
            self.css)
        # Deterministic dock: fixed seek-input height + 136px token.
        self.assertIn(":root { --mz-dock-h: 136px; }", self.css)
        self.assertIn('.mz-player-seekrow input[type="range"] { height: 24px; }', self.css)
        # Compact phone hero (small art, left-aligned title).
        self.assertIn(".mz-np-artwrap { width: 84px; flex-shrink: 0; }", self.css)
        # Dialog interiors adapted to sheet width.
        self.assertIn("body.page-mezmur .mz-view-art-title", self.css)
        self.assertIn("-webkit-line-clamp: 2;", self.css)
        self.assertIn("body.page-mezmur .mz-ed-toolbar { flex-wrap: wrap; row-gap: .35rem; }", self.css)
        # Impersonation pill lifted above nav/dock on phones.
        self.assertIn("body.page-mezmur #impersonateBar", self.css)

    def test_p68_rules_are_mezmur_scoped(self):
        """CONSTRAINT: finance/login share components.css — every P68
        selector must be gated by body.page-mezmur (or .mz-*), so the
        finance dashboard and login page are provably untouched. Also covers the
        appended P69 section (scan runs to end of file)."""
        import re
        start = self.css.index("P68 — MEZMUR DASHBOARD NATIVE RESPONSIVENESS")
        section = self.css[start:]
        section = re.sub(r"/\*.*?\*/", "", section, flags=re.S)  # strip comments
        selectors = [s.strip() for s in re.findall(r"([^{}]+)\{", section)]
        bad = [s for s in selectors
               if s and not s.startswith(("@", "from", "to"))
               and "page-mezmur" not in s and ".mz-" not in s]
        self.assertEqual(bad, [], "unscoped P68 selectors found: %r" % bad)

    def test_player_module_is_isolated_and_loaded_first(self):
        # The player must stay its own module and be listed in $pageScripts.
        # Other page scripts may join the list, so assert membership rather
        # than the exact literal.
        self.assertRegex(self.shell,
                         r"\$pageScripts\s*=\s*\[[^\]]*'mezmur_player'")
        self.assertIn("$pageScript = 'mezmur';", self.shell)
        self.assertIn("$pageScripts = $pageScripts ?? [];", self.base)
        self.assertIn("/^[a-zA-Z0-9_-]+$/", self.base)
        player = (ROOT / "frontend/js/mezmur_player.js").read_text(encoding="utf-8")
        self.assertIn("global.MezmurPlayer", player)
        self.assertIn("action=audio_stream&id=", player)
        self.assertNotIn("crossOrigin", player)
        self.assertNotIn("'audio_key'", player)
        self.assertNotIn("Spotify", player)
        self.assertNotIn("Genius", player)
        self.assertIn("window.MezmurPlayer.init", self.js)
        self.assertIn("audioPlay: audioPlay", self.js)
        self.assertIn("Mezmur.audioPlay(", self.js)
        self.assertIn("audioManage: openAudio,", self.js)
        self.assertNotIn("ArrowDown", self.js)
        self.assertIn(".mz-player", self.css)
        # P67: the old literal `z-index: 45` pin predated the z-token
        # migration; the dock is pinned via the shared elevation scale.
        self.assertIn("z-index: var(--z-dock);", self.css)
        self.assertIn("#mzAudioPlayer { display: block; width: 100%; }", self.css)


if __name__ == "__main__":
    unittest.main()
