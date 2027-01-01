/* Only explicitly marked listing previews share this authenticated image queue. */
(function () {
    'use strict';
    if (window.__panelThumbnailsStarted) return;
    window.__panelThumbnailsStarted = true;
    var selector = 'img[data-panel-thumbnail-src]';
    var placeholder = 'assets/xcvm/thumbnail-placeholder.svg';
    var entries = new WeakMap(), observed = new WeakSet();
    // Attempt order survives replacement DOM nodes. This stores no image bytes
    // or HTTP result and is bounded independently of the library's size.
    var attempts = new Map(), attemptSequence = 0;
    var active = null, timer = null, stopped = false, leaving = false, navigationEpoch = 0;
    var intersection = typeof IntersectionObserver === 'function' ? new IntersectionObserver(function () {
        schedule();
    }) : null;

    function available() { return !stopped && !leaving && !document.hidden; }
    function schedule() {
        if (timer === null && available()) timer = setTimeout(pump, 0);
    }
    function visible(image) {
        if (!image.isConnected || image.getClientRects().length === 0) return false;
        var rect = image.getBoundingClientRect();
        var width = window.innerWidth || document.documentElement.clientWidth;
        var height = window.innerHeight || document.documentElement.clientHeight;
        return rect.width > 0 && rect.height > 0 && rect.bottom > 0 && rect.right > 0 && rect.top < height && rect.left < width;
    }
    function previewURL(source) {
        try {
            var url = new URL(source, document.baseURI);
            var route = new URL('resize', window.location.href);
            if (url.origin !== route.origin || url.pathname !== route.pathname || url.username || url.password || url.hash) return null;
            return url.href;
        } catch (error) { return null; }
    }
    function removeListeners(job) {
        clearTimeout(job.timeout);
        job.image.removeEventListener('load', job.loaded);
        job.image.removeEventListener('error', job.failed);
    }
    function cancelActive() {
        if (!active) return;
        var job = active;
        active = null;
        removeListeners(job);
        job.entry.state = 'pending';
        // This cancels only our native preview request, never another image or XHR.
        job.image.src = placeholder;
    }
    function finish(job, ok) {
        if (active !== job) return;
        active = null;
        removeListeners(job);
        job.entry.state = ok ? 'loaded' : 'failed';
        if (intersection) intersection.unobserve(job.image);
        observed.delete(job.image);
        if (!ok) job.image.src = placeholder;
        schedule();
    }
    function pump() {
        timer = null;
        if (!available()) return;
        if (active && (!active.image.isConnected || active.image.getAttribute('data-panel-thumbnail-src') !== active.entry.source)) cancelActive();
        if (active) return;
        var images = document.querySelectorAll(selector);
        var candidate = null, oldestAttempt = Infinity;
        for (var index = 0; index < images.length; index++) {
            var image = images[index];
            var source = image.getAttribute('data-panel-thumbnail-src');
            var entry = entries.get(image);
            if (!entry || entry.source !== source) {
                entry = {source: source, url: previewURL(source), state: 'pending'};
                entries.set(image, entry);
                if (!entry.url) entry.state = 'failed';
            }
            if (entry.state !== 'pending') continue;
            if (intersection && !observed.has(image)) { intersection.observe(image); observed.add(image); }
            if (!visible(image)) continue;
            var attempted = attempts.get(entry.url) || 0;
            if (attempted < oldestAttempt) {
                oldestAttempt = attempted;
                candidate = {image: image, entry: entry};
            }
        }
        if (!candidate) return;
        var job = {image: candidate.image, entry: candidate.entry, timeout: null, loaded: null, failed: null};
        job.loaded = function () {
            // A placeholder's already queued load must not release this slot.
            if (previewURL(job.image.currentSrc) === job.entry.url) finish(job, true);
        };
        job.failed = function () { finish(job, false); };
        active = job;
        job.image.addEventListener('load', job.loaded);
        job.image.addEventListener('error', job.failed);
        job.timeout = setTimeout(job.failed, 30000);
        attempts.delete(job.entry.url);
        attempts.set(job.entry.url, ++attemptSequence);
        if (attempts.size > 256) attempts.delete(attempts.keys().next().value);
        job.image.src = job.entry.source; // Keep the existing authenticated resize URL.
    }
    function pause() {
        clearTimeout(timer); timer = null;
        cancelActive();
    }
    function removed(node) {
        if (!node || node.nodeType !== 1 || node.isConnected) return;
        var images = node.matches && node.matches(selector) ? [node] : [];
        if (node.querySelectorAll) images = images.concat(Array.prototype.slice.call(node.querySelectorAll(selector)));
        images.forEach(function (image) {
            if (intersection) intersection.unobserve(image);
            observed.delete(image);
            entries.delete(image);
        });
    }
    if (typeof MutationObserver === 'function') {
        new MutationObserver(function (records) {
            records.forEach(function (record) { Array.prototype.forEach.call(record.removedNodes || [], removed); });
            schedule();
        }).observe(document.documentElement, {childList: true, subtree: true, attributes: true, attributeFilter: ['data-panel-thumbnail-src']});
    }
    document.addEventListener('visibilitychange', function () {
        if (document.hidden) pause(); else schedule();
    });
    window.addEventListener('scroll', schedule, {passive: true, capture: true});
    window.addEventListener('resize', schedule, {passive: true});
    document.addEventListener('DOMContentLoaded', schedule);
    if (window.jQuery) window.jQuery(document).on('draw.dt.panelThumbnails', schedule);
    if (window.navigation && typeof window.navigation.addEventListener === 'function') {
        window.navigation.addEventListener('navigate', function (event) {
            if (!event.destination || event.destination.sameDocument || event.downloadRequest != null || !event.signal) return;
            var epoch = ++navigationEpoch;
            leaving = true;
            pause();
            event.signal.addEventListener('abort', function () {
                Promise.resolve().then(function () {
                    if (epoch !== navigationEpoch || stopped) return;
                    leaving = false;
                    schedule();
                });
            }, {once: true});
        });
    }
    window.addEventListener('pagehide', function () {
        stopped = true; navigationEpoch++;
        pause();
    });
    window.addEventListener('pageshow', function (event) {
        if (event.persisted) { stopped = false; leaving = false; navigationEpoch++; schedule(); }
    });
    schedule();
})();
