/* Capture replacement stylesheet outcomes before the parser reaches the link. */
function (marker) {
    'use strict';
    var d = document, anchor = d.currentScript;
    if (!anchor) return;
    var state = {outcome: null, ready: false, stop: stop};
    anchor.rl6CSSObserver = state;
    function observe(event) {
        var target = event.target;
        if (target && target.getAttribute && target.getAttribute('data-rl6-css') === marker) {
            state.outcome = event.type;
        }
    }
    function stop() {
        try { d.removeEventListener('load', observe, true); } catch (_) {}
        try { d.removeEventListener('error', observe, true); } catch (_) {}
    }
    try {
        d.addEventListener('load', observe, true);
        d.addEventListener('error', observe, true);
        state.ready = true;
    } catch (_) { stop(); }
}
