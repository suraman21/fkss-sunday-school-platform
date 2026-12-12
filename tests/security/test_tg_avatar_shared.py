"""
Telegram-style shared avatar system contract.

The platform renders a circular avatar before every listed name via ONE
shared PHP primitive (admin/components/tg_avatar.php, auto-required by
admin/config.php) and ONE shared JS twin (admin/js/tg_avatar.js). This
file pins the security and rendering contract both must keep:

  * letter-initial fallback is always painted under the photo (no empty box)
  * photo src is allowlisted (root-relative / http(s) only; javascript:,
    data:, control characters and quotes never render)
  * ladder sizing: <=24 -> 160, <=48 -> 320, <=96 -> 640, else 1280
    (Telegram a/b/c/d avatar sizes), derived as {stem}@{n}.webp
  * an already-sized ladder sibling (...@160.webp) passes through --
    stem@160@320.webp must never be produced
  * guardian photos stay on member_file.php?...&size=N (signed, authed)
  * names/values are HTML-escaped (ENT_QUOTES) before touching markup
  * the img tag is lazy, dimensioned, referrerpolicy=no-referrer and
    removes itself on error so the letter-initial stays visible
  * pages that list people load the shared JS (degrades to text without)
"""
from __future__ import annotations

import re
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
PHP_HELPER = "admin/components/tg_avatar.php"
JS_HELPER = "admin/js/tg_avatar.js"


def read(rel: str) -> str:
    return (ROOT / rel).read_text(encoding="utf-8")


PHP = read(PHP_HELPER)
JS = read(JS_HELPER)


# --------------------------------------------------------------------- #
# 1. Shared primitives exist and are wired in
# --------------------------------------------------------------------- #
class TestSharedPrimitives:
    def test_php_helper_exists(self):
        assert (ROOT / PHP_HELPER).is_file()

    def test_js_twin_exists(self):
        assert (ROOT / JS_HELPER).is_file()

    def test_php_functions_defined(self):
        for fn in (
            "tgAvatarHtml",
            "tgAvatarRow",
            "tgAvatarSafeSrc",
            "tgAvatarPhotoSrc",
            "tgAvatarLadderSize",
            "tgAvatarInitial",
            "tgAvatarStyles",
            "tgPhotoUrl",
        ):
            assert f"function {fn}(" in PHP, f"missing PHP {fn}"

    def test_js_exports_window_tgavatar(self):
        assert "window.TgAvatar = { html: html, row: row, sized: sized" in JS
        for fn in ("html", "row", "sized", "esc", "initial", "ladderSize"):
            assert re.search(rf"\bfunction {fn}\(", JS), f"missing JS {fn}"

    def test_php_auto_required_by_config(self):
        cfg = read("admin/config.php")
        assert "components/tg_avatar.php" in cfg, (
            "admin/config.php must auto-require the shared avatar helper"
        )

    def test_style_ids_distinct_and_self_injected(self):
        assert 'id="tg-avatar-style"' in PHP
        assert "tg-avatar-js-style" in JS
        assert "document.getElementById(STYLE_ID)" in JS

    def test_php_helper_wrapped_in_function_exists(self):
        # config auto-require + explicit frontend require must be safe.
        for fn in ("tgAvatarHtml", "tgAvatarRow", "tgAvatarSafeSrc", "tgPhotoUrl"):
            assert f"function_exists('{fn}')" in PHP


# --------------------------------------------------------------------- #
# 2. Ladder sizing (Telegram avatar sizes) -- PHP and JS must agree
# --------------------------------------------------------------------- #
class TestLadderSizing:
    def test_php_ladder_steps(self):
        body = PHP.split("function tgAvatarLadderSize", 1)[1]
        body = body.split("function ", 1)[0]
        assert re.search(r"\$px\s*<=\s*24\)\s*\{\s*return 160;", body)
        assert re.search(r"\$px\s*<=\s*48\)\s*\{\s*return 320;", body)
        assert re.search(r"\$px\s*<=\s*96\)\s*\{\s*return 640;", body)
        assert re.search(r"return 1280;", body)

    def test_js_ladder_steps(self):
        body = JS.split("function ladderSize", 1)[1].split("function ", 1)[0]
        assert "if (px <= 24) return 160;" in body
        assert "if (px <= 48) return 320;" in body
        assert "if (px <= 96) return 640;" in body
        assert "return 1280;" in body

    def test_php_derives_webp_sibling(self):
        assert "'@' . $size . '.webp'" in PHP

    def test_js_derives_webp_sibling(self):
        assert "'@' + size + '.webp'" in JS

    def test_php_already_sized_passthrough_guard(self):
        # stem already ending in @<digits> passes through unchanged.
        assert re.search(r"preg_match\('/@\\d\+\$/', \$stem\)", PHP)
        assert "never produce stem@160@320.webp" in PHP

    def test_js_already_sized_passthrough_guard(self):
        assert re.search(r"/@\\d+$/.test", JS) or "/@\\d+$/." in JS
        assert "never produce stem@160@320.webp" in JS


