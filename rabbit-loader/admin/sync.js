(function () {
    'use strict';
    // Overview tab behaviour. Sync now still posts to admin-post.php without JS;
    // optimization switches require this script so failures remain visible.
    var cfg = window.RL6Sync || {};
    var TOGGLE_ERRORS = {
        not_allowed: 'You do not have permission to change this setting.',
        bad_key: 'This optimization is not supported by this plugin version.',
        bad_value: 'The requested toggle value was invalid.',
        api_unreachable: 'RabbitLoader could not be reached. Try again in a minute.',
        api_rejected: 'RabbitLoader rejected the setting change.',
        pending_refresh: 'The setting was saved, but confirmation is still pending.',
        save_failed: 'WordPress could not persist this setting.',
        invalid_page_setting: 'The page or optimization setting was invalid.',
        policy_not_synced: 'Refresh RabbitLoader status before changing this page.',
        optimization_revision_conflict: 'The policy changed elsewhere. The latest policy was loaded; try again.',
        optimization_connection_changed: 'The RabbitLoader connection changed. Reload this page.'
    };

    var STOP_TEXT = {
        uploads_not_allowed: 'Uploads are paused for this site (plan or account limit).',
        image_limit: 'Image limit reached for this plan.',
        storage_limit: 'Storage limit reached for this plan.',
        plan_no_uploads: 'This plan does not include image uploads.',
        account_suspended: 'The account is suspended.',
        token_invalid: 'The connection has expired. Reconnect to keep images optimized.',
        site_not_authorized: 'This account is not allowed to manage this site.',
        not_connected: 'This site is not connected.',
        uploads_dir_error: 'WordPress could not read the uploads folder.',
        network: 'Could not reach RabbitLoader. Try again in a minute.'
    };

    function el(id) { return document.getElementById(id); }

    function post(params) {
        var body = new URLSearchParams();
        Object.keys(params).forEach(function (k) { body.set(k, params[k]); });
        return fetch(cfg.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body })
            .then(function (r) {
                return r.text().then(function (raw) {
                    var j = null;
                    try { j = JSON.parse(raw); } catch (ignore) {}
                    if (!r.ok || !j || !j.ok) {
                        if (j && j.error) { throw new Error(String(j.error)); }
                        if (raw === '-1' || r.status === 403) { throw new Error('security_check'); }
                        throw new Error('request_failed');
                    }
                    return j;
                });
            });
    }

    function message(id, text, isError) {
        var p = el(id);
        if (!p) { return; }
        p.textContent = text || '';
        p.classList.toggle('is-error', !!isError);
    }

    // ------------------------------------------------------------------ Sync now

    var sync = { running: false, uploaded: 0, skipped: 0, refused: 0 };

    function updateNumbers(o) {
        if (!o) { return; }
        var nodes = document.querySelectorAll('[data-rl6-num]');
        for (var i = 0; i < nodes.length; i++) {
            var key = nodes[i].getAttribute('data-rl6-num');
            if (Object.prototype.hasOwnProperty.call(o, key)) {
                nodes[i].textContent = o[key];
            }
        }
    }

    function setButton(btn, label, busy) {
        var span = btn.querySelector('.rl6-btn__label');
        (span || btn).textContent = label;
        btn.disabled = !!busy;
        btn.classList.toggle('is-busy', !!busy);
    }

    function syncStep(btn) {
        post({ action: 'rl6_sync_step', nonce: cfg.nonce })
            .then(function (j) {
                var s = j.summary || {};
                sync.uploaded += s.uploaded || 0;
                sync.skipped += s.skipped || 0;
                sync.refused += s.refused || 0;
                updateNumbers(j.overview);

                if (s.stopped === 'already_running') {
                    setButton(btn, 'Waiting…', true);
                    message('rl6-sync-progress', 'A background sync is running. Continuing when it finishes.');
                    return setTimeout(function () { syncStep(btn); }, 5000);
                }
                if (s.stopped) {
                    return syncDone(btn, 'Sync stopped: ' + (STOP_TEXT[s.stopped] || s.stopped), true);
                }
                // Done when a batch found nothing to check AND the media-library scan is
                // back at the start (cursor 0) with an empty queue: every file is settled.
                if ((s.checked || 0) === 0 && (j.cursor || 0) === 0 && (j.queue_left || 0) === 0) {
                    var msg = 'Sync finished. ' + sync.uploaded + ' uploaded.';
                    if (sync.refused > 0) { msg += ' ' + sync.refused + ' could not be uploaded.'; }
                    return syncDone(btn, msg, false);
                }
                var left = j.queue_left || 0;
                setButton(btn, left > 0
                    ? 'Syncing ' + sync.uploaded + ' of ' + (sync.uploaded + left) + '…'
                    : 'Syncing… ' + sync.uploaded + ' uploaded', true);
                setTimeout(function () { syncStep(btn); }, 300);
            })
            .catch(function () {
                syncDone(btn, 'Sync interrupted. Click Sync now to continue where it stopped.', true);
            });
    }

    function syncDone(btn, msg, isError) {
        sync.running = false;
        setButton(btn, 'Sync now', false);
        message('rl6-sync-progress', msg, isError);
    }

    function bindSync() {
        var form = el('rl6-sync-form');
        var btn = el('rl6-sync-all');
        if (!form || !btn) { return; }
        form.addEventListener('submit', function (e) {
            e.preventDefault();
            if (sync.running) { return; }
            sync = { running: true, uploaded: 0, skipped: 0, refused: 0 };
            message('rl6-sync-progress', '');
            setButton(btn, 'Syncing…', true);
            syncStep(btn);
        });
    }

    // ------------------------------------------------------------------ switches

    // Counts only controls that are available here (disabled switches are excluded).
    function updateActiveCount() {
        var out = document.querySelector('[data-rl6-active]');
        if (!out) { return; }
        out.textContent = String(document.querySelectorAll('.rl6-opts .rl6-sw[data-key]:not(:disabled)[aria-checked="true"]').length);
        var total = document.querySelector('[data-rl6-total]');
        if (total) { total.textContent = String(document.querySelectorAll('.rl6-opts .rl6-sw[data-key]:not(:disabled)').length); }
    }

    // Tooltip status text: the server-rendered text is kept while the switch is in
    // its initial position; a changed request shows the requested state instead.
    function setStateText(card, on) {
        var span = card && card.querySelector('[data-rl6-state][data-on]');
        if (!span) { return; }
        if (!span.hasAttribute('data-orig')) { span.setAttribute('data-orig', span.textContent); }
        var initialOn = span.getAttribute('data-initial') === '1';
        span.textContent = on === initialOn ? span.getAttribute('data-orig') : span.getAttribute(on ? 'data-on' : 'data-off');
    }

    function setSwitch(sw, on) {
        sw.setAttribute('aria-checked', on ? 'true' : 'false');
        var card = sw.closest('.rl6-opt, .rl6-ctl');
        if (card) { card.classList.toggle('is-on', on); setStateText(card, on); }
        updateActiveCount();
    }

    function toggle(sw) {
        if (sw.classList.contains('is-saving')) { return; }
        var was = sw.getAttribute('aria-checked') === 'true';
        var name = sw.getAttribute('aria-label') || 'Setting';
        setSwitch(sw, !was); // optimistic
        sw.classList.add('is-saving');
        sw.setAttribute('aria-busy', 'true');
        message('rl6-opt-msg', '');

        post({ action: 'rl6_toggle_pref', nonce: cfg.toggleNonce, key: sw.getAttribute('data-key'), value: was ? '0' : '1' })
            .then(function (j) {
                if (j.desired) {
                    Object.keys(j.desired).forEach(function (key) {
                        var related = document.querySelector('.rl6-opts .rl6-sw[data-key="' + key + '"]');
                        if (related) { setSwitch(related, String(j.desired[key]) === '1'); }
                    });
                } else {
                    setSwitch(sw, String(j.value) === '1');
                }
            })
            .catch(function (error) {
                setSwitch(sw, was); // revert
                var detail = error.message === 'security_check'
                    ? 'Security check expired. Reload this page and try again.'
                    : (TOGGLE_ERRORS[error.message] || 'The request failed. Reload and try again.');
                message('rl6-opt-msg', name + ': ' + detail, true);
            })
            .then(function () {
                sw.classList.remove('is-saving');
                sw.removeAttribute('aria-busy');
            });
    }

    function bindSwitches(root) {
        root.addEventListener('click', function (e) {
            var sw = e.target.closest('.rl6-sw[data-key]');
            if (!sw || !root.contains(sw)) { return; }
            e.preventDefault();
            toggle(sw);
        });
        root.addEventListener('keydown', function (e) {
            var sw = e.target.closest('.rl6-sw[data-key]');
            if (!sw || !root.contains(sw) || (e.key !== ' ' && e.key !== 'Spacebar')) { return; }
            e.preventDefault();
            toggle(sw);
        });
    }

    function legacyTogglePage(sw) {
        if (sw.disabled || sw.classList.contains('is-saving')) { return; }
        var wasDenied = sw.getAttribute('data-denied') === '1';
        var wasOn = sw.getAttribute('aria-checked') === 'true';
        sw.setAttribute('aria-checked', wasOn ? 'false' : 'true');
        sw.classList.add('is-saving');
        sw.setAttribute('aria-busy', 'true');
        message('rl6-page-opt-msg', 'Saving page optimization setting…');
        post({ action: 'rl6_toggle_page_pref', nonce: cfg.pageToggleNonce, path: sw.getAttribute('data-path'), feature: sw.getAttribute('data-feature'), denied: wasDenied ? '0' : '1' })
            .then(function (j) {
                var denied = String(j.denied) === '1';
                sw.setAttribute('data-denied', denied ? '1' : '0');
                sw.setAttribute('data-state', j.state);
                sw.setAttribute('aria-checked', denied ? 'false' : 'true');
                var label = sw.getAttribute('aria-label').split(' — ')[0] + ' — ' + (denied ? 'disabled for this page' : 'enabled (inherited)');
                sw.setAttribute('aria-label', label);
                sw.setAttribute('title', label);
                message('rl6-page-opt-msg', denied ? 'Disabled for this page.' : 'Restored the inherited setting.');
            })
            .catch(function (error) {
                sw.setAttribute('aria-checked', wasOn ? 'true' : 'false');
                var detail = error.message === 'security_check' ? 'Security check expired. Reload this page and try again.' : (TOGGLE_ERRORS[error.message] || 'The request failed. Reload and try again.');
                message('rl6-page-opt-msg', detail, true);
            })
            .then(function () { sw.classList.remove('is-saving'); sw.removeAttribute('aria-busy'); });
    }

    function legacyBindPageSwitches(root) {
        root.addEventListener('click', function (e) {
            var sw = e.target.closest('.rl6-page-switch[data-feature]');
            if (!sw || !root.contains(sw)) { return; }
            e.preventDefault();
            togglePage(sw);
        });
    }

    function pageSwitches(detail) {
        return Array.prototype.slice.call(detail.querySelectorAll('.rl6-page-switch:not(.rl6-page-category-switch)'));
    }

    function updatePagePolicy(detail, deniedKeys, reported) {
        var denied = new Set(deniedKeys || []);
        pageSwitches(detail).forEach(function (item) {
            var feature = item.getAttribute('data-features');
            if (!feature) { return; }
            var off = denied.has(feature);
            item.setAttribute('data-denied', off ? '1' : '0');
            if (item.getAttribute('data-site-on') !== '1') {
                if (item.getAttribute('data-restorable') !== '1') { return; }
                item.disabled = !off;
                item.setAttribute('data-state', off ? (reported ? 'explicit_disabled' : 'pending') : 'unavailable');
                item.setAttribute('aria-checked', 'false');
                var unavailableState = off ? (reported ? 'Disabled for this page' : 'Requested off · awaiting sync') : 'Not reported';
                var unavailableLabel = item.getAttribute('aria-label').split(' — ')[0] + ' — ' + unavailableState;
                item.setAttribute('aria-label', unavailableLabel);
                item.setAttribute('title', unavailableLabel);
                var unavailableText = item.parentNode.querySelector('.rl6-page-item-state');
                if (unavailableText) { unavailableText.textContent = unavailableState; }
                return;
            }
            item.setAttribute('data-state', reported ? (off ? 'explicit_disabled' : 'applied') : 'pending');
            item.setAttribute('aria-checked', off ? 'false' : 'true');
            var state = off ? (reported ? 'Disabled for this page' : 'Requested off · awaiting sync') : (reported ? 'Inherited on' : 'Requested on · awaiting sync');
            var label = item.getAttribute('aria-label').split(' — ')[0] + ' — ' + state;
            item.setAttribute('aria-label', label);
            item.setAttribute('title', label);
            var text = item.parentNode.querySelector('.rl6-page-item-state');
            if (text) { text.textContent = state; }
        });
        detail.querySelectorAll('.rl6-page-group').forEach(function (group) {
            var category = group.querySelector('.rl6-page-category-switch');
            var items = Array.prototype.slice.call(group.querySelectorAll('.rl6-page-switch:not(.rl6-page-category-switch)'));
            var available = items.filter(function (item) { return item.getAttribute('data-site-on') === '1'; });
            var features = (category.getAttribute('data-features') || '').split(',').filter(Boolean);
            var allDenied = features.length > 0 && features.every(function (feature) { return denied.has(feature); });
            var on = available.some(function (item) { return item.getAttribute('aria-checked') === 'true'; });
            category.setAttribute('data-denied', allDenied ? '1' : '0');
            category.setAttribute('aria-checked', on ? 'true' : 'false');
            var row = detail.previousElementSibling;
            var mark = row && row.querySelector('[data-category-mark="' + group.getAttribute('data-category') + '"]');
            if (mark) {
                mark.textContent = available.length ? (on ? '✓' : '×') : '—';
                mark.className = 'rl6-page-mark ' + (available.length ? (on ? 'is-on' : 'is-off') : 'is-unknown');
            }
        });
    }

    function togglePage(sw) {
        if (sw.disabled || sw.classList.contains('is-saving')) { return; }
        var detail = sw.closest('.rl6-page-detail');
        var features = sw.getAttribute('data-features') || '';
        var turnOff = sw.getAttribute('aria-checked') === 'true';
        var beforeReported = !pageSwitches(detail).some(function (item) { return item.getAttribute('data-state') === 'pending'; });
        var beforeDenied = pageSwitches(detail).filter(function (item) { return item.getAttribute('data-denied') === '1'; }).map(function (item) { return item.getAttribute('data-features'); });
        var denied = new Set(beforeDenied);
        features.split(',').filter(Boolean).forEach(function (feature) { if (turnOff) { denied.add(feature); } else { denied.delete(feature); } });
        updatePagePolicy(detail, Array.from(denied), false);
        sw.classList.add('is-saving');
        sw.setAttribute('aria-busy', 'true');
        message('rl6-page-opt-msg', 'Saving page optimization setting…');
        post({ action: 'rl6_toggle_page_pref', nonce: cfg.pageToggleNonce, path: sw.getAttribute('data-path'), features: features, denied: turnOff ? '1' : '0' })
            .then(function (j) {
                var paths = j.policy && j.policy.paths ? j.policy.paths : {};
                updatePagePolicy(detail, paths[sw.getAttribute('data-path')] || [], !!j.reported);
                message('rl6-page-opt-msg', j.reported ? 'Page settings applied.' : 'Page settings saved; plugin report pending.');
            })
            .catch(function (error) {
                updatePagePolicy(detail, beforeDenied, beforeReported);
                var text = error.message === 'security_check' ? 'Security check expired. Reload this page and try again.' : (TOGGLE_ERRORS[error.message] || 'The request failed. Reload and try again.');
                message('rl6-page-opt-msg', text, true);
            })
            .then(function () { sw.classList.remove('is-saving'); sw.removeAttribute('aria-busy'); });
    }

    function bindPageSwitches(root) {
        root.addEventListener('click', function (e) {
            var expand = e.target.closest('[data-page-expand]');
            if (expand && root.contains(expand)) {
                var detail = expand.closest('tr').nextElementSibling;
                var open = detail.hasAttribute('hidden');
                detail.toggleAttribute('hidden', !open);
                expand.setAttribute('aria-expanded', open ? 'true' : 'false');
                expand.textContent = open ? '⌃' : '⌄';
                return;
            }
            var category = e.target.closest('[data-category-expand]');
            if (category && root.contains(category)) {
                var items = category.closest('.rl6-page-group').querySelector('.rl6-page-items');
                var categoryOpen = items.hasAttribute('hidden');
                items.toggleAttribute('hidden', !categoryOpen);
                category.setAttribute('aria-expanded', categoryOpen ? 'true' : 'false');
                return;
            }
            var sw = e.target.closest('.rl6-page-switch[data-features]');
            if (!sw || !root.contains(sw)) { return; }
            e.preventDefault();
            togglePage(sw);
        });
    }

    // ------------------------------------------------------------------ activity

    function bindActivity() {
        var link = document.querySelector('[data-rl6-showall]');
        var box = el('rl6-activity');
        if (!link || !box) { return; }
        link.addEventListener('click', function (e) {
            e.preventDefault();
            var open = box.classList.toggle('is-expanded');
            link.setAttribute('aria-expanded', open ? 'true' : 'false');
            link.textContent = open ? 'Show less' : 'Show all →';
        });
    }

    // ------------------------------------------------------------------ tooltips

    // Escape hides an open info tooltip (WCAG 1.4.13); it returns on the next hover or focus.
    function bindTooltips(root) {
        root.addEventListener('keydown', function (e) {
            if (e.key !== 'Escape' && e.key !== 'Esc') { return; }
            var tip = e.target.closest('.rl6-tip');
            var card = tip && tip.closest('.rl6-ctl');
            if (card) { card.classList.add('is-tip-dismissed'); }
        });
        function reset(e) {
            var card = e.target.closest && e.target.closest('.rl6-ctl');
            if (card) { card.classList.remove('is-tip-dismissed'); }
        }
        root.addEventListener('focusin', reset);
        root.addEventListener('mouseover', function (e) {
            var tip = e.target.closest && e.target.closest('.rl6-tip');
            if (tip) { reset(e); }
        });
    }

    // ------------------------------------------------------------------ diagnostics

    function bindCopyDiagnostics() {
        var btn = document.querySelector('[data-rl6-copy-diag]');
        var src = el('rl6-diag-text');
        if (!btn || !src) { return; }
        btn.hidden = false;
        btn.addEventListener('click', function () {
            var text = src.value;
            function fallback() {
                var area = document.createElement('textarea');
                area.value = text;
                area.setAttribute('readonly', '');
                area.style.position = 'fixed';
                area.style.top = '-1000px';
                document.body.appendChild(area);
                area.select();
                var ok = false;
                try { ok = document.execCommand('copy'); } catch (ignore) {}
                document.body.removeChild(area);
                btn.focus();
                return ok;
            }
            function done(ok) {
                message('rl6-diag-msg', ok ? 'Diagnostics copied.' : 'Copy failed. Expand Advanced diagnostics and copy manually.', !ok);
            }
            if (navigator.clipboard && window.isSecureContext) {
                navigator.clipboard.writeText(text).then(function () { done(true); }, function () { done(fallback()); });
            } else {
                done(fallback());
            }
        });
    }

    function init() {
        var root = document.querySelector('.wrap.rl6');
        if (!root || !cfg.ajaxUrl || !window.fetch || !window.URLSearchParams) { return; }
        root.classList.add('rl6-js');
        bindSync();
        bindSwitches(root);
        bindPageSwitches(root);
        bindActivity();
        bindTooltips(root);
        bindCopyDiagnostics();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
