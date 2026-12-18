/*
 * Luminal CMS — BlogManager 2.0: share-embed loader for public blog pages
 * @file /admin/modules/BlogManager/js/share-embeds.js
 *
 * Developed for & licensed to Brightborn Group for Luminal CMS by Tim Morgan & Morphient AI
 *
 * . Loaded once (deferred) by sb_share_loader_tag() only on a page that holds an
 * embed. It does two things:
 *   1. YouTube facade: a click on the thumbnail
 *      swaps in the youtube-nocookie player. With scripts blocked the thumbnail is a plain link.
 *   2. X / Instagram: each provider's OFFICIAL embed script is loaded once per page, only
 *      if the page has that embed, and only when one of them comes near the viewport. The script
 *      URLs are constants below; nothing is ever read from the page to decide what to load.
 * Vimeo, Facebook and TikTok (iframe player) are plain lazy iframes and need nothing from here.
 * X on a dark page: blockquotes get data-theme="dark" (see isDark) before widgets.js runs.
 */
(function () {
    'use strict';
    if (window.__sbShareEmbeds) return;
    window.__sbShareEmbeds = true;

    var SCRIPTS = {
        x: 'https://platform.twitter.com/widgets.js',
        instagram: 'https://www.instagram.com/embed.js'
    };
    var SANDBOX = 'allow-scripts allow-same-origin allow-presentation allow-popups allow-popups-to-escape-sandbox';
    var loaded = {};

    /* Dark page? Measure the effective background colour (first non-transparent from the embed up to
       <html>); luminance < 0.5 = dark. Read before widgets.js builds the tweet, so it needs no server flag
       and follows whatever the site's theme/CSS (or a dark-mode media query) actually paints. */
    function isDark(el) {
        try {
            for (var n = el; n && n.nodeType === 1; n = n.parentElement) {
                var m = /rgba?\(\s*(\d+)[ ,]+(\d+)[ ,]+(\d+)(?:[ ,/]+([\d.]+))?/.exec(getComputedStyle(n).backgroundColor || '');
                if (!m || (m[4] !== undefined && parseFloat(m[4]) < 0.5)) continue;
                var c = [m[1], m[2], m[3]].map(function (v) { v = v / 255; return v <= 0.03928 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4); });
                return 0.2126 * c[0] + 0.7152 * c[1] + 0.0722 * c[2] < 0.4;
            }
        } catch (e) { /* default light */ }
        return false;
    }

    function themeX() {
        Array.prototype.forEach.call(document.querySelectorAll('[data-sb-embed="x"] blockquote.twitter-tweet:not([data-theme])'), function (b) {
            if (isDark(b.parentElement || b)) b.setAttribute('data-theme', 'dark');
        });
    }

    function rescan(p) {
        try {
            if (p === 'instagram' && window.instgrm && window.instgrm.Embeds) window.instgrm.Embeds.process();
            if (p === 'x' && window.twttr && window.twttr.widgets) window.twttr.widgets.load();
        } catch (e) { /* the fallback link stays */ }
    }

    function load(p) {
        if (!Object.prototype.hasOwnProperty.call(SCRIPTS, p)) return;
        if (loaded[p]) { if (p === 'x') themeX(); rescan(p); return; }
        loaded[p] = true;
        if (p === 'x') themeX();
        var s = document.createElement('script');
        s.src = SCRIPTS[p];
        s.async = true;
        s.charset = 'utf-8';
        s.onload = function () { rescan(p); };
        document.head.appendChild(s);
    }

    /* 1. YouTube facade */
    document.addEventListener('click', function (e) {
        var y = e.target && e.target.closest ? e.target.closest('.sb-yt') : null;
        if (!y || y.querySelector('iframe')) return;
        var id = y.getAttribute('data-yt') || '';
        if (!/^[A-Za-z0-9_-]{11}$/.test(id)) return;
        e.preventDefault();
        var f = document.createElement('iframe');
        f.src = 'https://www.youtube-nocookie.com/embed/' + id + '?autoplay=1&rel=0';
        f.title = 'YouTube video';
        f.allow = 'autoplay; encrypted-media; picture-in-picture; fullscreen';
        f.allowFullscreen = true;
        f.setAttribute('sandbox', SANDBOX);
        f.setAttribute('referrerpolicy', 'strict-origin-when-cross-origin');
        f.style.cssText = 'position:absolute;inset:0;width:100%;height:100%;border:0';
        y.innerHTML = '';
        y.appendChild(f);
    });

    /* 2. Social embeds: one script per provider, when the first one nears the viewport */
    function start() {
        var els = Array.prototype.slice.call(document.querySelectorAll('[data-sb-embed]')).filter(function (el) {
            return Object.prototype.hasOwnProperty.call(SCRIPTS, el.getAttribute('data-sb-embed'));
        });
        if (!els.length) return;
        if (!('IntersectionObserver' in window)) {
            els.forEach(function (el) { load(el.getAttribute('data-sb-embed')); });
            return;
        }
        var io = new IntersectionObserver(function (entries) {
            entries.forEach(function (en) {
                if (!en.isIntersecting) return;
                io.unobserve(en.target);
                load(en.target.getAttribute('data-sb-embed'));
            });
        }, { rootMargin: '600px 0px' });
        els.forEach(function (el) { io.observe(el); });
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start);
    else start();
})();
