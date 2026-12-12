<?php
/**
 * Telegram-style circle avatar — the shared person-list primitive.
 *
 * One function renders the same circle everywhere a person's name is
 * listed: the letter-initial is painted first (instant, never an empty
 * box), the ladder photo copy (@160/320/640/1280) fades in on top.
 *
 *   require is automatic: admin/config.php loads this file for every
 *   admin page. Frontend pages that render people include it explicitly:
 *     require_once __DIR__ . '/../admin/components/tg_avatar.php';
 *
 * SECURITY CONTRACT (pinned by tests/security/test_tg_avatar_shared.py):
 *  - every dynamic value passes through e() → htmlspecialchars(ENT_QUOTES);
 *  - photo src is allowlisted: only root-relative paths, http(s) URLs,
 *    or member_file.php queries — javascript:/data:/vbscript: never
 *    render (a hostile DB value degrades to the letter-initial);
 *  - student photos use the ladder (publicUrlSized/photoSrc family);
 *    guardian photos only ever appear as member_file.php?...&size=N
 *    (signed, authenticated, private — never a public CDN URL);
 *  - the img tag carries alt="", width/height, loading="lazy",
 *    decoding="async" (CLS=0, Telegram-style lazy rows) and an
 *    onerror that retries the stored original once (data-fb) and then
 *    removes itself, so a missing @N copy falls back to the real photo
 *    before the letter-initial shows;
 *  - markup contains no inline event handlers other than that
 *    self-removal, and no unescaped interpolation of $name/$photo.
 */

if (!function_exists('tgAvatarLadderSize')) {
    /** Smallest ladder step that fits a circle of this pixel size. */
    function tgAvatarLadderSize(int $px): int
    {
        if ($px <= 24) {
            return 160;
        }
        if ($px <= 48) {
            return 320;
        }
        if ($px <= 96) {
            return 640;
        }
        return 1280;
    }
}

if (!function_exists('tgAvatarInitial')) {
    /** First letter of the first word — the Telegram fallback glyph. */
    function tgAvatarInitial(string $name): string
    {
        $name = trim($name);
        if ($name === '') {
            return '?';
        }
        $first = preg_split('/\s+/u', $name)[0];
        $letter = function_exists('mb_substr') ? mb_substr($first, 0, 1, 'UTF-8') : substr($first, 0, 1);
        $letter = function_exists('mb_strtoupper') ? mb_strtoupper($letter, 'UTF-8') : strtoupper($letter);
        return $letter !== '' ? $letter : '?';
    }
}

if (!function_exists('tgAvatarSafeSrc')) {
    /**
     * Allowlist a photo URL for an <img src>. Returns '' when the value
     * is not a renderable same-site/https URL — callers then show only
     * the letter-initial. Blocks javascript:, data:, vbscript: and
     * control-character smuggling by construction.
     */
    function tgAvatarSafeSrc(?string $src): string
    {
        $src = trim((string)$src);
        if ($src === '' || strlen($src) > 2048) {
            return '';
        }
        // Reject anything with control characters or quotes first.
        if (preg_match('/[\x00-\x1F\x7F"\'<>]/', $src)) {
            return '';
        }
        if ($src[0] === '/') {
            return $src;            // root-relative (incl. member_file.php?…)
        }
        if (preg_match('#^https?://#i', $src)) {
            return $src;            // absolute http(s) (CDN / SITE_URL)
        }
        return '';                  // everything else (javascript:, data:, …)
    }
}

