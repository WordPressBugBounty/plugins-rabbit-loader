(function (src, id) {
    'use strict';
    var anchor = document.currentScript;
    var done = false;
    var timer = null;
    var events = ['pointerdown', 'touchstart', 'keydown', 'scroll', 'click'];
    function start() {
        if (done) return;
        done = true;
        if (timer !== null && window.clearTimeout) window.clearTimeout(timer);
        if (window.removeEventListener) for (var i = 0; i < events.length; i++) window.removeEventListener(events[i], start, true);
        var script = document.createElement('script');
        script.id = id;
        script.async = false;
        script.src = src;
        // No event cancellation, synthetic clicks, or form replay. Only independent,
        // nonessential scripts that do not need the first interaction may be approved.
        if (anchor && anchor.parentNode) anchor.parentNode.insertBefore(script, anchor);
        else (document.head || document.documentElement).appendChild(script);
    }
    try {
        if (!anchor || !window.addEventListener || !window.removeEventListener) { start(); return; }
        for (var i = 0; i < events.length; i++) window.addEventListener(events[i], start, {capture:true, passive:true});
        timer = window.setTimeout(start, 3000);
    } catch (e) { start(); }
})
