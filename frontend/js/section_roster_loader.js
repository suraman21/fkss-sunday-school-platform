/**
 * Loads the SHARED section roster component for the Mezmur dashboard.
 *
 * The section roster (admin/js/section_roster.js → FKSSSectionRoster)
 * is one component used by the Mezmur, HR and Information dashboards.
 * The sections it manages are the Sunday school's global age buckets,
 * so all three dashboards work on the same members through the same
 * endpoint (admin/api_section_roster.php).
 *
 * Why this file exists:
 *   The Mezmur page is rendered by frontend/layouts/base.php, whose
 *   $pageScripts mechanism resolves from frontend/js/ only. Rather
 *   than teach that shared layout about a second script root (and
 *   have every other page carry the change), this tiny loader pulls
 *   the component in on the one page that needs it.
 *
 * Deferred + on-demand: the component is fetched once, the first
 * time any code calls FKSSRosterReady(), and the promise is cached.
 */
(function (window, document) {
    'use strict';

    var SRC = '/admin/js/section_roster.js?v=1';
    var pending = null;

    function load() {
        if (window.FKSSSectionRoster) return Promise.resolve(window.FKSSSectionRoster);
        if (pending) return pending;

        pending = new Promise(function (resolve, reject) {
            var s = document.createElement('script');
            s.src = SRC;
            s.async = true;
            s.onload = function () {
                if (window.FKSSSectionRoster) resolve(window.FKSSSectionRoster);
                else reject(new Error('Section roster loaded but did not register.'));
            };
            s.onerror = function () { reject(new Error('Could not load the section roster component.')); };
            document.head.appendChild(s);
        });
        return pending;
    }

    /**
     * Resolve with the component, then mount it.
     * Never throws: a failure is reported to the operator instead of
     * leaving an empty tab with no explanation.
     */
    window.FKSSRosterReady = function (opts) {
        return load().then(function (Roster) {
            return Roster.mount(opts);
        }).catch(function (e) {
            var host = document.querySelector((opts && opts.host) || '#fkssSectionRosterHost');
            if (host) {
                host.innerHTML = '<div style="padding:2rem 1rem;text-align:center;color:#64748b;font-size:.85rem">'
                    + (e && e.message ? e.message : 'Could not load the section roster.')
                    + '</div>';
            }
            if (window.toast) window.toast('Could not load the section roster. Please reload the page.', 'e');
            return null;
        });
    };

    // Eagerly warm the component: by the time an operator clicks the
    // Section Roster tab it is usually already in the browser.
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', load);
    } else {
        load();
    }
})(window, document);
