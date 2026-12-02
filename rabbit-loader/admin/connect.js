/* Native V3 account connection. Proof secret and bearer stay in memory only. */
(function () {
    'use strict';
    var cfg = window.RL5Config || {};
    var popup = null, pending = null, busy = false, timer = null, activeButton = null;
    var dashboard = new URL(cfg.connectBaseUrl || 'https://dashboard.rabbitloader.com/login');
    // Do not transmit credentials to an unexpected dashboard, even on a modified URL.
    if (dashboard.origin !== 'https://dashboard.rabbitloader.com') { return; }
    function status(message) {
        var el = document.getElementById('rl5-connect-status') || document.querySelector('.rl6-connect-message');
        if (el) el.textContent = message;
    }
    function reset(message) {
        if (timer) window.clearInterval(timer);
        timer = null; busy = false; pending = null; popup = null;
        if (activeButton) activeButton.disabled = false;
        activeButton = null;
        if (message) status(message);
    }
    async function ajax(data) {
        var form = new URLSearchParams(Object.assign({rl_nonce: cfg.nonce}, data));
        var controller = new AbortController();
        var timeout = setTimeout(function () { controller.abort(); }, 25000);
        try {
            var response = await fetch(cfg.ajaxUrl, {method: 'POST', credentials: 'same-origin', body: form, signal: controller.signal});
            var result = await response.json();
            if (!response.ok || !result.result) throw new Error(result.message || 'RabbitLoader connection failed.');
            return result;
        } finally { clearTimeout(timeout); }
    }
    async function start(event) {
        event.preventDefault();
        if (busy) return;
        var p = window.open('about:blank', 'rl_v3_connect_' + Date.now(), 'width=650,height=760,resizable=yes,scrollbars=yes');
        if (!p) { status('Allow popups to connect RabbitLoader.'); return; }
        popup = p; busy = true; activeButton = event.currentTarget; activeButton.disabled = true;
        status('Preparing your secure connection…');
        try {
            var proof = await ajax({action: 'rl6_connection_start'});
            if (p.closed) { reset('Connection window closed. Try again.'); return; }
            pending = proof;
            var next = '/connect-site?' + new URLSearchParams({site: proof.site_url, challenge: proof.challenge_id, admin_origin: window.location.origin}).toString();
            var url = new URL(dashboard.href); url.searchParams.set('next', next);
            p.location.href = url.toString();
            status('Sign in or create an account in the RabbitLoader window.');
            timer = setInterval(function () { if (p.closed) reset('Connection window closed. You can reconnect.'); }, 700);
        } catch (error) { p.close(); reset(error.message || 'Could not start connection.'); }
    }
    window.addEventListener('message', async function (event) {
        if (!pending || event.source !== popup || event.origin !== dashboard.origin) return;
        var data = event.data;
        if (!data || typeof data !== 'object' || data.challenge_id !== pending.challenge_id) return;
        if (data.type === 'rl:v3:ready') {
            popup.postMessage({type: 'rl:v3:proof', challenge_id: pending.challenge_id, secret: pending.secret}, dashboard.origin);
        } else if (data.type === 'rl:v3:connection' && !pending.saving) {
            if (typeof data.api_token !== 'string' || !/^[a-f0-9]{24}$/.test(data.did)) return;
            pending.saving = true;
            var p = popup, challenge = pending.challenge_id;
            status('Saving your RabbitLoader connection…');
            try {
                await ajax({action: 'rl6_connection_save', challenge_id: challenge, api_token: data.api_token, did: data.did});
                p.postMessage({type: 'rl:v3:saved', challenge_id: challenge}, dashboard.origin);
                if (timer) clearInterval(timer);
                pending = null; busy = false;
                window.location.reload();
            } catch (error) {
                if (pending) pending.saving = false;
                status(error.message || 'Could not save the connection.');
                p.postMessage({type: 'rl:v3:save_failed', challenge_id: challenge}, dashboard.origin);
            }
        }
    });
    function bind() { document.querySelectorAll('.rl6-connect-trigger').forEach(function (el) { el.addEventListener('click', start); }); }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', bind); else bind();
})();