# --------------------------------------------------------------------- #
# 3. Source allowlist -- javascript:/data:/control chars never render
# --------------------------------------------------------------------- #
class TestSourceAllowlist:
    def test_php_rejects_control_chars_and_quotes(self):
        assert re.search(r"\[\\x00-\\x1F\\x7F\"\\'<>]", PHP)

    def test_php_allowlist_root_relative_or_https(self):
        assert "$src[0] === '/'" in PHP
        assert "#^https?://#i" in PHP

    def test_php_length_cap(self):
        assert "strlen($src) > 2048" in PHP

    def test_js_rejects_control_chars_and_quotes(self):
        # control chars 0x00-0x1F, 0x7F plus quote/tag breakers
        assert r'" ><' in JS or re.search(r"\\u0000-\\u001F", JS)
        assert re.search(r"\\u0000-\\u001F\\u007F", JS)

    def test_js_allowlist_root_relative_or_https(self):
        assert "src.charAt(0) === '/'" in JS
        assert r"/^https?:\/\//i" in JS

    def test_js_length_cap(self):
        assert "src.length > 2048" in JS

    def test_no_data_or_javascript_scheme_assignment(self):
        # Neither helper ever *assigns* these schemes to a src attribute.
        for src in (PHP, JS):
            assert not re.search(r"src\s*=\s*['\"]javascript:", src)
            assert not re.search(r"src\s*=\s*['\"]data:", src)


# --------------------------------------------------------------------- #
# 4. Guardian photos stay private; students use the public ladder
# --------------------------------------------------------------------- #
class TestGuardianPrivacy:
    def test_php_member_file_branch_before_public_url(self):
        body = PHP.split("function tgAvatarPhotoSrc", 1)[1]
        body = body.split("function ", 1)[0]
        i_member = body.find("/member_file.php?")
        i_public = body.find("publicUrlSized")
        assert i_member != -1 and i_public != -1
        # The signed viewer branch must be evaluated first: a member_file
        # URL must gain &size=N and never be rewritten to a CDN URL.
        assert i_member < i_public

    def test_php_member_file_appends_size(self):
        branch = PHP.split("'/member_file.php?'", 1)[1].split("function ", 1)[0]
        assert "'size=' . $size" in branch

    def test_js_member_file_appends_size(self):
        branch = JS.split("'/member_file.php?'", 1)[1].split("function ", 1)[0]
        assert "'size=' + size" in branch

    def test_php_uses_public_url_sized_for_students(self):
        assert "MemberPhotoMediaService::publicUrlSized" in PHP

    def test_tgphotourl_never_touches_private_scheme(self):
        assert "private://" in PHP
        fn = PHP.split("function tgPhotoUrl", 1)[1]
        assert "strpos($path, 'private://') === 0" in fn


# --------------------------------------------------------------------- #
# 5. Markup contract -- letter under photo, lazy img, self-removing onerror
# --------------------------------------------------------------------- #
class TestMarkupContract:
    def test_shared_class_names(self):
        for token in ('class="tg-av', "tg-av-letter", "tg-av-img", "--tg-av:"):
            assert token in PHP and token in JS, token

    def test_letter_emitted_before_conditional_img(self):
        # The fallback glyph is painted unconditionally, first; the photo
        # (when any) is layered on top afterwards.
        assert PHP.index("tg-av-letter") < PHP.index("if ($src !== '')")
        assert JS.index("tg-av-letter") < JS.index("if (src)")

    def test_letter_typography(self):
        for src in (PHP, JS):
            assert ".42)" in src, "letter font-size factor"
            assert "#f3ecec" in src  # circle background
            assert "#800000" in src  # letter colour

    def test_img_hygiene(self):
        for src in (PHP, JS):
            assert 'alt=""' in src
            assert 'loading="lazy"' in src
            assert 'decoding="async"' in src
            assert 'referrerpolicy="no-referrer"' in src
            assert 'onerror="this.remove()"' in src
            assert 'aria-hidden="true"' in src

    def test_no_other_inline_handlers_in_helper(self):
        for src in (PHP, JS):
            handlers = re.findall(r"\son(?:click|load|mouseover|focus)=", src)
            assert handlers == [], handlers

    def test_px_clamped(self):
        assert "max(16, min(256, $px))" in PHP
        assert "Math.max(16, Math.min(256," in JS

    def test_missing_ladder_retries_the_original_first(self):
        # A missing @N.webp copy must fall back to the stored original
        # (data-fb) before the letter-initial shows — never a broken icon.
        for src in (PHP, JS):
            assert "data-fb" in src
            assert "this.dataset.fb" in src
            assert "this.dataset.t=1" in src
            # the plain self-removal survives for the no-fallback case
            assert 'onerror="this.remove()"' in src
        assert "function tgAvatarOriginalSrc" in PHP
        assert "function originalSrc" in JS
        # ladder siblings never fabricate an unrecoverable original
        assert r"/@\d+\.webp$/i" in PHP
        assert r"/@\d+\.webp$/i" in JS


