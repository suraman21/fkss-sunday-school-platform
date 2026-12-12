/**
 * ════════════════════════════════════════════════════════════
 * Section Roster — the ONE roster UI, mounted by any dashboard
 * ════════════════════════════════════════════════════════════
 * The Mezmur, HR and Information dashboards all manage members by
 * section. The sections are the Sunday school's GLOBAL age buckets
 * (ህጻናት / ማዕከላዊያን / ወጣቶች), so all three dashboards work on the SAME
 * rows through the SAME endpoint. Move a member in Mezmur and HR
 * sees it on the next load, because there is only one roster.
 *
 * Usage — one call, no markup and no CSS dependency:
 *
 *     FKSSSectionRoster.mount({ host: '#section-sections', dept: 'hr' });
 *
 * Every element and class is namespaced `fkss-`, and the component
 * injects its own stylesheet on first mount. This matters: the HR
 * and Information dashboards are Tailwind pages that do NOT load
 * themes/components.css, so depending on the shared `school-*` /
 * `mz-*` classes would render this broken in two of the three
 * departments. Self-contained means it looks identical everywhere.
 *
 * Behaviour, identical to the roster it was lifted out of:
 *   • per-page [50|100|200], remembered per department
 *   • "Load more" APPENDS; Prev / page numbers / per-page REPLACE
 *   • "Select all in this section" fetches real ids across ALL pages
 *   • search is debounced and uses the shared ranked engine only
 *   • a section move never rewrites the member code or the QR
 */
