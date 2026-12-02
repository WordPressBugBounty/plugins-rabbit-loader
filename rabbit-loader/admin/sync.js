(function () {
    'use strict';
    // Overview tab behaviour. Everything here is an enhancement: without JS,
    // Sync now posts to admin-post.php, the switches link to the Optimizations
    // tab form, and the activity log shows all rows.
    var cfg = window.RL6Sync || {};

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
                return r.json().catch(function () { return null; }).then(function (j) {
                    if (!r.ok || !j || !j.ok) { throw new Error('request failed'); }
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

    function updateActiveCount() {
        var out = document.querySelector('[data-rl6-active]');
        if (!out) { return; }
        out.textContent = String(document.querySelectorAll('.rl6-sw[aria-checked="true"]').length);
    }

    function setSwitch(sw, on) {
        sw.setAttribute('aria-checked', on ? 'true' : 'false');
        var card = sw.closest('.rl6-opt');
        if (card) { card.classList.toggle('is-on', on); }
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
                setSwitch(sw, String(j.value) === '1');
            })
            .catch(function () {
                setSwitch(sw, was); // revert
                message('rl6-opt-msg', name + ' could not be saved. Try again, or use the Optimizations tab.', true);
            })
            .then(function () {
                sw.classList.remove('is-saving');
                sw.removeAttribute('aria-busy');
            });
    }

    function bindSwitches() {
        var sws = document.querySelectorAll('.rl6-sw[data-key]');
        for (var i = 0; i < sws.length; i++) {
            (function (sw) {
                sw.addEventListener('click', function (e) {
                    e.preventDefault();
                    toggle(sw);
                });
                sw.addEventListener('keydown', function (e) {
                    if (e.key === ' ' || e.key === 'Spacebar') {
                        e.preventDefault();
                        toggle(sw);
                    }
                });
            })(sws[i]);
        }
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

    function init() {
        var root = document.querySelector('.wrap.rl6');
        if (!root || !cfg.ajaxUrl || !window.fetch || !window.URLSearchParams) { return; }
        root.classList.add('rl6-js');
        bindSync();
        bindSwitches();
        bindActivity();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