# --------------------------------------------------------------------- #
# 6. Escaping -- no raw interpolation of name/photo into markup
# --------------------------------------------------------------------- #
class TestEscaping:
    def test_php_escapes_all_dynamic_values(self):
        assert "e($initial)" in PHP
        assert "e($src)" in PHP
        row = PHP.split("function tgAvatarRow", 1)[1]
        assert "e($name)" in row

    def test_php_has_no_raw_name_interpolation(self):
        # The helper must never echo a bare $name/$photo into markup.
        assert "<?= $name" not in PHP
        assert "' . $name . '" not in PHP
        assert "' . $photo . '" not in PHP

    def test_js_escapes_all_dynamic_values(self):
        assert "esc(initial(name))" in JS
        assert "esc(src)" in JS
        row = JS.split("function row(", 1)[1]
        assert "esc(name)" in row

    def test_js_escaper_covers_quotes(self):
        for ch in ("&amp;", "&lt;", "&gt;", "&quot;", "&#39;"):
            assert ch in JS

    def test_php_e_uses_ent_quotes(self):
        cfg = read("config.php")
        esc_fn = cfg.split("function e(", 1)[1].split("\nfunction ", 1)[0]
        assert "ENT_QUOTES" in esc_fn


# --------------------------------------------------------------------- #
# 7. Script-tag coverage -- every surface that lists names loads the twin
# --------------------------------------------------------------------- #
class TestScriptTagCoverage:
    PAGES = [
        "admin/dashboards/hr-dept.php",
        "admin/dashboards/info-dept.php",
        "admin/dashboards/school_admin.php",
        "admin/dashboards/attendance_taker.php",
        "admin/dashboards/edu_dept.php",
        "admin/dashboards/teacher.php",
        "admin/dashboards/finance_department.php",
        "admin/dashboards/groups.php",
        "admin/attendance_monthly.php",
        "admin/attendance_warnings.php",
        "admin/groups.php",
        "admin/lesson_attendance.php",
        "admin/photo_review.php",
        "admin/reports.php",
        "frontend/layouts/base.php",
        "admin/components/notification_center.php",
    ]

    def test_pages_load_shared_js(self):
        missing = [
            p
            for p in self.PAGES
            if "tg_avatar.js" not in (ROOT / p).read_text(encoding="utf-8")
        ]
        assert missing == [], f"pages missing tg_avatar.js: {missing}"

    def test_every_php_page_with_inline_tgavatar_loads_js(self):
        # Pages that emit TgAvatar.html(...) from inline <script> blocks
        # must load the twin.
        offenders = []
        for path in sorted(ROOT.rglob("*.php")):
            if ".git" in path.parts:
                continue
            text = path.read_text(encoding="utf-8", errors="ignore")
            if "TgAvatar.html(" not in text:
                continue
            if "tg_avatar.js" in text:
                continue
            # Server-side tgAvatarHtml() needs no JS twin.
            offenders.append(str(path.relative_to(ROOT)))
        assert offenders == [], f"inline TgAvatar without script tag: {offenders}"


# --------------------------------------------------------------------- #
# 8. JS call sites are guarded (degrade to text-only) and regression-free
# --------------------------------------------------------------------- #
class TestJsCallSites:
    def test_every_user_guards_window_tgavatar(self):
        offenders = []
        for path in sorted(ROOT.rglob("*.js")):
            if any(
                part in (".git", "node_modules", "build", "dist", "coverage")
                for part in path.parts
            ):
                continue
            text = path.read_text(encoding="utf-8", errors="ignore")
            if "TgAvatar.html(" not in text and "TgAvatar.row(" not in text:
                continue
            if path.name == "tg_avatar.js":
                continue
            if "window.TgAvatar" not in text:
                offenders.append(str(path.relative_to(ROOT)))
        assert offenders == [], f"unguarded TgAvatar usage: {offenders}"

    def test_never_false_regression(self):
        # Historical typo guard: must never reappear as `!== -false`.
        assert "!== -false" not in JS

    def test_js_helper_parses(self):
        # Cheap structural sanity: balanced braces in the IIFE.
        assert JS.count("{") == JS.count("}")
        assert JS.count("(") == JS.count(")")

    def test_frontend_explicit_require_when_used(self):
        # Pages outside admin/ that call the PHP helper must require it.
        for path in sorted((ROOT / "frontend").rglob("*.php")):
            text = path.read_text(encoding="utf-8", errors="ignore")
            if "tgAvatarHtml(" in text:
                assert "tg_avatar.php" in text, str(path.relative_to(ROOT))