(function (window, document) {
    'use strict';

    var SIZES = [50, 100, 200];
    var DEFAULT_PP = 50;
    var SEARCH_DEBOUNCE = 260;
    var UNASSIGNED = '\u2014';       // the wire sentinel for "no section"
    var PERM = '\u2014';

    // ── tiny helpers ─────────────────────────────────────────────

    function esc(s) {
        return String(s == null ? '' : s)
            .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
    }

    function perPageKey(opts) {
        return opts.storageKey || ('fkss_pp_' + opts.dept + '_roster');
    }

    function readPerPage(opts) {
        try {
            var v = parseInt(window.localStorage.getItem(perPageKey(opts)), 10);
            return SIZES.indexOf(v) >= 0 ? v : (opts.defaultPerPage || DEFAULT_PP);
        } catch (e) {
            return opts.defaultPerPage || DEFAULT_PP;
        }
    }

    function writePerPage(opts, v) {
        try { window.localStorage.setItem(perPageKey(opts), String(v)); } catch (e) { /* private mode */ }
    }

    // ── stylesheet (injected once) ───────────────────────────────

    var STYLE_ID = 'fkssRosterCss';
    var CSS = ''
        + '.fkss-roster{--fr-fg:#1e293b;--fr-dim:#64748b;--fr-line:#e2e8f0;--fr-accent:#600000;'
        +   '--fr-sel:rgba(96,0,0,.09);--fr-hover:#f8fafc;font-size:.9rem;color:var(--fr-fg)}'
        + '.fkss-roster *{box-sizing:border-box}'
        + '.fkss-head{display:flex;align-items:center;justify-content:space-between;gap:.6rem;'
        +   'flex-wrap:wrap;margin:0 0 .85rem}'
        + '.fkss-title{font-size:1.05rem;font-weight:700;margin:0}'
        + '.fkss-headact{display:flex;gap:.4rem;flex-wrap:wrap}'
        + '.fkss-btn{display:inline-flex;align-items:center;gap:.35rem;padding:.4rem .7rem;'
        +   'border:1px solid var(--fr-line);border-radius:8px;background:#fff;color:var(--fr-fg);'
        +   'font:inherit;font-size:.82rem;cursor:pointer;line-height:1.2}'
        + '.fkss-btn:hover{background:var(--fr-hover)}'
        + '.fkss-btn:disabled{opacity:.5;cursor:not-allowed}'
        + '.fkss-btn-primary{background:var(--fr-accent);border-color:var(--fr-accent);color:#fff}'
        + '.fkss-btn-primary:hover{background:#7a0000}'
        + '.fkss-btn-sm{padding:.3rem .55rem;font-size:.78rem}'
        + '.fkss-board{display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));'
        +   'gap:.6rem;margin:0 0 1rem}'
        + '.fkss-lane{position:relative;display:flex;flex-direction:column;gap:.15rem;'
        +   'padding:.7rem .85rem .85rem;border:1px solid var(--fr-line);border-radius:12px;'
        +   'background:#fff;text-align:left;cursor:pointer;overflow:hidden;font:inherit;color:inherit;'
        +   'transition:border-color .15s,box-shadow .15s,transform .15s}'
        + '.fkss-lane:hover{transform:translateY(-1px);box-shadow:0 4px 14px rgba(15,23,42,.1)}'
        + '.fkss-lane:focus-visible{outline:2px solid var(--fr-accent);outline-offset:2px}'
        + '.fkss-lane.is-active{border-color:var(--fr-accent);box-shadow:inset 0 0 0 1px var(--fr-accent)}'
        + '.fkss-lane.is-unassigned{border-style:dashed}'
        + '.fkss-lane-name{font-weight:700;font-size:.95rem;line-height:1.25}'
        + '.fkss-lane-meta{font-size:.72rem;color:var(--fr-dim);min-height:1em}'
        + '.fkss-lane-count{font-size:1.35rem;font-weight:800;line-height:1.1;margin-top:.1rem}'
        + '.fkss-lane-bar{position:absolute;left:0;bottom:0;height:3px;background:var(--fr-accent);'
        +   'opacity:.55;border-radius:0 3px 3px 0;transition:width .3s}'
        + '.fkss-card{border:1px solid var(--fr-line);border-radius:12px;background:#fff;overflow:hidden}'
        + '.fkss-toolbar{display:flex;align-items:center;gap:.6rem;flex-wrap:wrap;'
        +   'padding:.75rem .9rem;border-bottom:1px solid var(--fr-line)}'
        + '.fkss-search{position:relative;flex:1 1 260px;display:flex;align-items:center}'
        + '.fkss-search i{position:absolute;left:.6rem;color:var(--fr-dim);font-size:.85rem}'
        + '.fkss-search input{width:100%;padding:.45rem .6rem .45rem 1.9rem;border:1px solid var(--fr-line);'
        +   'border-radius:8px;font:inherit;font-size:.85rem;background:#fff;color:inherit}'
        + '.fkss-search input:focus{outline:2px solid rgba(96,0,0,.25);outline-offset:1px}'
        + '.fkss-clear{position:absolute;right:.35rem;background:none;border:0;cursor:pointer;'
        +   'color:var(--fr-dim);padding:.2rem;font-size:.9rem;display:none}'
        + '.fkss-check{display:inline-flex;align-items:center;gap:.35rem;font-size:.78rem;'
        +   'color:var(--fr-dim);cursor:pointer;white-space:nowrap}'
        + '.fkss-pp{padding:.35rem .5rem;border:1px solid var(--fr-line);border-radius:8px;'
        +   'font:inherit;font-size:.78rem;background:#fff;color:inherit}'
        + '.fkss-bar{display:flex;align-items:center;justify-content:space-between;gap:.6rem;'
        +   'flex-wrap:wrap;padding:.6rem .9rem;background:#fffbeb;border-bottom:1px solid #fde68a;'
        +   'font-size:.82rem}'
        + '.fkss-bar[hidden]{display:none}'
        + '.fkss-bar-actions{display:flex;align-items:center;gap:.4rem;flex-wrap:wrap}'
        + '.fkss-bar-actions select{min-width:150px;padding:.35rem .5rem;border:1px solid var(--fr-line);'
        +   'border-radius:8px;font:inherit;font-size:.82rem;background:#fff;color:inherit}'
        + '.fkss-list{max-height:62vh;overflow-y:auto}'
        + '.fkss-table{width:100%;border-collapse:collapse}'
        + '.fkss-table th{position:sticky;top:0;background:#f8fafc;text-align:left;font-size:.72rem;'
        +   'text-transform:uppercase;letter-spacing:.04em;color:var(--fr-dim);padding:.5rem .75rem;'
        +   'border-bottom:1px solid var(--fr-line);z-index:1}'
        + '.fkss-table td{padding:.55rem .75rem;border-bottom:1px solid #f1f5f9;vertical-align:middle}'
        + '.fkss-table tbody tr{cursor:pointer}'
        + '.fkss-table tbody tr:hover{background:var(--fr-hover)}'
        + '.fkss-table tbody tr.is-selected{background:var(--fr-sel)}'
        + '.fkss-cb{width:34px}'
        + '.fkss-sub{font-size:.74rem;color:var(--fr-dim)}'
        + '.fkss-link{background:none;border:0;padding:0;margin-left:.35rem;font:inherit;'
        +   'font-size:.72rem;color:var(--fr-accent);text-decoration:underline;cursor:pointer}'
        + '.fkss-un{color:var(--fr-dim);font-style:italic}'
        + '.fkss-phone{font-size:.8rem;white-space:nowrap}'
        + '.fkss-empty{display:flex;flex-direction:column;align-items:center;gap:.5rem;'
        +   'padding:2.5rem 1rem;color:var(--fr-dim);font-size:.85rem;text-align:center}'
        + '.fkss-empty i{font-size:1.6rem;opacity:.5}'
        + '.fkss-pager{display:flex;align-items:center;justify-content:space-between;gap:.6rem;'
        +   'flex-wrap:wrap;padding:.6rem .9rem;border-top:1px solid var(--fr-line)}'
        + '.fkss-pager-info{font-size:.78rem;color:var(--fr-dim)}'
        + '.fkss-pager-btns{display:flex;align-items:center;gap:.35rem;flex-wrap:wrap}'
        + '.fkss-more{border-color:var(--fr-accent);color:var(--fr-accent);font-weight:600}'
        + '.fkss-done{color:#059669;font-weight:600;font-size:.78rem}'
        + '.fkss-pos{font-size:.78rem;color:var(--fr-dim);white-space:nowrap}'
        + '.fkss-rspp{display:inline-flex;align-items:center;gap:.3rem;font-size:.78rem;'
        +   'color:var(--fr-dim);white-space:nowrap}'
        + '.fkss-modal{position:fixed;inset:0;background:rgba(15,23,42,.55);z-index:9999;'
        +   'display:flex;align-items:center;justify-content:center;padding:1rem}'
        + '.fkss-modal-box{background:#fff;border-radius:14px;max-width:520px;width:100%;'
        +   'max-height:80vh;display:flex;flex-direction:column;overflow:hidden}'
        + '.fkss-modal-head{display:flex;align-items:center;justify-content:space-between;'
        +   'padding:.8rem 1rem;border-bottom:1px solid var(--fr-line)}'
        + '.fkss-modal-head h3{margin:0;font-size:1rem;font-weight:700}'
        + '.fkss-modal-x{background:none;border:0;font-size:1.5rem;line-height:1;cursor:pointer;'
        +   'color:var(--fr-dim);padding:0 .2rem}'
        + '.fkss-modal-body{padding:.85rem 1rem;overflow-y:auto}'
        + '.fkss-hist{list-style:none;margin:0;padding:0;font-size:.84rem}'
        + '.fkss-hist li{padding:.45rem .1rem;border-bottom:1px solid #f1f5f9}'
        + '.fkss-hist li:last-child{border-bottom:0}'
        + '.fkss-dim{color:var(--fr-dim);font-size:.78rem}'
        + '@media(max-width:720px){'
        +   '.fkss-board{grid-template-columns:repeat(2,1fr);gap:.45rem}'
        +   '.fkss-lane{padding:.55rem .6rem .7rem}'
        +   '.fkss-lane-name{font-size:.82rem}.fkss-lane-count{font-size:1.1rem}'
        +   '.fkss-toolbar{padding:.6rem .65rem}'
        +   '.fkss-phone,.fkss-table th:nth-child(4){display:none}'
        +   '.fkss-list{max-height:none}'
        +   '.fkss-bar{position:sticky;bottom:0;z-index:5}'
        +   '.fkss-bar-actions{width:100%}'
        +   '.fkss-bar-actions select{flex:1 1 100%}'
        +   '.fkss-bar-actions .fkss-btn{flex:1 1 auto;justify-content:center}'
        + '}';

    function injectCss() {
        if (document.getElementById(STYLE_ID)) return;
        var st = document.createElement('style');
        st.id = STYLE_ID;
        st.textContent = CSS;
        document.head.appendChild(st);
    }

    // ── component ────────────────────────────────────────────────

    function Roster(opts) {
        this.opts = opts || {};
        this.dept = this.opts.dept || 'mezmur';
        this.host = typeof this.opts.host === 'string'
            ? document.querySelector(this.opts.host)
            : this.opts.host;
        this.uid = 'fkssR' + this.dept;

        this.state = {
            section: '',
            q: '',
            page: 1,
            perPage: readPerPage(this.opts),
            total: 0,
            pages: 1,
            items: [],
            sel: {},
            allInSection: false,
            busy: false,
            mayMove: false,
            summary: null,
            loaded: false,
            timer: null
        };
        this.el = {};
        if (this.host) {
            injectCss();
            this.render();
        }
    }

    // ── transport ────────────────────────────────────────────────
    // Plain fetch, same-origin, exactly like admin/js/paginated-list.js.
    //
    // The component must NOT depend on window.api: that lives only in
    // frontend/js/core.js, which the HR and Information dashboards never
    // load (they are standalone Tailwind pages). Calling window.api there
    // threw a TypeError synchronously — before any promise existed — so
    // the roster silently rendered an empty board and an empty list with
    // no error anywhere. Self-contained transport removes that whole
    // class of failure, and matches what every other shared admin script
    // on these pages already does.

    var API_URL = 'api_section_roster.php';

    function request(method, query, body) {
        var url = API_URL + (query ? '?' + query : '');
        var opts = {
            method: method,
            credentials: 'same-origin',
            headers: { 'Accept': 'application/json' }
        };
        if (method === 'POST') {
            opts.headers['Content-Type'] = 'application/x-www-form-urlencoded;charset=UTF-8';
            opts.body = body;
        }
        return fetch(url, opts).then(function (response) {
            return response.text().then(function (raw) {
                var data;
                try {
                    data = JSON.parse(raw);
                } catch (parseErr) {
                    // Never let a non-JSON body (an HTML error page, a
                    // redirect to login) look like an empty roster.
                    throw new Error('Server returned an invalid response (HTTP '
                        + response.status + ').');
                }
                return data;
            });
        });
    }

    /** GET helper — kept as url(query) so call sites read the same. */
    Roster.prototype.url = function (q) {
        return request('GET', q);
    };

    /**
     * POST helper. The CSRF token is required by the endpoint
     * (requireCsrfForPost) and these dashboards expose it as the
     * global CSRF_TOKEN / the meta tag, not via core.js.
     */
    Roster.prototype.post = function (p) {
        p.dept = this.dept;
        var token = csrfToken();
        if (token) p.csrf_token = token;
        var pairs = [];
        Object.keys(p).forEach(function (k) {
            var v = p[k];
            if (v === undefined || v === null) return;
            pairs.push(encodeURIComponent(k) + '=' + encodeURIComponent(String(v)));
        });
        return request('POST', '', pairs.join('&'));
    };

    function csrfToken() {
        if (typeof window.CSRF_TOKEN === 'string' && window.CSRF_TOKEN) {
            return window.CSRF_TOKEN;
        }
        var meta = document.querySelector('meta[name="csrf-token"]');
        return meta ? (meta.getAttribute('content') || '') : '';
    }

    // ── scaffolding ──────────────────────────────────────────────

    Roster.prototype.render = function () {
        var id = this.uid;
        this.host.classList.add('fkss-roster');
        this.host.innerHTML =
            '<div class="fkss-head">'
          +   '<h3 class="fkss-title">Sections</h3>'
          +   '<div class="fkss-headact">'
          +     '<button type="button" class="fkss-btn" data-r="refresh">'
          +       '<i class="fa-solid fa-sync"></i> Refresh</button>'
          +     '<button type="button" class="fkss-btn" data-r="history" title="Recent section moves">'
          +       '<i class="fa-solid fa-clock-rotate-left"></i> History</button>'
          +   '</div>'
          + '</div>'
          + '<div id="' + id + 'Board" class="fkss-board" role="group" aria-label="Sections"></div>'
          + '<div class="fkss-card">'
          +   '<div class="fkss-toolbar">'
          +     '<div class="fkss-search">'
          +       '<i class="fa-solid fa-magnifying-glass"></i>'
          +       '<input id="' + id + 'Q" type="search" autocomplete="off"'
          +         ' placeholder="Search name, father\u2019s name or member code\u2026"'
          +         ' aria-label="Search members">'
          +       '<button type="button" class="fkss-clear" id="' + id + 'Clear"'
          +         ' aria-label="Clear search"><i class="fa-solid fa-xmark"></i></button>'
          +     '</div>'
          +     '<label class="fkss-check" title="Select every row on this page">'
          +       '<input type="checkbox" id="' + id + 'All">'
          +       '<span>This page (<b id="' + id + 'Count">0</b>)</span>'
          +     '</label>'
          +     '<button type="button" class="fkss-btn fkss-btn-sm" id="' + id + 'SelectAll" hidden>'
          +       'Select all in this section</button>'
          +     '<select id="' + id + 'PerPage" class="fkss-pp" aria-label="Rows per page">'
          +       SIZES.map(function (n) { return '<option value="' + n + '">' + n + ' / page</option>'; }).join('')
          +     '</select>'
          +   '</div>'
          +   '<div id="' + id + 'Bar" class="fkss-bar" hidden>'
          +     '<div><b id="' + id + 'SelCount">0</b> selected</div>'
          +     '<div class="fkss-bar-actions">'
          +       '<label class="fkss-dim" for="' + id + 'Target">Move to</label>'
          +       '<select id="' + id + 'Target" aria-label="Move to section"></select>'
          +       '<button class="fkss-btn fkss-btn-primary" type="button" data-r="move">'
          +         '<i class="fa-solid fa-arrow-right-arrow-left"></i> Move</button>'
          +       '<button class="fkss-btn" type="button" data-r="unassign"'
          +         ' title="Remove these members from their section \u2014 they appear under Unassigned">'
          +         '<i class="fa-solid fa-user-slash"></i> Unassign</button>'
          +       '<button class="fkss-btn" type="button" data-r="clearsel">'
          +         '<i class="fa-solid fa-xmark"></i> Clear</button>'
          +     '</div>'
          +   '</div>'
          +   '<div id="' + id + 'List" class="fkss-list" aria-live="polite"></div>'
          +   '<div id="' + id + 'Pager" class="fkss-pager"></div>'
          + '</div>';

        var g = function (s) { return document.getElementById(id + s); };
        this.el.board    = g('Board');
        this.el.q        = g('Q');
        this.el.clear    = g('Clear');
        this.el.all      = g('All');
        this.el.count    = g('Count');
        this.el.selAll   = g('SelectAll');
        this.el.pp       = g('PerPage');
        this.el.bar      = g('Bar');
        this.el.selCount = g('SelCount');
        this.el.target   = g('Target');
        this.el.list     = g('List');
        this.el.pager    = g('Pager');

        this.bind();
        this.loadSummary();
    };

    Roster.prototype.bind = function () {
        var self = this;
        this.host.querySelectorAll('[data-r]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                var w = btn.getAttribute('data-r');
                if (w === 'refresh')  self.refresh();
                if (w === 'history')  self.showHistory();
                if (w === 'move')     self.move();
                if (w === 'unassign') self.unassign();
                if (w === 'clearsel') self.clearSelection();
            });
        });
        if (this.el.q)       this.el.q.addEventListener('input', function () { self.onSearchInput(); });
        if (this.el.clear)   this.el.clear.addEventListener('click', function () { self.clearSearch(); });
        if (this.el.all)     this.el.all.addEventListener('change', function () { self.toggleAll(this.checked); });
        if (this.el.selAll)  this.el.selAll.addEventListener('click', function () { self.selectAllInSection(); });
        if (this.el.pp)      this.el.pp.addEventListener('change', function () { self.setPerPage(this.value); });
    };

    // ── reads ────────────────────────────────────────────────────

    Roster.prototype.loadSummary = function () {
        var self = this;
        return this.url('action=section_summary&dept=' + encodeURIComponent(this.dept))
            .then(function (d) {
                if (d && d.status === 'success') {
                    self.state.summary = d;
                    if (typeof d.may_move === 'boolean') self.state.mayMove = d.may_move;
                    self.renderBoard(d);
                }
            })
            .catch(function (e) {
                // The board used to swallow this. When the request layer
                // itself was broken, that produced a completely blank
                // panel with no error anywhere — a stuck UI reported as
                // nothing at all. Say so instead.
                if (self.el.board) {
                    self.el.board.innerHTML = '<div class="fkss-empty">'
                        + esc((e && e.message) || 'Could not load section counts.')
                        + '</div>';
                }
            });
    };

    Roster.prototype.renderBoard = function (d) {
        if (!this.el.board) return;
        var self = this;
        var total = Number(d.total || 0);
        this.el.board.innerHTML = (d.items || []).map(function (s) {
            var isUn = String(s.section) === UNASSIGNED || s.section === '';
            var active = isUn ? self.isUnassigned(self.state.section)
                              : (s.section === self.state.section);
            var pct = total > 0 ? Math.round((Number(s.members || 0) / total) * 100) : 0;
            var meta = isUn ? '' : (s.ages && s.letter ? s.ages + ' \u00b7 ' + s.letter
                                  : (s.ages || s.letter || ''));
            return '<button type="button" class="fkss-lane' + (active ? ' is-active' : '')
                + (isUn ? ' is-unassigned' : '') + '" data-sec="' + esc(s.section) + '">'
                + '<span class="fkss-lane-name">' + esc(isUn ? 'Unassigned' : s.section) + '</span>'
                + '<span class="fkss-lane-meta">' + esc(meta) + '</span>'
                + '<span class="fkss-lane-count">' + Number(s.members || 0) + '</span>'
                + '<span class="fkss-lane-bar" style="width:' + pct + '%"></span>'
                + '</button>';
        }).join('');
        this.el.board.querySelectorAll('[data-sec]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                self.pickSection(btn.getAttribute('data-sec'));
            });
        });
        this.fillTargets(d);
    };

    Roster.prototype.isUnassigned = function (sec) { return sec === '' || sec === UNASSIGNED; };

    Roster.prototype.fillTargets = function (d) {
        if (!this.el.target) return;
        var self = this;
        var canon = (d.items || []).filter(function (s) { return s.canonical; });
        this.el.target.innerHTML = canon.map(function (s) {
            return '<option value="' + esc(s.section) + '">' + esc(s.section) + '</option>';
        }).join('');
        // Default to something the selection is not already in.
        if (canon.length && canon[0].section === this.state.section) {
            var next = canon.filter(function (s) { return s.section !== self.state.section; })[0];
            if (next) this.el.target.value = next.section;
        }
    };

    Roster.prototype.load = function (append) {
        var self = this;
        var st = this.state;
        if (append && st.busy) return Promise.resolve();
        if (append) st.busy = true;

        if (!append && this.el.list && !st.items.length) {
            this.el.list.innerHTML = '<div class="fkss-empty">Loading\u2026</div>';
        }

        var q = 'action=section_roster'
            + '&dept=' + encodeURIComponent(this.dept)
            + '&section=' + encodeURIComponent(st.section || '')
            + '&q=' + encodeURIComponent(st.q || '')
            + '&page=' + st.page
            + '&per_page=' + st.perPage;

        return this.url(q).then(function (d) {
            if (d && d.status === 'error') {
                // A search the engine cannot serve must say so — never
                // silently degrade to a worse match.
                st.busy = false;
                if (self.el.list) {
                    self.el.list.innerHTML = '<div class="fkss-empty">'
                        + esc(d.message || 'Could not load the roster.') + '</div>';
                }
                self.renderPager();
                return;
            }
            var fresh = (d && d.items) || [];
            st.items = append ? st.items.concat(fresh) : fresh;
            st.total = (d && d.total) || 0;
            st.page  = (d && d.page) || 1;
            st.pages = (d && d.pages) || 1;
            if (d && typeof d.may_move === 'boolean') st.mayMove = d.may_move;
            if (d && d.summary) { st.summary = d.summary; self.renderBoard(d.summary); }
            st.busy = false;
            st.loaded = true;
            self.renderList();
            self.renderPager();
            self.syncBar();
        }).catch(function (e) {
            st.busy = false;
            if (e && e.aborted) return;
            if (self.el.list) {
                self.el.list.innerHTML = '<div class="fkss-empty">'
                    + esc((e && e.message) || 'Could not load the roster.') + '</div>';
            }
            self.renderPager();
        });
    };

    // ── list ─────────────────────────────────────────────────────

    Roster.prototype.renderList = function () {
        if (!this.el.list) return;
        var st = this.state;
        if (!st.items.length) {
            this.el.list.innerHTML = '<div class="fkss-empty">'
                + '<i class="fa-solid fa-users-slash"></i>'
                + '<div>' + (st.q ? 'No member matches \u201c' + esc(st.q) + '\u201d here.'
                                  : 'This section is empty.') + '</div></div>';
            this.renderSelectAll();
            return;
        }
        var self = this;
        var rows = st.items.map(function (m) {
            var checked = !!st.sel[m.id];
            var meta = [];
            if (m.member_code) meta.push(m.member_code);
            if (m.age != null) meta.push(m.age + ' yrs');
            if (m.gender === 'M' || m.gender === 'male') meta.push('B.C.');
            else if (m.gender === 'F' || m.gender === 'female') meta.push('A.');
            var isUn = self.isUnassigned(m.section);
            return '<tr class="' + (checked ? 'is-selected' : '') + '" data-id="' + m.id + '">'
                + '<td class="fkss-cb"><input type="checkbox" tabindex="-1" ' + (checked ? 'checked' : '')
                +   ' aria-label="Select ' + esc(m.name || m.full_name) + '"></td>'
                + '<td><div style="display:flex;align-items:center;gap:.6rem;min-width:0">'
                +   (window.TgAvatar ? TgAvatar.html(m.name || m.full_name, m.photo_url, 32) : '')
                +   '<div style="min-width:0"><div>' + esc(m.name || m.full_name) + '</div>'
                +   '<div class="fkss-sub">' + esc(meta.join(' \u00b7 '))
                +     '<button type="button" class="fkss-link" data-hist="' + m.id + '">history</button>'
                +   '</div></div></div></td>'
                + '<td>' + (isUn ? '<span class="fkss-un">Unassigned</span>' : esc(m.section)) + '</td>'
                + '<td class="fkss-phone">' + esc(m.phone || '') + '</td>'
                + '</tr>';
        });
        this.el.list.innerHTML = '<table class="fkss-table"><thead><tr>'
            + '<th class="fkss-cb"></th><th>Member</th><th>Section</th><th>Phone</th>'
            + '</tr></thead><tbody>' + rows.join('') + '</tbody></table>';

        this.el.list.querySelectorAll('tbody tr').forEach(function (tr) {
            tr.addEventListener('click', function (ev) {
                if (ev.target && ev.target.closest && ev.target.closest('[data-hist]')) return;
                self.toggle(parseInt(tr.getAttribute('data-id'), 10));
            });
        });
        this.el.list.querySelectorAll('[data-hist]').forEach(function (btn) {
            btn.addEventListener('click', function (ev) {
                ev.stopPropagation();
                self.showHistory(parseInt(btn.getAttribute('data-hist'), 10));
            });
        });
        this.renderSelectAll();
    };

    Roster.prototype.renderSelectAll = function () {
        if (!this.el.selAll) return;
        var n = this.state.total || 0;
        this.el.selAll.hidden = !n || n <= this.state.items.length;
        this.el.selAll.textContent = this.state.allInSection
            ? 'Clear section selection'
            : 'Select all ' + n + ' in this section';
    };

    // ── pager ────────────────────────────────────────────────────

    Roster.prototype.renderPager = function () {
        if (!this.el.pager) return;
        var st = this.state, el = this.el.pager;
        if (!st.total) {
            // A zero total used to blank the pager entirely, so a failed
            // or empty load looked like a page with no controls at all.
            // Show "Showing 0 of 0" so the state is legible.
            el.innerHTML = '<div class="fkss-pager-info">Showing 0\u20130 of 0</div>';
            return;
        }

        var shown = (st.items || []).length;
        var from = shown ? 1 : 0;
        var to = Math.min(st.total, shown);
        var left = Math.max(0, st.total - to);

        if (this.el.pp && parseInt(this.el.pp.value, 10) !== st.perPage) {
            this.el.pp.value = String(st.perPage);
        }
        var sizes = SIZES.map(function (n) {
            return '<option value="' + n + '"' + (n === st.perPage ? ' selected' : '') + '>'
                + n + '</option>';
        }).join('');

        el.innerHTML = '<div class="fkss-pager-info">Showing ' + from + '\u2013' + to
            + ' of ' + st.total + '</div>'
            + '<div class="fkss-pager-btns">'
            +   '<label class="fkss-rspp">Rows<select class="fkss-pp" data-rpp="1" aria-label="Rows per page">'
            +     sizes + '</select></label>'
            +   (left > 0
                ? '<button type="button" class="fkss-btn fkss-btn-sm fkss-more" data-more="1">'
                  + 'Load more (' + left + ' left)</button>'
                : '<span class="fkss-done">\u2713 All ' + st.total + ' shown</span>')
            +   (st.pages > 1
                ? '<button type="button" class="fkss-btn fkss-btn-sm" data-page="' + (st.page - 1) + '"'
                  + (st.page <= 1 ? ' disabled' : '') + '><i class="fa-solid fa-chevron-left"></i> Prev</button>'
                : '')
            +   (st.pages > 1 ? '<span class="fkss-pos">Page ' + st.page + ' of ' + st.pages + '</span>' : '')
            +   (st.pages > 1
                ? '<button type="button" class="fkss-btn fkss-btn-sm" data-page="' + (st.page + 1) + '"'
                  + (st.page >= st.pages ? ' disabled' : '') + '>Next <i class="fa-solid fa-chevron-right"></i></button>'
                : '')
            + '</div>';

        var self = this;
        var pp = el.querySelector('[data-rpp]');
        if (pp) pp.addEventListener('change', function () { self.setPerPage(this.value); });
        var more = el.querySelector('[data-more]');
        if (more) more.addEventListener('click', function () { self.loadMore(); });
        el.querySelectorAll('[data-page]').forEach(function (b) {
            b.addEventListener('click', function () {
                var p = parseInt(b.getAttribute('data-page'), 10);
                if (!isNaN(p)) self.goTo(p);
            });
        });
    };

    Roster.prototype.setPerPage = function (v) {
        var n = parseInt(v, 10);
        if (SIZES.indexOf(n) < 0) n = DEFAULT_PP;   // refuse anything unexpected
        this.state.perPage = n;
        writePerPage(this.opts, n);
        this.state.page = 1;
        this.state.items = [];
        return this.load(false);
    };

    Roster.prototype.goTo = function (p) {
        var st = this.state;
        if (p < 1 || p > st.pages || p === st.page) return Promise.resolve();
        st.page = p;
        st.items = [];              // a page jump REPLACES the list
        st.allInSection = false;
        return this.load(false);
    };

    Roster.prototype.loadMore = function () {
        var st = this.state;
        if (st.page >= st.pages) return Promise.resolve();
        st.page += 1;               // append CONTINUES the list
        return this.load(true);
    };

    // ── selection ────────────────────────────────────────────────

    Roster.prototype.toggle = function (id) {
        if (!id) return;
        var st = this.state;
        if (st.sel[id]) { delete st.sel[id]; } else { st.sel[id] = true; }
        st.allInSection = false;
        var tr = this.el.list && this.el.list.querySelector('tr[data-id="' + id + '"]');
        if (tr) {
            tr.classList.toggle('is-selected', !!st.sel[id]);
            var cb = tr.querySelector('input[type="checkbox"]');
            if (cb) cb.checked = !!st.sel[id];
        }
        this.syncBar();
    };

    Roster.prototype.toggleAll = function (on) {
        var st = this.state;
        st.allInSection = false;
        st.items.forEach(function (m) {
            if (on) { st.sel[m.id] = true; } else { delete st.sel[m.id]; }
        });
        this.renderList();
        this.syncBar();
    };

    /**
     * Select every member in the bucket, across ALL pages, using real
     * ids from the server. Deliberately separate from the per-page
     * checkbox: "this page" and "this section" must never be confused
     * when a batch move is about to run.
     */
    Roster.prototype.selectAllInSection = function () {
        var self = this, st = this.state;
        if (st.allInSection) { this.clearSelection(); return; }
        var q = 'action=section_ids'
            + '&dept=' + encodeURIComponent(this.dept)
            + '&section=' + encodeURIComponent(st.section || '')
            + '&q=' + encodeURIComponent(st.q || '');
        st.busy = true;
        return this.url(q).then(function (d) {
            st.busy = false;
            if (!d || d.status !== 'success') {
                self.toastMsg((d && d.message) || 'Could not select the whole section.', 'e');
                return;
            }
            st.sel = {};
            (d.ids || []).forEach(function (id) { st.sel[parseInt(id, 10)] = true; });
            st.allInSection = true;
            self.renderList();
            self.syncBar();
        }).catch(function () {
            st.busy = false;
            self.toastMsg('Could not select the whole section.', 'e');
        });
    };

    Roster.prototype.clearSelection = function () {
        this.state.sel = {};
        this.state.allInSection = false;
        this.renderList();
        this.syncBar();
    };

    Roster.prototype.selectedCount = function () {
        var n = 0, k;
        for (k in this.state.sel) { if (this.state.sel[k]) n++; }
        return n;
    };

    Roster.prototype.syncBar = function () {
        var n = this.selectedCount(), st = this.state;
        if (this.el.bar) this.el.bar.hidden = !(n > 0 && st.mayMove);
        if (this.el.selCount) this.el.selCount.textContent = String(n);
        if (this.el.count) this.el.count.textContent = String((st.items || []).length);
        if (this.el.all) {
            this.el.all.checked = st.allInSection
                || (st.items.length > 0 && st.items.every(function (m) { return st.sel[m.id]; }));
        }
        this.renderSelectAll();
    };

    // ── search ───────────────────────────────────────────────────

    Roster.prototype.onSearchInput = function () {
        var self = this, st = this.state;
        st.q = this.el.q ? this.el.q.value : '';
        if (this.el.clear) this.el.clear.style.display = st.q ? 'block' : 'none';
        clearTimeout(st.timer);
        st.timer = setTimeout(function () {
            st.page = 1;
            st.items = [];
            self.load(false);
        }, SEARCH_DEBOUNCE);
    };

    Roster.prototype.clearSearch = function () {
        var st = this.state;
        if (this.el.q) this.el.q.value = '';
        if (this.el.clear) this.el.clear.style.display = 'none';
        st.q = '';
        st.page = 1;
        st.items = [];
        // Removing the filter changes which members the bucket contains,
        // so a "select all in this section" made under the filter can no
        // longer describe it. Drop both, exactly as a section change does.
        st.sel = {};
        st.allInSection = false;
        return this.load(false);
    };

    // ── sections ─────────────────────────────────────────────────

    Roster.prototype.pickSection = function (sec) {
        var st = this.state;
        st.section = sec === UNASSIGNED ? '' : sec;
        st.page = 1;
        st.items = [];
        // A different bucket is a different population — neither the
        // selection nor the whole-bucket flag can carry over.
        st.sel = {};
        st.allInSection = false;
        this.loadSummary();
        return this.load(false);
    };

    Roster.prototype.refresh = function () {
        this.loadSummary();
        return this.load(false);
    };

    // ── writes ───────────────────────────────────────────────────

    Roster.prototype.selectedIds = function () {
        var ids = [], k;
        for (k in this.state.sel) { if (this.state.sel[k]) ids.push(parseInt(k, 10)); }
        return ids;
    };

    Roster.prototype.move = function () {
        var self = this, st = this.state;
        var ids = this.selectedIds();
        if (!ids.length) { this.toastMsg('Select at least one member.', 'e'); return; }
        var target = this.el.target ? this.el.target.value : '';
        if (!target) { this.toastMsg('Choose a section to move them to.', 'e'); return; }

        this.setBusy(true);
        this.post({
            action: 'section_assign',
            section: target,
            member_ids: JSON.stringify(ids),
            expected: st.section || null
        }).then(function (d) {
            self.setBusy(false);
            var ok = d && d.status === 'success';
            self.toastMsg((d && d.message) || (ok ? 'Members moved.' : 'Could not move the members.'),
                ok ? 's' : 'e');
            if (d && d.summary) self.renderBoard(d.summary);
            st.sel = {};
            st.allInSection = false;
            self.refresh();
        }).catch(function (e) {
            self.setBusy(false);
            self.toastMsg((e && e.message) || 'Could not move the members. Nothing was changed.', 'e');
        });
    };

    Roster.prototype.unassign = function () {
        var self = this, st = this.state;
        var ids = this.selectedIds();
        if (!ids.length) { this.toastMsg('Select at least one member.', 'e'); return; }

        this.setBusy(true);
        this.post({
            action: 'section_unassign',
            member_ids: JSON.stringify(ids),
            expected: st.section || null
        }).then(function (d) {
            self.setBusy(false);
            var ok = d && d.status === 'success';
            self.toastMsg((d && d.message) || (ok ? 'Members unassigned.' : 'Could not unassign the members.'),
                ok ? 's' : 'e');
            if (d && d.summary) self.renderBoard(d.summary);
            st.sel = {};
            st.allInSection = false;
            self.refresh();
        }).catch(function (e) {
            self.setBusy(false);
            self.toastMsg((e && e.message) || 'Could not unassign the members. Nothing was changed.', 'e');
        });
    };

    Roster.prototype.setBusy = function (on) {
        this.state.busy = on;
        if (!this.host) return;
        var btns = this.host.querySelectorAll('[data-r="move"],[data-r="unassign"]');
        Array.prototype.forEach.call(btns, function (b) { b.disabled = !!on; });
    };

    Roster.prototype.toastMsg = function (msg, kind) {
        if (window.toast) { window.toast(msg, kind || 's'); return; }
        if (window.showToast) { window.showToast(msg, kind === 'e' ? 'error' : 'success'); return; }
        // Never swallow the outcome silently — the operator must know
        // whether a batch move happened.
        window.alert(msg);
    };

    // ── history ──────────────────────────────────────────────────

    Roster.prototype.showHistory = function (memberId) {
        var self = this;
        if (memberId) {
            this.url('action=member_section_history&member_id=' + memberId)
                .then(function (d) {
                    var items = (d && d.items) || [];
                    self.modal('Section history', items.length
                        ? '<ul class="fkss-hist">' + items.map(function (r) {
                            return '<li><b>' + esc(r.section || 'Unassigned') + '</b> '
                                + '<span class="fkss-dim">' + esc(r.from_date || '') + ' \u2192 '
                                + esc(r.to_date || 'present') + '</span></li>';
                          }).join('') + '</ul>'
                        : '<p class="fkss-dim">No recorded section changes for this member.</p>');
                })
                .catch(function () { self.toastMsg('Could not load this member\u2019s history.', 'e'); });
            return;
        }
        this.url('action=section_moves&dept=' + encodeURIComponent(this.dept) + '&limit=50')
            .then(function (d) {
                var items = (d && d.items) || [];
                self.modal('Recent section moves', items.length
                    ? '<ul class="fkss-hist">' + items.map(function (r) {
                        return '<li><span class="fkss-dim">' + esc(r.at || '') + '</span> '
                            + esc(r.details || r.action || '') + '</li>';
                      }).join('') + '</ul>'
                    : '<p class="fkss-dim">No section moves have been recorded yet.</p>');
            })
            .catch(function () { self.toastMsg('Could not load the move history.', 'e'); });
    };

    Roster.prototype.modal = function (title, bodyHtml) {
        var old = document.getElementById('fkssRosterModal');
        if (old) old.remove();
        var wrap = document.createElement('div');
        wrap.id = 'fkssRosterModal';
        wrap.className = 'fkss-modal';
        wrap.innerHTML = '<div class="fkss-modal-box">'
            + '<div class="fkss-modal-head"><h3>' + esc(title) + '</h3>'
            + '<button type="button" class="fkss-modal-x" aria-label="Close">&times;</button></div>'
            + '<div class="fkss-modal-body">' + bodyHtml + '</div></div>';
        document.body.appendChild(wrap);
        var close = function () { wrap.remove(); };
        wrap.querySelector('.fkss-modal-x').addEventListener('click', close);
        wrap.addEventListener('click', function (e) { if (e.target === wrap) close(); });
    };

    // ── public API ───────────────────────────────────────────────

    var mounted = {};

    window.FKSSSectionRoster = {
        version: '1',
        UNASSIGNED: UNASSIGNED,

        /**
         * Mount the roster into a container. Idempotent per department:
         * calling again returns the existing instance, so a dashboard
         * can call it on every nav click without rebuilding the UI.
         */
        mount: function (opts) {
            opts = opts || {};
            var dept = opts.dept || 'mezmur';
            if (mounted[dept]) return mounted[dept];
            var inst = new Roster(opts);
            mounted[dept] = inst;
            if (opts.autoLoad !== false && inst.host) inst.load(false);
            return inst;
        },

        get: function (dept) { return mounted[dept || 'mezmur'] || null; },

        /** Load lazily — call when a dashboard opens its nav item. */
        open: function (dept) {
            var inst = mounted[dept];
            if (inst && !inst.state.loaded) return inst.load(false);
            return Promise.resolve();
        }
    };
})(window, document);