if (!function_exists('tgAvatarPhotoSrc')) {
    /**
     * Resolve a stored path / photo_url to the ladder URL for this
     * circle size. Guardian photos (member_file.php) get their ladder
     * step via the signed ?size= parameter; student photos map to the
     * public {stem}@{n}.webp sibling. Non-photo values pass through
     * tgAvatarSafeSrc unchanged (already-sized URLs keep working).
     */
    function tgAvatarPhotoSrc(?string $src, int $px): string
    {
        $src = trim((string)$src);
        if ($src === '') {
            return '';
        }
        $size = tgAvatarLadderSize($px);

        // Private guardian/document viewer: append the allowlisted step.
        if (strpos($src, '/member_file.php?') !== false) {
            $safe = tgAvatarSafeSrc($src);
            if ($safe === '') {
                return '';
            }
            return $safe . (strpos($safe, '?') !== false ? '&' : '?') . 'size=' . $size;
        }

        // Stored photo path (DB value) → public ladder URL when R2 is on.
        if (function_exists('MemberPhotoMediaService') || class_exists('App\Services\MemberPhotoMediaService')) {
            $sized = \App\Services\MemberPhotoMediaService::publicUrlSized($src, $size);
            if ($sized !== '') {
                return $sized;
            }
        }

        // photo_url / local-mode path: derive {stem}@{n}.webp in place.
        $queryAt = strpos($src, '?');
        $base = $queryAt === false ? $src : substr($src, 0, $queryAt);
        $query = $queryAt === false ? '' : substr($src, $queryAt);
        $dot = strrpos($base, '.');
        if ($dot !== false && $dot > 0) {
            $ext = strtolower(substr($base, $dot + 1));
            if (in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'gif', 'jfif', 'bmp'], true)) {
                $stem = substr($base, 0, $dot);
                // Already a ladder sibling (…@160.webp) → keep as-is;
                // never produce stem@160@320.webp.
                if (preg_match('/@\d+$/', $stem)) {
                    return tgAvatarSafeSrc($src);
                }
                return tgAvatarSafeSrc($stem . '@' . $size . '.webp' . $query);
            }
        }
        return tgAvatarSafeSrc($src);
    }
}

if (!function_exists('tgAvatarOriginalSrc')) {
    /**
     * The never-a-ladder-step URL behind a photo argument — emitted as
     * the img's data-fb retry so a missing @N.webp copy falls back to
     * the stored original before the letter-initial shows. Returns ''
     * when the value already IS a ladder sibling (the original
     * extension is unrecoverable) or is not a renderable URL.
     */
    function tgAvatarOriginalSrc(?string $photo): string
    {
        $src = trim((string)$photo);
        if ($src === '' || preg_match('/@\d+\.webp$/i', $src)) {
            return '';
        }
        if (strpos($src, '/member_file.php?') !== false) {
            return tgAvatarSafeSrc($src); // no ?size= → the original file
        }
        // Stored path / photo_url → the original public URL.
        return tgAvatarSafeSrc(tgPhotoUrl($src));
    }
}

if (!function_exists('tgPhotoUrl')) {
    /**
     * Stored photo path → renderable URL (R2 CDN when configured, else
     * the local /admin/uploads mirror). Returns '' for empty values —
     * callers show the letter-initial. NEVER used for guardian paths
     * (those stay on member_file.php signed URLs only).
     */
    function tgPhotoUrl(?string $path): string
    {
        $path = trim((string)$path);
        if ($path === '' || strpos($path, 'private://') === 0) {
            return '';
        }
        if (preg_match('#^https?://#i', $path)) {
            return $path;
        }
        if (!class_exists('App\\Services\\MemberPhotoMediaService', false)) {
            $f = __DIR__ . '/../backend/services/MemberPhotoMediaService.php';
            if (is_file($f)) {
                require_once $f;
            }
        }
        if (class_exists('App\\Services\\MemberPhotoMediaService', false)) {
            $r2 = \App\Services\MemberPhotoMediaService::publicUrl($path);
            if ($r2 !== '') {
                return $r2;
            }
        }
        $p = ltrim($path, '/');
        if (strpos($p, 'uploads/') === 0) {
            return '/admin/' . $p;
        }
        return '/' . $p;
    }
}

