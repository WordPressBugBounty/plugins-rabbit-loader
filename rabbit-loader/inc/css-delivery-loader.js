/* Static, locally shipped CSS recovery bootstrap. No remote executable code. */
function (marker, mode, originals) {
    'use strict';
    var d = document, link = null, timer = null, finished = false;
    // The bootstrap follows the exact generated link; no selector built from remote data.
    var anchor = d.currentScript;
    if (anchor && anchor.previousElementSibling && anchor.previousElementSibling.getAttribute('data-rl6-css') === marker) {
        link = anchor.previousElementSibling;
    }
    if (!link) {
        var links = d.getElementsByTagName('link');
        for (var i = 0; i < links.length; i++) {
            if (links[i].getAttribute('data-rl6-css') === marker) { link = links[i]; break; }
        }
    }
    if (!link) return;
    function cleanup() {
        if (timer !== null) { try { window.clearTimeout(timer); } catch (_) {} timer = null; }
        try { link.removeEventListener('load', loaded); link.removeEventListener('error', failed); } catch (_) {}
    }
    function loaded() {
        if (finished) return;
        finished = true;
        if (mode === 'async') link.media = 'all';
        cleanup();
    }
    function failed() {
        if (finished) return;
        // Async uses the original URL. Restore its media even if the network failed.
        // Replacement modes restore the original ordered group in the same position.
        if (mode === 'async') { loaded(); return; }
        try {
            if (!link.parentNode) return;
            var parent = link.parentNode, frag = d.createDocumentFragment();
            for (var j = 0; j < originals.length; j++) {
                var original = d.createElement('link'), attrs = originals[j];
                // Attribute names are a fixed allowlist; never execute strings as HTML/JS.
                original.setAttribute('rel', 'stylesheet');
                original.setAttribute('href', attrs.href);
                if (attrs.id) original.setAttribute('id', attrs.id);
                if (attrs.type) original.setAttribute('type', attrs.type);
                if (attrs.media) original.setAttribute('media', attrs.media);
                frag.appendChild(original);
            }
            parent.insertBefore(frag, link);
            parent.removeChild(link);
        } catch (_) {
            // If a host script prevents DOM changes, keep the current link rather than throw.
        } finally {
            finished = true;
            cleanup();
        }
    }
    try {
        if (mode !== 'async') {
            // A CSSOM sheet alone does not attest successful HTTP/SRI loading.
            // The preceding observer captures events even before this script runs.
            var observer = link.previousElementSibling;
            var state = observer && observer.rl6CSSObserver;
            if (state) { state.stop(); delete observer.rl6CSSObserver; }
            if (!state || !state.ready || state.outcome === 'error') { failed(); return; }
            if (state.outcome === 'load') { loaded(); return; }
            // The parser can resume before the stylesheet event is dispatched.
            // Subscribe in the same JS turn as stopping the capture observer.
            link.addEventListener('load', loaded);
            link.addEventListener('error', failed);
            timer = window.setTimeout(failed, 3000);
            return;
        }
        if (link.sheet) { loaded(); return; }
        link.addEventListener('load', loaded);
        link.addEventListener('error', failed);
        timer = window.setTimeout(function () {
            if (mode === 'async' || link.sheet) loaded(); else failed();
        }, 3000);
        if (link.sheet) loaded(); // close the check/listener race
    } catch (_) {
        // A failed listener/timer registration must not strand a print/nonmatching sheet.
        failed();
    }
}
