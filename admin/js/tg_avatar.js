/*
 * Telegram-style circle avatar — JS twin of admin/components/tg_avatar.php
 * for lists rendered in the browser. Same security contract:
 *   - every dynamic value is HTML-escaped before it touches innerHTML;
 *   - photo src is allowlisted (root-relative or http(s) only —
 *     javascript:/data: never render);
 *   - ladder derivation mirrors the server (stem@{160|320|640|1280}.webp);
 *   - the letter-initial sits under the photo, img removes itself on
 *     error → a name is NEVER shown next to an empty box.
 * Pinned by tests/security/test_tg_avatar_shared.py.
 */
(function () {
    'use strict';

    var STYLE_ID = 'tg-avatar-js-style';
    var EXTS = { jpg: 1, jpeg: 1, png: 1, webp: 1, gif: 1, jfif: 1, bmp: 1 };

    function esc(value) {
        return String(value == null ? '' : value).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }

    function ensureStyle() {
        if (document.getElementById(STYLE_ID)) return;
        var style = document.createElement('style');
        style.id = STYLE_ID;
        style.textContent =
            '.tg-av{position:relative;display:inline-flex;align-items:center;justify-content:center;' +
            'width:var(--tg-av,40px);height:var(--tg-av,40px);min-width:var(--tg-av,40px);border-radius:50%;' +
            'overflow:hidden;background:#f3ecec;color:#800000;font-weight:700;line-height:1;vertical-align:middle;' +
            'flex:0 0 auto;user-select:none;-webkit-user-select:none}' +
            '.tg-av-letter{font-size:calc(var(--tg-av,40px)*.42);position:relative;z-index:0}' +
            '.tg-av-img{position:absolute;inset:0;width:100%;height:100%;object-fit:cover;z-index:1;background:#f3ecec}' +
            '.tg-av-name{display:flex;flex-direction:column;justify-content:center;min-width:0}' +
            '.tg-av-name .tg-av-n1{font-weight:600;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}' +
            '.tg-av-name .tg-av-n2{font-size:.72em;opacity:.65;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}';
        (document.head || document.documentElement).appendChild(style);
    }

    function ladderSize(px) {
        px = Number(px) || 40;
        if (px <= 24) return 160;
        if (px <= 48) return 320;
        if (px <= 96) return 640;
        return 1280;
    }

    function initial(name) {
        var words = String(name == null ? '' : name).trim().split(/\s+/);
        var first = words[0] || '?';
        return first.charAt(0).toUpperCase() || '?';
    }

    /** Allowlist: root-relative or http(s). Everything else → ''. */
    function safeSrc(src) {
        src = String(src == null ? '' : src).trim();
        if (!src || src.length > 2048) return '';
        if (/[\u0000-\u001F\u007F"'><]/.test(src)) return '';
        if (src.charAt(0) === '/') return src;
        if (/^https?:\/\//i.test(src)) return src;
        return '';
    }

    /** Derive the ladder URL (mirror of PhotoUrls.sized / tgAvatarPhotoSrc). */
    function sized(src, px) {
        src = String(src == null ? '' : src).trim();
        if (!src) return '';
        var size = ladderSize(px);
        if (src.indexOf('/member_file.php?') !== -1) {
            var safe = safeSrc(src);
            if (!safe) return '';
            return safe + (safe.indexOf('?') !== -1 ? '&' : '?') + 'size=' + size;
        }
        var q = src.indexOf('?');
        var base = q === -1 ? src : src.substring(0, q);
        var query = q === -1 ? '' : src.substring(q);
        var dot = base.lastIndexOf('.');
        if (dot > 0) {
            var ext = base.substring(dot + 1).toLowerCase();
            if (EXTS[ext]) {
                var stem = base.substring(0, dot);
                // Already a ladder sibling (…@160.webp) → keep as-is;
                // never produce stem@160@320.webp.
                if (/@\d+$/.test(stem)) return safeSrc(src);
                return safeSrc(stem + '@' + size + '.webp' + query);
            }
        }
        return safeSrc(src);
    }

    /**
     * Original (never a ladder step) for the data-fb retry — mirrors
     * tgAvatarOriginalSrc. Returns '' for empty values and for inputs
     * that already ARE ladder siblings (extension unrecoverable).
     */
    function originalSrc(photo) {
        photo = String(photo == null ? '' : photo).trim();
        if (!photo || /@\d+\.webp$/i.test(photo)) return '';
        var safe = safeSrc(photo);
        if (safe) return safe;
        // Bare stored path (uploads/…) → the local mirror, like tgPhotoUrl.
        var p = photo.replace(/^\/+/, '');
        if (p.indexOf('uploads/') === 0) return safeSrc('/admin/' + p);
        return '';
    }

    /**
     * Returns the circle markup for one person.
     * @param {string} name      display name (escaped internally)
     * @param {string} [photo]   photo_url / member_file URL (optional)
     * @param {number} [px]      diameter in CSS pixels (default 40)
     * @param {string} [cls]     extra classes (layout only, sanitized)
     */
    function html(name, photo, px, cls) {
        ensureStyle();
        px = Math.max(16, Math.min(256, Number(px) || 40));
        var safeCls = String(cls == null ? '' : cls).replace(/[^a-zA-Z0-9 _-]/g, '');
        var src = sized(photo, px);
        var out = '<span class="tg-av' + (safeCls ? ' ' + esc(safeCls) : '') + '"' +
            ' style="--tg-av:' + px + 'px" aria-hidden="true">' +
            '<span class="tg-av-letter">' + esc(initial(name)) + '</span>';
        if (src) {
            var attrs = ' class="tg-av-img" src="' + esc(src) + '" alt=""' +
                ' width="' + px + '" height="' + px + '"' +
                ' loading="lazy" decoding="async" referrerpolicy="no-referrer"';
            var fb = originalSrc(photo);
            if (fb && fb !== src) {
                // Missing @N copy → retry the stored original once, then
                // fall through to the letter-initial (self-removal).
                attrs += ' data-fb="' + esc(fb) + '"' +
                    ' onerror="if(!this.dataset.t&&this.dataset.fb){this.dataset.t=1;this.src=this.dataset.fb}else{this.remove()}"';
            } else {
                attrs += ' onerror="this.remove()"';
            }
            out += '<img' + attrs + '>';
        }
        return out + '</span>';
    }

    /** Circle + stacked name/meta row (the Telegram list row). */
    function row(name, photo, meta, px, cls) {
        var metaHtml = meta ? '<div class="tg-av-n2">' + esc(meta) + '</div>' : '';
        return '<div class="tg-av-row" style="display:flex;align-items:center;gap:.6rem;min-width:0">' +
            html(name, photo, px || 36, cls) +
            '<div class="tg-av-name"><div class="tg-av-n1">' + esc(name) + '</div>' + metaHtml + '</div></div>';
    }

    window.TgAvatar = { html: html, row: row, sized: sized, esc: esc, initial: initial, ladderSize: ladderSize };
})();