if (!function_exists('tgAvatarStyles')) {
    /** The one shared stylesheet — emitted at most once per request. */
    function tgAvatarStyles(): string
    {
        static $done = false;
        if ($done) {
            return '';
        }
        $done = true;
        return <<<'CSS'
<style id="tg-avatar-style">.tg-av{position:relative;display:inline-flex;align-items:center;justify-content:center;width:var(--tg-av,40px);height:var(--tg-av,40px);min-width:var(--tg-av,40px);border-radius:50%;overflow:hidden;background:#f3ecec;color:#800000;font-weight:700;line-height:1;vertical-align:middle;flex:0 0 auto;user-select:none;-webkit-user-select:none}
.tg-av-letter{font-size:calc(var(--tg-av,40px)*.42);position:relative;z-index:0}
.tg-av-img{position:absolute;inset:0;width:100%;height:100%;object-fit:cover;z-index:1;background:#f3ecec}
.tg-av-name{display:flex;flex-direction:column;justify-content:center;min-width:0}
.tg-av-name .tg-av-n1{font-weight:600;color:inherit;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.tg-av-name .tg-av-n2{font-size:.72em;opacity:.65;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
</style>
CSS;
    }
}

if (!function_exists('tgAvatarHtml')) {
    /**
     * The shared circle avatar.
     *
     * @param string      $name  Person display name (escaped here)
     * @param string|null $photo photo_url, stored path, or member_file URL
     * @param int         $px    Circle diameter in CSS pixels
     * @param string      $cls   Extra classes for layout (e.g. 'mr-2')
     * @return string Safe HTML: <span class="tg-av">…</span>
     */
    function tgAvatarHtml(string $name, ?string $photo = null, int $px = 40, string $cls = ''): string
    {
        $px = max(16, min(256, $px));
        $initial = tgAvatarInitial($name);
        $src = tgAvatarPhotoSrc($photo, $px);
        $safeCls = trim(preg_replace('/[^a-zA-Z0-9 _-]/', '', $cls));

        $html = tgAvatarStyles();
        $html .= '<span class="tg-av' . ($safeCls !== '' ? ' ' . e($safeCls) : '') . '"'
            . ' style="--tg-av:' . $px . 'px"'
            . ' aria-hidden="true">'
            . '<span class="tg-av-letter">' . e($initial) . '</span>';
        if ($src !== '') {
            $attrs = ' class="tg-av-img" src="' . e($src) . '" alt=""'
                . ' width="' . $px . '" height="' . $px . '"'
                . ' loading="lazy" decoding="async"'
                . ' referrerpolicy="no-referrer"';
            $fb = tgAvatarOriginalSrc($photo);
            if ($fb !== '' && $fb !== $src) {
                // Missing @N copy → retry the stored original once, then
                // fall through to the letter-initial (self-removal).
                $attrs .= ' data-fb="' . e($fb) . '"'
                    . ' onerror="if(!this.dataset.t&&this.dataset.fb){this.dataset.t=1;this.src=this.dataset.fb}else{this.remove()}"';
            } else {
                $attrs .= ' onerror="this.remove()"';
            }
            $html .= '<img' . $attrs . '>';
        }
        $html .= '</span>';
        return $html;
    }
}

if (!function_exists('tgAvatarRow')) {
    /**
     * Telegram-style list row: circle + stacked name/meta.
     *
     * @param string $name  Primary line (the person's name)
     * @param string|null $photo photo for the circle
     * @param string $meta  Secondary line (code, role, status…) — already
     *                      formatted HTML is NOT accepted; it is escaped
     *                      unless $metaIsHtml is true (trusted badges only)
     * @param int    $px    Circle diameter
     * @param bool   $metaIsHtml  caller promises $meta is own escaped HTML
     * @return string Safe HTML fragment
     */
    function tgAvatarRow(string $name, ?string $photo = null, string $meta = '', int $px = 36, bool $metaIsHtml = false, string $cls = ''): string
    {
        $metaHtml = '';
        if ($meta !== '') {
            $metaHtml = '<div class="tg-av-n2">' . ($metaIsHtml ? $meta : e($meta)) . '</div>';
        }
        return '<div class="tg-av-row" style="display:flex;align-items:center;gap:.6rem;min-width:0">'
            . tgAvatarHtml($name, $photo, $px, $cls)
            . '<div class="tg-av-name">'
            . '<div class="tg-av-n1">' . e($name) . '</div>'
            . $metaHtml
            . '</div></div>';
    }
}
