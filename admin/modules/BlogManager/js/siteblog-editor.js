/*
 * Morphient AI Platform Manager v1.0.0
 * Copyright 2026 Morphient AI. Included in Luminal Open by special permission: you may use, change and share this file as part of Luminal Open. No other rights are granted.
 *
 * Module: SiteBlog v1.0.0
 * File: js/siteblog-editor.js
 *
 * Developed for & licensed to Brightborn Group for Luminal CMS by Tim Morgan & Morphient AI
 *
 * Ported to Luminal CMS as BlogManager 2.0's post editor. Luminal changes: no browser
 * popups (the link prompt is an in-place field via /js/inplace-ui.js, loaded by BlogManager.php); image
 * uploads go to blog_api.php as a POST carrying the page's X-CSRF-Token; messages go to window.BM.note.
 *
 * BL-49 Phase 1 — the post-body editor. Wraps the vendored TipTap bundle
 * (js/vendor/tiptap.bundle.js, global `SBTiptap`) and exposes one global,
 * `SBBlogEditor`, that siteblog-admin.js mounts/destroys around the post form.
 *
 * Contract with siteblog-admin.js:
 *   - The form still contains a hidden <textarea id="sb-p-body"> ("the mirror").
 *     It stays the single serialisation source of truth — collectPostFormData()
 *     reads it unchanged. This file keeps it in sync with the editor.
 *   - On every edit we write editor.getHTML() into the mirror AND dispatch a
 *     bubbling `input` event from it, so the existing delegated dirty-tracking
 *     on #sb-post-editor fires exactly as it did for the raw textarea.
 *   - mount() must run before markClean() in openPostEditor(), so the baseline
 *     snapshot captures TipTap's normalised HTML, not the raw stored string
 *     (otherwise every post opens "dirty").
 *
 * Phase 2 will add: slash menu, source view, full-screen, tables, deeper
 * paste-from-Word cleaning. Phase 3: YouTube node + {{media:...}} placeholder.
 *
 * Luminal share resolution: pasting a YouTube, Vimeo, X, Facebook, Instagram or
 * TikTok link alone on an empty line turns it into an embed card (preview + placement + the marker
 * underneath). It is stored as <p>{{media:PROVIDER:REF[:PLACEMENT]}}</p>, the marker the server renders.
 * The parser below is the JavaScript twin of sb_share_parse() in siteblog/SiteBlogShare.php; both are
 * tested against tests/share_cases.json. Short links (vm.tiktok.com, facebook.com/share/…) get an
 * in-place message asking for the full link — nothing is fetched. No popups.
 *
 * fix: dragging a video from YouTube (or copying its picture) hands the editor the
 * THUMBNAIL picture (i.ytimg.com/vi/<id>/…), not the link, so it landed as a plain image. Drop and paste
 * now look for a YouTube video in what was dragged/copied (a watch/shorts/youtu.be link, or a thumbnail
 * picture) and add the YouTube embed card instead. Anything else (other pictures, Facebook, text) is
 * handled exactly as before. SBShare.ytThumb is the twin of sb_share_yt_thumb_id() (the server turns
 * thumbnails already saved in posts into the player).
 */
(function () {
    'use strict';

    var T = window.SBTiptap;               // vendored bundle global
    var state = null;                       // { editor, mirror, toolbar, footer, mountEl }
    var UPLOAD_ACTION = 'upload_image';   // Luminal: blog_api.php
    var WPM = 225;

    function apiUrl(action) {
        var base = (window.SB_BOOT && window.SB_BOOT.api) || '';
        return base + (base.indexOf('?') < 0 ? '?' : '&') + 'action=' + encodeURIComponent(action);
    }
    function note(msg, kind) {
        if (window.BM && typeof window.BM.note === 'function') window.BM.note(msg, kind || 'info');   // Luminal
    }
    function isUrl(s) {
        s = String(s || '').trim();
        return /^https?:\/\/\S+$/i.test(s) && !/\s/.test(s);
    }

    /* ── Paste cleaning (basic — Phase 2 does the full pass) ──────────
       Word / Google Docs dump a lot that ProseMirror's schema would drop
       anyway; this just removes the noisiest wrappers up front so the
       schema parse has less to do and nothing weird flashes on screen. */
    function cleanPastedHtml(html) {
        return String(html || '')
            .replace(/<!--[\s\S]*?-->/g, '')                       // conditional + normal comments
            .replace(/<\/?(o:p|xml|w:[^>]*|m:[^>]*)[^>]*>/gi, '')  // office namespaces
            .replace(/<(style|script|link|meta)[\s\S]*?<\/\1>/gi, '')
            .replace(/<(meta|link)[^>]*>/gi, '')
            .replace(/ (class|lang|style)="[^"]*"/gi, function (m) {
                // keep nothing MSO, keep nothing inline-styled from a paste
                return /mso-|Mso|font-family|margin|line-height|WordSection/.test(m) ? '' : m;
            })
            .replace(/<span[^>]*>(\s*)<\/span>/gi, '$1')            // empty spans
            .replace(/ /g, ' ');
    }

    function uploadImage(file) {
        var fd = new FormData();
        fd.append('file', file);
        fd.append('action', UPLOAD_ACTION);
        fd.append('kind', 'post');
        /* Luminal: same-origin POST with the page's CSRF token (blog_api.php refuses anything else). */
        return fetch(apiUrl(UPLOAD_ACTION), {
            method: 'POST', body: fd, credentials: 'same-origin',
            headers: { 'X-CSRF-Token': (window.SB_BOOT && window.SB_BOOT.csrf) || '', 'Accept': 'application/json' }
        }).then(function (r) { return r.json(); });
    }

    function altFromName(name) {
        return String(name || '').replace(/\.[^.]+$/, '').replace(/[-_]+/g, ' ')
            .replace(/["'<>]/g, '').trim();
    }

    /* Insert an image once its upload resolves. `at` is an optional doc
       position (drop); otherwise it lands at the caret. */
    function insertUploadedImage(file, at) {
        note('Uploading image…');
        uploadImage(file).then(function (res) {
            if (!res || !res.ok) { note((res && res.error) || 'Image upload failed', 'error'); return; }
            var attrs = { src: res.url, alt: altFromName(file.name) };
            /* Seed the on-screen width from the upload's real dimensions, capped
               to the editor column, so a big photo doesn't land full-bleed and
               the resize handle has a sane starting point. */
            var colW = state.mountEl ? state.mountEl.clientWidth : 0;
            if (res.width && colW) attrs.width = String(Math.min(parseInt(res.width, 10) || colW, colW));
            var chain = state.editor.chain().focus();
            if (typeof at === 'number') chain = chain.insertContentAt(at, { type: 'image', attrs: attrs });
            else chain = chain.setImage(attrs);
            chain.run();
            note('Image inserted', 'success');
        }).catch(function () { note('Image upload failed', 'error'); });
    }

    function imageFilesFrom(list) {
        return Array.prototype.filter.call(list || [], function (f) {
            return f && f.type && f.type.indexOf('image/') === 0;
        });
    }

    /* ── Resizable / placeable image (BL-140) ────────────────────────
       Extends the vendored @tiptap/extension-image with two attributes --
       `width` (serialised as the HTML width attr) and `data-align`
       (left|center|right|full) -- and a plain-DOM NodeView that draws a
       drag handle and a small alignment bar while the image is selected.
       No rebundle: everything here runs against the already-exported
       T.Image + bundled @tiptap/core. Storage stays plain HTML, e.g.
       <img src="…" width="640" data-align="left" style="max-width:100%;height:auto">. */
    var IMG_MIN_W = 80;
    var IMG_ALIGNS = [
        ['left', '⬅', 'Float left'],
        ['center', '⬍', 'Centre'],
        ['right', '➡', 'Float right'],
        ['full', '⤢', 'Full width']
    ];

    /* This build's plain-object node views are NOT handed `updateAttributes`
       (it throws "not a function"), so commit attribute changes straight to
       the doc via a setNodeMarkup transaction at the node's own position.
       That is what makes a resize / re-align reach getHTML() -> the mirror
       -> the live preview. */
    function commitImageAttrs(props, patch) {
        if (typeof props.getPos !== 'function') return;
        var pos = props.getPos();
        if (pos == null) return;
        var view = props.editor.view;
        var cur = view.state.doc.nodeAt(pos);
        if (!cur) return;
        var attrs = Object.assign({}, cur.attrs, patch);
        view.dispatch(view.state.tr.setNodeMarkup(pos, undefined, attrs));
    }

    /* Luminal the picture that is the post's featured image wears a "Featured" badge and a
       border, and every other picture offers "Use as featured image". EDITOR ONLY: both live on the NodeView's
       own DOM, which TipTap never serialises (getHTML() is built from the document model), so the saved HTML
       never carries them. blog-admin.js tells us the featured address (setFeatured) and gets the clicks (onUseFeatured). */
    var featuredSrc = '';
    function markFeatured(wrap, src) {
        var on = !!featuredSrc && src === featuredSrc;
        wrap.classList.toggle('is-featured', on);
    }
    function imageNodeView(props) {
        var node = props.node;
        var updateAttributes = function (patch) { commitImageAttrs(props, patch); };

        var wrap = document.createElement('div');
        wrap.className = 'sb-ed-img';
        wrap.setAttribute('data-align', node.attrs['data-align'] || 'full');

        var img = document.createElement('img');
        img.src = node.attrs.src;
        img.alt = node.attrs.alt || '';
        if (node.attrs.title) img.title = node.attrs.title;
        if (node.attrs.width) img.setAttribute('width', node.attrs.width);
        wrap.appendChild(img);

        var bar = document.createElement('div');
        bar.className = 'sb-ed-img-bar';
        bar.contentEditable = 'false';
        IMG_ALIGNS.forEach(function (a) {
            var btn = document.createElement('button');
            btn.type = 'button';
            btn.textContent = a[1];
            btn.title = a[2];
            btn.dataset.align = a[0];
            btn.addEventListener('mousedown', function (e) { e.preventDefault(); });
            btn.addEventListener('click', function () { updateAttributes({ 'data-align': a[0] }); });
            bar.appendChild(btn);
        });
        wrap.appendChild(bar);

        var feat = document.createElement('span');   // Luminal editor-only badge
        feat.className = 'sb-ed-img-feat';
        feat.contentEditable = 'false';
        feat.textContent = 'Featured';
        wrap.appendChild(feat);
        /* Luminal a small tool bar over the picture on hover, focus or tap (selected) — never a
           dialog. A normal picture: "Make Featured?". The featured one: "Currently used as Featured Image — Replace?"
           (the picture box's chooser / upload, or "Make Featured?" on another picture) and "Remove" (none; the first
           picture is then not added back). */
        var tool = document.createElement('span');
        tool.className = 'sb-ed-img-ftool';
        tool.contentEditable = 'false';
        function tbtn(cls, text, fn) {
            var b = document.createElement('button');
            b.type = 'button'; b.className = cls; b.textContent = text;
            b.addEventListener('mousedown', function (e) { e.preventDefault(); });
            b.addEventListener('click', function (e) { e.preventDefault(); e.stopPropagation(); fn(); });
            return b;
        }
        var use = tbtn('sb-ed-img-use', 'Make Featured?', function () {
            if (typeof api.onUseFeatured === 'function') api.onUseFeatured(img.getAttribute('src') || '');
            imgNote(img.getAttribute('src') || '', 'Now the featured image', 'ok');
        });
        var cur = document.createElement('span');
        cur.className = 'sb-ed-img-cur';
        cur.textContent = 'Currently used as Featured Image \u2014';
        var rep = tbtn('sb-ed-img-replace', 'Replace?', function () { if (typeof api.onReplaceFeatured === 'function') api.onReplaceFeatured(); });
        var rem = tbtn('sb-ed-img-remove', 'Remove', function () {
            if (typeof api.onRemoveFeatured === 'function') api.onRemoveFeatured();
            imgNote(img.getAttribute('src') || '', 'No featured image now', 'ok');
        });
        tool.appendChild(use); tool.appendChild(cur); tool.appendChild(rep); tool.appendChild(rem);
        wrap.appendChild(tool);
        markFeatured(wrap, node.attrs.src);

        var handle = document.createElement('span');
        handle.className = 'sb-ed-img-handle';
        handle.contentEditable = 'false';
        wrap.appendChild(handle);

        var dragging = false, startX = 0, startW = 0;
        function onMove(e) {
            if (!dragging) return;
            var w = Math.round(startW + (e.clientX - startX));
            var max = wrap.parentElement ? wrap.parentElement.clientWidth : 0;
            if (max) w = Math.min(w, max);
            w = Math.max(IMG_MIN_W, w);
            img.setAttribute('width', String(w));
        }
        function onUp() {
            if (!dragging) return;
            dragging = false;
            document.removeEventListener('mousemove', onMove);
            document.removeEventListener('mouseup', onUp);
            updateAttributes({ width: img.getAttribute('width') });
        }
        handle.addEventListener('mousedown', function (e) {
            e.preventDefault();
            e.stopPropagation();
            dragging = true;
            startX = e.clientX;
            startW = img.getBoundingClientRect().width;
            document.addEventListener('mousemove', onMove);
            document.addEventListener('mouseup', onUp);
        });

        return {
            dom: wrap,
            update: function (updated) {
                if (updated.type.name !== node.type.name) return false;
                node = updated;
                if (updated.attrs.src !== img.getAttribute('src')) img.src = updated.attrs.src;
                markFeatured(wrap, updated.attrs.src);
                img.alt = updated.attrs.alt || '';
                if (updated.attrs.width) img.setAttribute('width', updated.attrs.width);
                else img.removeAttribute('width');
                wrap.setAttribute('data-align', updated.attrs['data-align'] || 'full');
                return true;
            },
            selectNode: function () { wrap.classList.add('is-selected'); },
            deselectNode: function () { wrap.classList.remove('is-selected'); },
            ignoreMutation: function () { return true; }
        };
    }

    function buildImageExtension() {
        return T.Image.extend({
            addAttributes: function () {
                var parent = this.parent ? this.parent() : {};
                return Object.assign({}, parent, {
                    width: {
                        default: null,
                        parseHTML: function (el) {
                            return el.getAttribute('width') || (el.style && el.style.width) || null;
                        },
                        renderHTML: function (attrs) {
                            return attrs.width ? { width: String(attrs.width).replace(/px$/, '') } : {};
                        }
                    },
                    /* Luminal where a picture copied to this site came from (kept with the picture) */
                    'data-source-url': {
                        default: null,
                        parseHTML: function (el) { return el.getAttribute('data-source-url') || null; },
                        renderHTML: function (attrs) { return attrs['data-source-url'] ? { 'data-source-url': attrs['data-source-url'] } : {}; }
                    },
                    'data-align': {
                        default: 'full',
                        parseHTML: function (el) { return el.getAttribute('data-align') || 'full'; },
                        renderHTML: function (attrs) {
                            return { 'data-align': attrs['data-align'] || 'full' };
                        }
                    }
                });
            },
            addNodeView: function () {
                return function (props) { return imageNodeView(props); };
            }
        }).configure({
            inline: false,
            HTMLAttributes: { style: 'max-width:100%;height:auto' }
        });
    }


    /* ── Share links: twin of sb_share_parse() / sb_share_ref() ── */
    var SHARE_HOSTS = {
        'youtube.com': 'youtube', 'www.youtube.com': 'youtube', 'm.youtube.com': 'youtube',
        'music.youtube.com': 'youtube', 'youtu.be': 'youtube',
        'youtube-nocookie.com': 'youtube', 'www.youtube-nocookie.com': 'youtube',
        'vimeo.com': 'vimeo', 'www.vimeo.com': 'vimeo', 'player.vimeo.com': 'vimeo',
        'x.com': 'x', 'www.x.com': 'x', 'mobile.x.com': 'x',
        'twitter.com': 'x', 'www.twitter.com': 'x', 'mobile.twitter.com': 'x',
        'facebook.com': 'facebook', 'www.facebook.com': 'facebook', 'm.facebook.com': 'facebook',
        'web.facebook.com': 'facebook', 'fb.watch': 'facebook',
        'instagram.com': 'instagram', 'www.instagram.com': 'instagram',
        'tiktok.com': 'tiktok', 'www.tiktok.com': 'tiktok', 'm.tiktok.com': 'tiktok',
        'vm.tiktok.com': 'tiktok', 'vt.tiktok.com': 'tiktok'
    };
    var SHARE_LABEL = { youtube: 'YouTube', vimeo: 'Vimeo', x: 'X', facebook: 'Facebook', instagram: 'Instagram', tiktok: 'TikTok' };
    var SHARE_PLACEMENTS = ['full', 'wide', 'left', 'right'];
    var FID = '(?:pfbid[A-Za-z0-9]{10,80}|\\d{5,25})';

    function shareFail(error, provider) { return { ok: false, error: error, provider: provider || '' }; }

    function shareRef(provider, ref) {
        provider = ({ yt: 'youtube', twitter: 'x' })[provider] || provider;
        var m, r = function (o) { o.ok = true; o.provider = provider; o.ref = ref; return o; };
        ref = String(ref);
        switch (provider) {
            case 'youtube':
                if (!(m = /^(shorts\/)?([A-Za-z0-9_-]{11})$/.exec(ref))) return null;
                return r({ id: m[2], kind: m[1] ? 'short' : 'video',
                    url: m[1] ? 'https://www.youtube.com/shorts/' + m[2] : 'https://www.youtube.com/watch?v=' + m[2] });
            case 'vimeo':
                if (!(m = /^(\d{6,12})(?:\/([0-9a-f]{8,20}))?$/.exec(ref))) return null;
                return r({ id: m[1], hash: m[2] || '', kind: 'video', url: 'https://vimeo.com/' + m[1] + (m[2] ? '/' + m[2] : '') });
            case 'x':
                if (!(m = /^([A-Za-z0-9_]{1,15})\/(\d{1,20})$/.exec(ref))) return null;
                return r({ user: m[1], id: m[2], kind: 'post', url: 'https://x.com/' + m[1] + '/status/' + m[2] });
            case 'facebook':
                if ((m = new RegExp('^post/([A-Za-z0-9.-]{1,80})/(' + FID + ')$').exec(ref))) return r({ kind: 'post', url: 'https://www.facebook.com/' + m[1] + '/posts/' + m[2] });
                if ((m = /^gpost\/([A-Za-z0-9.-]{1,80})\/(\d{5,25})$/.exec(ref))) return r({ kind: 'post', url: 'https://www.facebook.com/groups/' + m[1] + '/posts/' + m[2] });
                if ((m = new RegExp('^permalink/(' + FID + ')/(\\d{3,25})$').exec(ref))) return r({ kind: 'post', url: 'https://www.facebook.com/permalink.php?story_fbid=' + m[1] + '&id=' + m[2] });
                if ((m = /^video\/(\d{5,25})$/.exec(ref))) return r({ kind: 'video', url: 'https://www.facebook.com/watch/?v=' + m[1] });
                if ((m = /^reel\/(\d{5,25})$/.exec(ref))) return r({ kind: 'reel', url: 'https://www.facebook.com/reel/' + m[1] });
                if ((m = /^fbwatch\/([A-Za-z0-9_-]{5,20})$/.exec(ref))) return r({ kind: 'video', url: 'https://fb.watch/' + m[1] + '/' });
                return null;
            case 'instagram':
                if (!(m = /^(p|reel|tv)\/([A-Za-z0-9_-]{5,40})$/.exec(ref))) return null;
                return r({ kind: m[1], url: 'https://www.instagram.com/' + m[1] + '/' + m[2] + '/' });
            case 'tiktok':
                if (!(m = /^([A-Za-z0-9_.]{1,24})\/(\d{8,25})$/.exec(ref))) return null;
                return r({ user: m[1], id: m[2], kind: 'video', url: 'https://www.tiktok.com/@' + m[1] + '/video/' + m[2] });
        }
        return null;
    }

    /* PHP's parse_str keeps the LAST value of a repeated key; match it. */
    function qget(query, k) {
        try { var all = new URLSearchParams(query).getAll(k); return all.length ? all[all.length - 1] : ''; }
        catch (e) { return ''; }
    }

    function shareParse(url) {
        url = String(url == null ? '' : url).trim();
        if (url === '' || url.length > 2048) return shareFail('invalid');
        if (/[\x00-\x20\x7f\\"'<>`]/.test(url)) return shareFail('invalid');
        var m = /^(https?):\/\/([^\/?#]+)(\/[^?#]*)?(\?[^#]*)?(#.*)?$/i.exec(url);
        if (!m) return shareFail('invalid');
        var host = m[2].toLowerCase();
        if (host.indexOf('@') >= 0 || host.indexOf(':') >= 0 || host.indexOf('[') >= 0) return shareFail('invalid');
        var path = m[3] || '/';
        var query = m[4] ? m[4].slice(1) : '';
        var q = function (k) { return qget(query, k); };
        if (!Object.prototype.hasOwnProperty.call(SHARE_HOSTS, host)) return shareFail('unsupported');
        var provider = SHARE_HOSTS[host], p;
        var ok = function (ref) { return shareRef(provider, ref) || shareFail('unsupported', provider); };
        var no = function () { return shareFail('unsupported', provider); };
        switch (provider) {
            case 'youtube':
                if (host === 'youtu.be') return (p = /^\/([A-Za-z0-9_-]{11})\/?$/.exec(path)) ? ok(p[1]) : no();
                if (host === 'youtube-nocookie.com' || host === 'www.youtube-nocookie.com')
                    return (p = /^\/embed\/([A-Za-z0-9_-]{11})\/?$/.exec(path)) ? ok(p[1]) : no();
                if (path === '/watch' || path === '/watch/') return /^[A-Za-z0-9_-]{11}$/.test(q('v')) ? ok(q('v')) : no();
                if ((p = /^\/shorts\/([A-Za-z0-9_-]{11})\/?$/.exec(path))) return ok('shorts/' + p[1]);
                if ((p = /^\/(?:embed|live)\/([A-Za-z0-9_-]{11})\/?$/.exec(path))) return ok(p[1]);
                return no();
            case 'vimeo':
                if (host === 'player.vimeo.com') {
                    if (!(p = /^\/video\/(\d{6,12})\/?$/.exec(path))) return no();
                    var h = q('h');
                    return ok(p[1] + (h !== '' && /^[0-9a-f]{8,20}$/.test(h) ? '/' + h : ''));
                }
                if ((p = /^\/(\d{6,12})(?:\/([0-9a-f]{8,20}))?\/?$/.exec(path))) return ok(p[1] + (p[2] ? '/' + p[2] : ''));
                return no();
            case 'x':
                if ((p = /^\/([A-Za-z0-9_]{1,15})\/status(?:es)?\/(\d{1,20})(?:\/(?:photo|video)\/[1-4])?\/?$/.exec(path))) return ok(p[1] + '/' + p[2]);
                if ((p = /^\/i\/web\/status\/(\d{1,20})\/?$/.exec(path))) return ok('i/' + p[1]);
                return no();
            case 'facebook':
                if (host === 'fb.watch') return shareFail('short_link', provider);   // refused like other short links
                if (/^\/share\/(?:p|v|r)\/[A-Za-z0-9_-]{4,40}\/?$/.test(path)) return shareFail('short_link', provider);
                if ((p = /^\/groups\/([A-Za-z0-9.-]{1,80})\/posts\/(\d{5,25})\/?$/.exec(path))) return ok('gpost/' + p[1] + '/' + p[2]);
                if ((p = new RegExp('^/([A-Za-z0-9.-]{1,80})/posts/(' + FID + ')/?$').exec(path))) return ok('post/' + p[1] + '/' + p[2]);
                if ((p = /^\/[A-Za-z0-9.-]{1,80}\/videos\/(?:[A-Za-z0-9-]{1,120}\/)?(\d{5,25})\/?$/.exec(path))) return ok('video/' + p[1]);
                if (path === '/watch' || path === '/watch/' || path === '/video.php') return /^\d{5,25}$/.test(q('v')) ? ok('video/' + q('v')) : no();
                if ((p = /^\/reel\/(\d{5,25})\/?$/.exec(path))) return ok('reel/' + p[1]);
                if (path === '/permalink.php' || path === '/story.php') {
                    var sf = q('story_fbid'), id = q('id');
                    return new RegExp('^' + FID + '$').test(sf) && /^\d{3,25}$/.test(id) ? ok('permalink/' + sf + '/' + id) : no();
                }
                return no();
            case 'instagram':
                if ((p = /^\/(?:[A-Za-z0-9._]{1,30}\/)?(p|reels?|tv)\/([A-Za-z0-9_-]{5,40})\/?$/.exec(path)))
                    return ok((p[1] === 'reels' ? 'reel' : p[1]) + '/' + p[2]);
                return no();
            case 'tiktok':
                if (host === 'vm.tiktok.com' || host === 'vt.tiktok.com' || /^\/t\/[A-Za-z0-9]+\/?$/.test(path)) return shareFail('short_link', provider);
                if ((p = /^\/@([A-Za-z0-9_.]{1,24})\/video\/(\d{8,25})\/?$/.exec(path))) return ok(p[1] + '/' + p[2]);
                return no();
        }
        return shareFail('unsupported');
    }

    function shareMarker(provider, ref, placement) {
        var pl = SHARE_PLACEMENTS.indexOf(placement) > 0 ? ':' + placement : '';
        return '{{media:' + provider + ':' + ref + pl + '}}';
    }
    var MARKER_RE = /^\{\{\s*media\s*:\s*([a-z]+)\s*:\s*([^:}\s]+)\s*(?::\s*([a-z]+)\s*)?\}\}$/i;

    /* fix: the video id of a YouTube thumbnail picture address, or ''. Twin of sb_share_yt_thumb_id(). */
    function ytThumbId(src) {
        src = String(src == null ? '' : src).trim();
        if (src === '' || src.length > 2048 || /[\x00-\x20\x7f\\"'<>`]/.test(src)) return '';
        var m = /^https?:\/\/(?:i\.ytimg\.com|img\.youtube\.com)\/vi(?:_webp)?\/([A-Za-z0-9_-]{11})\/[A-Za-z0-9_-]{1,64}\.(?:jpe?g|webp|png)(?:\?[^#]*)?$/i.exec(src);
        return m ? m[1] : '';
    }

    /* A YouTube video (parsed, as shareParse returns it) in one address: a watch/shorts/youtu.be link or a thumbnail. */
    function ytFromUrl(u) {
        u = String(u || '').trim();
        if (!u) return null;
        var p = shareParse(u);
        if (p.ok && p.provider === 'youtube') return p;
        var id = ytThumbId(u);
        return id ? shareRef('youtube', id) : null;
    }

    /* fix: what was dragged or copied, read as ONE YouTube video, or null. Pure string work (no DOM),
       so tests/share_test.js can run it. Rules, in order:
       1. text/uri-list or text/plain holding one address: a YouTube video/thumbnail -> that video; any OTHER
          address (a Facebook post, a picture elsewhere) -> null, so the drop/paste goes on exactly as before.
       2. text/html only when it is essentially one link and/or one picture (a dragged thumbnail is
          <a href="…watch?v=ID"><img src="…i.ytimg.com/vi/ID/…"></a>): every YouTube id in it must be the
          same video, and there is no real text beyond a short title. An article that mentions YouTube is not. */
    function ytFromTransfer(get) {
        var first = function (t) {
            return String(t || '').split(/\r?\n/).map(function (l) { return l.trim(); })
                .filter(function (l) { return l !== '' && l.charAt(0) !== '#'; });
        };
        var lines = first(get('text/uri-list'));
        if (!lines.length) { var pt = String(get('text/plain') || '').trim(); if (/^https?:\/\/\S+$/i.test(pt)) lines = [pt]; }
        if (lines.length === 1) return ytFromUrl(lines[0]);
        if (lines.length > 1) return null;
        var html = String(get('text/html') || '');
        if (!html || html.length > 20000) return null;
        var refs = [], m, re = /\b(?:href|src)\s*=\s*("([^"]*)"|'([^']*)')/gi;
        while ((m = re.exec(html))) refs.push((m[2] != null ? m[2] : m[3]).replace(/&amp;/g, '&'));
        if (!refs.length || refs.length > 4) return null;
        var hit = null;
        for (var i = 0; i < refs.length; i++) {
            if (!/^https?:\/\//i.test(refs[i])) continue;   // a page-relative link (/watch?v=…) says nothing on its own
            var r = ytFromUrl(refs[i]);
            if (!r) return null;                        // a link or picture that is not this video
            if (hit && hit.id !== r.id) return null;    // two different videos
            if (!hit || (hit.kind !== 'short' && r.kind === 'short')) hit = r;
        }
        var text = html.replace(/<(script|style)[\s\S]*?<\/\1>/gi, '').replace(/<[^>]*>/g, ' ').replace(/&[a-z#0-9]+;/gi, ' ').replace(/\s+/g, ' ').trim();
        return hit && text.length <= 200 ? hit : null;
    }

    window.SBShare = { parse: shareParse, ref: shareRef, marker: shareMarker, ytThumb: ytThumbId, ytFromTransfer: ytFromTransfer };

    /* The embed card: an atom block node stored as <p>{{media:…}}</p>. The bundle exports no bare Node
       class, so it is derived from the Image node (its own name, attributes, parse and render; no image
       commands or input rules carried over). */
    function embedCard(props) {
        var node = props.node;
        var wrap = document.createElement('div');
        wrap.className = 'sb-ed-embed';
        wrap.contentEditable = 'false';

        function draw() {
            var a = node.attrs, d = shareRef(a.provider, a.ref);
            wrap.textContent = '';
            wrap.setAttribute('data-provider', a.provider);
            wrap.setAttribute('data-placement', a.placement || 'full');
            var head = document.createElement('div');
            head.className = 'sb-ed-embed-head';
            var name = document.createElement('strong');
            name.textContent = (SHARE_LABEL[a.provider] || a.provider) + (d && d.kind === 'post' ? ' post' : d && (d.kind === 'video' || d.kind === 'short' || d.kind === 'reel') ? ' video' : ' embed');
            head.appendChild(name);
            if (d) {
                var link = document.createElement('a');
                link.href = d.url; link.target = '_blank'; link.rel = 'noopener nofollow';
                link.textContent = d.url;
                head.appendChild(link);
            }
            wrap.appendChild(head);
            if (d && a.provider === 'youtube') {
                var img = document.createElement('img');
                img.className = 'sb-ed-embed-thumb';
                img.alt = '';
                img.src = 'https://i.ytimg.com/vi/' + d.id + '/mqdefault.jpg';
                wrap.appendChild(img);
            }
            var bar = document.createElement('div');
            bar.className = 'sb-ed-embed-bar';
            SHARE_PLACEMENTS.forEach(function (pl) {
                var b = document.createElement('button');
                b.type = 'button';
                b.textContent = pl.charAt(0).toUpperCase() + pl.slice(1);
                b.title = 'Placement: ' + pl;
                if ((a.placement || 'full') === pl) b.className = 'is-active';
                b.addEventListener('mousedown', function (e) { e.preventDefault(); });
                b.addEventListener('click', function () { commitImageAttrs(props, { placement: pl }); });
                bar.appendChild(b);
            });
            var rm = document.createElement('button');
            rm.type = 'button';
            rm.className = 'sb-ed-embed-remove';
            rm.textContent = 'Remove';
            rm.addEventListener('mousedown', function (e) { e.preventDefault(); });
            rm.addEventListener('click', function () {
                if (typeof props.getPos !== 'function') return;
                var pos = props.getPos(), view = props.editor.view;
                if (pos == null) return;
                view.dispatch(view.state.tr.delete(pos, pos + node.nodeSize));
            });
            bar.appendChild(rm);
            wrap.appendChild(bar);
            var code = document.createElement('code');
            code.className = 'sb-ed-embed-marker';
            code.textContent = shareMarker(a.provider, a.ref, a.placement);
            wrap.appendChild(code);
        }
        draw();
        return {
            dom: wrap,
            update: function (updated) {
                if (updated.type.name !== node.type.name) return false;
                node = updated;
                draw();
                return true;
            },
            selectNode: function () { wrap.classList.add('is-selected'); },
            deselectNode: function () { wrap.classList.remove('is-selected'); },
            stopEvent: function () { return true; },
            ignoreMutation: function () { return true; }
        };
    }

    /* ── Picture caption (Luminal ──────────────────
       A small, editable, removable <figcaption> line under a picture ("Source: X" for a picture copied from another
       site). The page has no figure box, so the editor hands back <img><figcaption> side by side and the server
       puts them back in one <figure> on save (lib/localize.php). */
    function buildCaptionExtension() {
        return T.Image.extend({
            name: 'sbCaption',
            group: 'block',
            inline: false,
            atom: false,
            draggable: false,
            selectable: false,
            content: 'inline*',
            marks: '_',
            addOptions: function () { return { HTMLAttributes: {} }; },
            addAttributes: function () { return {}; },
            parseHTML: function () { return [{ tag: 'figcaption' }]; },
            renderHTML: function () { return ['figcaption', {}, 0]; },
            addCommands: function () { return {}; },
            addInputRules: function () { return []; },
            addPasteRules: function () { return []; },
            addNodeView: null
        });
    }

    /* ── Pictures from other sites → this site's store (Luminal ──
       After a paste or drop, any picture whose address is on another site (and was not looked at before) is sent to
       the page's api.localizeImage(url) → {saved, url, label}. Saved: the src becomes the local copy, the original
       address goes in data-source-url, a "Source: X" caption is added under it, and an in-place note says
       "Image added to local store". Not saved: the picture keeps its address (data-source-url marks it as tried)
       and the note says so. The server does the same on save for anything this missed (idempotent). */
    var locBusy = {};
    function isRemoteImg(src) {
        if (!/^https?:\/\//i.test(src || '')) return false;
        if (/^https?:\/\/(?:i\.ytimg\.com|img\.youtube\.com)\//i.test(src)) return false;
        try { return new URL(src).host !== location.host; } catch (e) { return false; }
    }
    function imgNote(src, text, kind) {
        Array.prototype.forEach.call(document.querySelectorAll('.sb-ed-img'), function (w) {
            var im = w.querySelector('img'); if (!im || im.getAttribute('src') !== src) return;
            var n = w.querySelector('.sb-ed-img-note');
            if (!n) { n = document.createElement('span'); n.className = 'sb-ed-img-note'; n.setAttribute('role', 'status'); n.contentEditable = 'false'; w.appendChild(n); }
            n.textContent = text; n.className = 'sb-ed-img-note' + (kind === 'error' ? ' is-error' : '');
            clearTimeout(n._t); n._t = setTimeout(function () { if (n.parentNode) n.parentNode.removeChild(n); }, 8000);
        });
    }
    function localizeRemoteImages() {
        if (!state || typeof api.localizeImage !== 'function') return;
        var found = [];
        state.editor.state.doc.descendants(function (node) {
            if (node.type.name === 'image' && !node.attrs['data-source-url'] && isRemoteImg(node.attrs.src) && !locBusy[node.attrs.src]) found.push(node.attrs.src);
        });
        found.forEach(function (src) {
            locBusy[src] = true;
            setTimeout(function () { imgNote(src, 'Saving a local copy\u2026', 'ok'); }, 0);   // in place, on the picture
            Promise.resolve(api.localizeImage(src)).then(function (r) {
                r = r || {};
                var ed = state && state.editor; if (!ed) return;
                var tr = ed.state.tr, done = [];
                ed.state.doc.descendants(function (node, pos) {
                    if (node.type.name !== 'image' || node.attrs.src !== src || node.attrs['data-source-url']) return;
                    done.push(pos);
                    tr.setNodeMarkup(pos, null, Object.assign({}, node.attrs, { src: r.saved ? r.url : src, 'data-source-url': src }));
                });
                /* the caption, after each picture (positions from the end so earlier inserts don't shift later ones) */
                var capType = ed.schema.nodes.sbCaption;
                done.sort(function (a, b) { return b - a; }).forEach(function (pos) {
                    var n = tr.doc.nodeAt(pos); if (!n || !capType) return;
                    var after = pos + n.nodeSize, next = tr.doc.resolve(after).nodeAfter;
                    if (next && next.type === capType) return;
                    var label = String(r.label || '').trim() || (function () { try { return new URL(src).host; } catch (e) { return 'link'; } })();
                    var link = ed.schema.marks.link ? [ed.schema.marks.link.create({ href: src, target: '_blank', rel: 'noopener nofollow' })] : [];
                    tr.insert(after, capType.create(null, [ed.schema.text('Source: '), ed.schema.text(label, link)]));
                });
                if (done.length) ed.view.dispatch(tr);
                var now = r.saved ? r.url : src;
                setTimeout(function () {
                    if (r.saved) { imgNote(now, 'Image added to local store', 'ok'); note('Image added to local store', 'success'); }
                    else { imgNote(now, 'Couldn\u2019t save a local copy \u2014 still linked to the source', 'error'); note('Couldn\u2019t save a local copy \u2014 still linked to the source', 'error'); }
                }, 30);
            }).catch(function () {
                imgNote(src, 'Couldn\u2019t save a local copy \u2014 still linked to the source', 'error');
            }).then(function () { delete locBusy[src]; });
        });
    }

    function buildEmbedExtension() {
        return T.Image.extend({
            name: 'sbEmbed',
            group: 'block',
            inline: false,
            atom: true,
            selectable: true,
            draggable: true,
            addOptions: function () { return { HTMLAttributes: {} }; },
            addAttributes: function () {
                return {
                    provider: { default: null, rendered: false },
                    ref: { default: null, rendered: false },
                    placement: { default: 'full', rendered: false }
                };
            },
            parseHTML: function () {
                return [{
                    tag: 'p',
                    priority: 1000,
                    getAttrs: function (el) {
                        for (var i = 0; i < el.children.length; i++) if (el.children[i].tagName !== 'BR') return false;
                        var m = MARKER_RE.exec((el.textContent || '').trim());
                        if (!m) return false;
                        var prov = ({ yt: 'youtube', twitter: 'x' })[m[1].toLowerCase()] || m[1].toLowerCase();
                        if (!shareRef(prov, m[2])) return false;
                        var pl = (m[3] || 'full').toLowerCase();
                        return { provider: prov, ref: m[2], placement: SHARE_PLACEMENTS.indexOf(pl) >= 0 ? pl : 'full' };
                    }
                }];
            },
            renderHTML: function (props) {
                var a = props.node.attrs;
                return ['p', {}, shareMarker(a.provider, a.ref, a.placement)];
            },
            addCommands: function () { return {}; },
            addInputRules: function () { return []; },
            addPasteRules: function () { return []; },
            addNodeView: function () {
                return function (props) { return embedCard(props); };
            }
        });
    }

    /* Paste: a supported link alone on an EMPTY line becomes an embed card. A link pasted into text stays
       a normal link (default handling). Short links get an in-place message; the text is pasted as is. */
    function pasteShare(view, text) {
        if (!isUrl(text) || !view.state.selection.empty) return false;
        var $from = view.state.selection.$from;
        var block = $from.parent;
        if (block.type.name !== 'paragraph' || block.content.size !== 0 || $from.depth !== 1) return false;
        var p = shareParse(text);
        if (!p.ok) {
            if (p.error === 'short_link') {
                var msg = (SHARE_LABEL[p.provider] || 'This') + ' short links can’t be embedded without fetching them. '
                    + 'Open the link in your browser and paste the full address it lands on '
                    + (p.provider === 'tiktok' ? '(tiktok.com/@name/video/…).' : '(facebook.com/…/posts/… or /videos/…).');
                /* Stays until dismissed: two sentences of instructions outlive the usual 4-second note. */
                if (window.InPlace && typeof window.InPlace.say === 'function') {
                    var st = document.getElementById('bm2-status'); if (st) st.textContent = msg;
                    window.InPlace.say(null, msg, { kind: 'info', timeout: 0 });
                } else note(msg, 'info');
            }
            return false;
        }
        var type = view.state.schema.nodes.sbEmbed;
        if (!type) return false;
        var start = $from.before(), end = $from.after();
        var tr = view.state.tr.replaceWith(start, end, type.create({ provider: p.provider, ref: p.ref, placement: 'full' }));
        var after = start + 1;   // atom node size is 1
        if (after >= tr.doc.content.size || tr.doc.nodeAt(after) === null) tr = tr.insert(after, view.state.schema.nodes.paragraph.create());
        var Sel = view.state.selection.constructor;
        try { tr = tr.setSelection(Sel.near(tr.doc.resolve(after + 1))); } catch (e) { /* keep default selection */ }
        view.dispatch(tr.scrollIntoView());
        note((SHARE_LABEL[p.provider] || 'Link') + ' embed added. It shows as the real ' + (SHARE_LABEL[p.provider] || '') + ' player/post on the published page.', 'success');
        return true;
    }

    /* fix: put a YouTube embed card at a TOP-LEVEL block boundary (the server embeds only top-level
       paragraphs). `pos` is a doc position (drop point) or null (the caret). An empty top-level paragraph there
       is replaced; otherwise the card goes after the top-level block holding the position. */
    function insertShareCard(view, d, pos) {
        var schema = view.state.schema, type = schema.nodes.sbEmbed;
        if (!type || !d) return false;
        var doc = view.state.doc, tr = view.state.tr;
        if (pos == null) pos = view.state.selection.from;
        pos = Math.max(0, Math.min(pos, doc.content.size));
        var $p = doc.resolve(pos), start, node = type.create({ provider: 'youtube', ref: d.ref, placement: 'full' });
        if ($p.depth === 0) {
            start = pos;
            tr = tr.insert(start, node);
        } else {
            var top = $p.node(1);
            if (top.type.name === 'paragraph' && top.content.size === 0) {
                start = $p.before(1);
                tr = tr.replaceWith(start, $p.after(1), node);
            } else {
                start = $p.after(1);
                tr = tr.insert(start, node);
            }
        }
        var after = start + 1;   // atom node size is 1
        if (after >= tr.doc.content.size || tr.doc.nodeAt(after) === null) tr = tr.insert(after, schema.nodes.paragraph.create());
        var Sel = view.state.selection.constructor;
        try { tr = tr.setSelection(Sel.near(tr.doc.resolve(Math.min(after + 1, tr.doc.content.size)))); } catch (e) { /* keep default selection */ }
        view.dispatch(tr.scrollIntoView());
        view.focus();
        note('YouTube video added. It shows as the real YouTube player on the published page.', 'success');
        return true;
    }

    function transferGetter(dt) {
        return function (type) { try { return dt ? dt.getData(type) : ''; } catch (e) { return ''; } };
    }

    /* ── Toolbar ─────────────────────────────────────────────────── */
    var BUTTONS = [
        { cmd: 'bold',        label: 'B',  title: 'Bold  ⌘B',        tag: 'b' },
        { cmd: 'italic',      label: 'I',  title: 'Italic  ⌘I',      tag: 'i' },
        { cmd: 'underline',   label: 'U',  title: 'Underline  ⌘U',   tag: 'u' },
        { cmd: 'strike',      label: 'S',  title: 'Strikethrough' },
        { sep: true },
        { cmd: 'h2',          label: 'H2', title: 'Heading 2' },
        { cmd: 'h3',          label: 'H3', title: 'Heading 3' },
        { cmd: 'bulletList',  label: '• List',  title: 'Bullet list' },
        { cmd: 'orderedList', label: '1. List', title: 'Numbered list' },
        { cmd: 'blockquote',  label: '“ ”', title: 'Quote' },
        { cmd: 'code',        label: '<>', title: 'Inline code' },
        { cmd: 'codeBlock',   label: '{ }', title: 'Code block' },
        { sep: true },
        { cmd: 'link',        label: 'Link', title: 'Add / edit link  ⌘K' },
        { cmd: 'unlink',      label: 'Unlink', title: 'Remove link' },
        { cmd: 'image',       label: 'Image', title: 'Upload an image' },
        { cmd: 'hr',          label: '—', title: 'Divider' },
        { sep: true },
        { cmd: 'undo',        label: '↶', title: 'Undo  ⌘Z' },
        { cmd: 'redo',        label: '↷', title: 'Redo  ⇧⌘Z' }
    ];

    /* on phones every format button sits on ONE row, as an icon (the label stays for wide
       screens; aria-label + title name it). The least-used ones (see PHONE_MORE) wait behind one "More" icon that opens
       a second row in place. Icons: 24-unit SVG, stroke = the button's text colour. */
    var ICON = {
        bulletList: '<circle cx="5" cy="7" r="1.6" fill="currentColor" stroke="none"/><circle cx="5" cy="12" r="1.6" fill="currentColor" stroke="none"/><circle cx="5" cy="17" r="1.6" fill="currentColor" stroke="none"/><path d="M10 7h10M10 12h10M10 17h10"/>',
        orderedList: '<path d="M4 5.5l1.5-1V10M3.8 10h3.4M4 14.6c.6-.8 3-.9 3 .7 0 1.2-3 2-3 3.7h3.2M10 7h10M10 12h10M10 17h10"/>',
        blockquote: '<path d="M5 17c2.5-1 3.5-3 3.5-6V7H4.5v4.5h4M14.5 17c2.5-1 3.5-3 3.5-6V7h-4v4.5h4"/>',
        code: '<path d="M8.5 7L3.5 12l5 5M15.5 7l5 5-5 5"/>',
        codeBlock: '<path d="M9 4.5c-2 0-2.5 1-2.5 2.5v2.5c0 1.3-.8 2.5-2.5 2.5 1.7 0 2.5 1.2 2.5 2.5V17c0 1.5.5 2.5 2.5 2.5M15 4.5c2 0 2.5 1 2.5 2.5v2.5c0 1.3.8 2.5 2.5 2.5-1.7 0-2.5 1.2-2.5 2.5V17c0 1.5-.5 2.5-2.5 2.5"/>',
        link: '<path d="M10 14a4 4 0 005.7 0l3-3a4 4 0 00-5.7-5.7l-1.2 1.2M14 10a4 4 0 00-5.7 0l-3 3a4 4 0 005.7 5.7l1.2-1.2"/>',
        unlink: '<path d="M14.5 6.5l.8-.8a4 4 0 015.7 5.7l-.8.8M9.5 17.5l-.8.8a4 4 0 01-5.7-5.7l.8-.8M8 3v3M3 8h3M16 21v-3M21 16h-3"/>',
        image: '<rect x="3.5" y="5" width="17" height="14" rx="2"/><circle cx="9" cy="10" r="1.7"/><path d="M4 17l5-5 4 4 2.5-2.5L20 18"/>',
        hr: '<path d="M3 12h18M7 7h10M7 17h10" stroke-dasharray="0"/>',
        undo: '<path d="M9 7L4.5 11.5 9 16M5 11.5h9a5.5 5.5 0 010 11"/>',
        redo: '<path d="M15 7l4.5 4.5L15 16M19 11.5h-9a5.5 5.5 0 000 11"/>',
        more: '<circle cx="5.5" cy="12" r="1.8" fill="currentColor" stroke="none"/><circle cx="12" cy="12" r="1.8" fill="currentColor" stroke="none"/><circle cx="18.5" cy="12" r="1.8" fill="currentColor" stroke="none"/>'
    };
    /* the second row on phones: kept off the first so the eight everyday tools fit 360px at >= 28px each */
    var PHONE_MORE = { underline: 1, strike: 1, h3: 1, blockquote: 1, code: 1, codeBlock: 1, unlink: 1, hr: 1, redo: 1 };
    function svgIcon(name) {
        return '<svg class="sb-i" viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">' + ICON[name] + '</svg>';
    }

    function runCmd(cmd) {
        var e = state.editor, c = e.chain().focus();
        switch (cmd) {
            case 'bold': return c.toggleBold().run();
            case 'italic': return c.toggleItalic().run();
            case 'underline': return c.toggleUnderline().run();
            case 'strike': return c.toggleStrike().run();
            case 'h2': return c.toggleHeading({ level: 2 }).run();
            case 'h3': return c.toggleHeading({ level: 3 }).run();
            case 'bulletList': return c.toggleBulletList().run();
            case 'orderedList': return c.toggleOrderedList().run();
            case 'blockquote': return c.toggleBlockquote().run();
            case 'code': return c.toggleCode().run();
            case 'codeBlock': return c.toggleCodeBlock().run();
            case 'hr': return c.setHorizontalRule().run();
            case 'undo': return c.undo().run();
            case 'redo': return c.redo().run();
            case 'unlink': return c.unsetLink().run();
            case 'link': return promptLink();
            case 'image': return pickImage();
        }
    }

    /* Luminal: an in-place field beside the toolbar's link button instead of window.prompt (no popups). */
    function promptLink() {
        var e = state.editor;
        var prev = e.getAttributes('link').href || '';
        var sel = { from: e.state.selection.from, to: e.state.selection.to };
        var anchor = state.toolbar && state.toolbar.querySelector('[data-cmd="link"]');
        if (!window.InPlace || !anchor) { note('The link field could not open. Reload the page.', 'error'); return; }
        window.InPlace.input(anchor, 'Link address (blank removes the link)', { value: prev, required: false, placeholder: 'https://…', ok: 'Set link' })
            .then(function (url) {
                if (url === null) return;
                url = String(url).trim();
                var c = e.chain().focus().setTextSelection(sel);
                if (url === '') { c.unsetLink().run(); return; }
                if (!/^(https?:|mailto:|\/|#)/i.test(url)) url = 'https://' + url;
                c.extendMarkRange('link').setLink({ href: url }).run();
            });
    }

    function pickImage() {
        var inp = document.createElement('input');
        inp.type = 'file'; inp.accept = 'image/*';
        inp.addEventListener('change', function () {
            var f = inp.files && inp.files[0];
            if (f) insertUploadedImage(f);
        });
        inp.click();
    }

    function buildToolbar() {
        var bar = document.createElement('div');
        bar.className = 'sb-ed-toolbar';
        /* the buttons sit in a row of their own (display: contents on wide screens, so nothing moves there;
           one sideways-scrolling row on phones) with "Done" pinned at its end (phones, while writing). */
        var row = document.createElement('div');
        row.className = 'sb-ed-tb-row';
        bar.appendChild(row);
        BUTTONS.forEach(function (b) {
            if (b.sep) {
                var s = document.createElement('span');
                s.className = 'sb-ed-sep';
                row.appendChild(s);
                return;
            }
            var btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'sb-ed-btn';
            btn.dataset.cmd = b.cmd;
            btn.title = b.title;
            btn.setAttribute('aria-label', b.title.replace(/\s+[⌘⇧].*$/, ''));   // "• List" / "↶" say what they do
            if (PHONE_MORE[b.cmd]) btn.setAttribute('data-more', '1');           // phones: the "More" row
            if (ICON[b.cmd]) {
                /* the text label for wide screens, the icon for phones (CSS shows one) */
                var lab = document.createElement('span'); lab.className = 'sb-l'; lab.textContent = b.label;
                btn.appendChild(lab); btn.insertAdjacentHTML('beforeend', svgIcon(b.cmd));
            } else if (b.tag) { var t = document.createElement(b.tag); t.textContent = b.label; btn.appendChild(t); }
            else btn.textContent = b.label;
            btn.addEventListener('mousedown', function (ev) { ev.preventDefault(); }); // keep selection
            btn.addEventListener('click', function () { runCmd(b.cmd); });
            row.appendChild(btn);
        });
        /* "More" (phones only): the least-used tools as a second row, in place */
        var more = document.createElement('button');
        more.type = 'button';
        more.className = 'sb-ed-btn sb-ed-more';
        more.title = 'More formatting';
        more.setAttribute('aria-label', 'More formatting');
        more.setAttribute('aria-expanded', 'false');
        more.insertAdjacentHTML('beforeend', svgIcon('more'));   // a static icon, inserted (never assigned as HTML)
        more.addEventListener('mousedown', function (ev) { ev.preventDefault(); });
        more.addEventListener('click', function () {
            var open = !bar.classList.contains('sb-more-open');
            bar.classList.toggle('sb-more-open', open);
            more.setAttribute('aria-expanded', open ? 'true' : 'false');
            mobSync(true);   // the docked bar is taller or shorter now
        });
        row.appendChild(more);
        var brk = document.createElement('span');
        brk.className = 'sb-ed-break';
        brk.setAttribute('aria-hidden', 'true');
        row.appendChild(brk);
        var done = document.createElement('button');
        done.type = 'button';
        done.className = 'sb-ed-done';
        done.textContent = 'Done';
        done.title = 'Close the keyboard and show the title and settings again';
        done.addEventListener('mousedown', function (ev) { ev.preventDefault(); });
        done.addEventListener('click', function () { mobDone(); });
        bar.appendChild(done);
        return bar;
    }

    /* ── writing on a phone ─────────────────────
       "Smaller, tinier controls, and the keyboard must not block the editing area." Borrowed from Substack /
       WordPress / Quora mobile: while the body has the focus on a phone, the page chrome (Blog header, title,
       address, excerpt, side settings) steps aside; the action bar (Save / Publish) sits at the top of what is
       visible and the format bar is docked just above the keyboard; the caret line is kept between the two.
       Geometry comes from window.visualViewport only (Android shrinks the layout viewport, iOS does not: both
       end up at the same numbers). Nothing here runs on wider screens, and no form field is added or removed:
       the page only toggles a class on <html> (sb-ed-writing) and two CSS variables. */
    var MOB_MQ = '(max-width: 720px)';
    var mob = { on: false, timer: 0, raf: 0, patched: [], bound: false };
    function isPhone() { return !!(window.matchMedia && window.matchMedia(MOB_MQ).matches); }
    function vvBox() {
        var v = window.visualViewport;
        return v ? { top: v.offsetTop || 0, h: v.height } : { top: 0, h: window.innerHeight };
    }
    function topBar() { return document.getElementById('bm2-actbar'); }   // Luminal: the editor's Save / Publish bar
    function mobPlace() {
        if (!mob.on || !state) return;
        var b = vvBox(), st = document.documentElement.style;
        st.setProperty('--sb-vv-top', Math.round(b.top) + 'px');
        st.setProperty('--sb-vv-h', Math.round(b.h) + 'px');
        st.setProperty('--sb-tb-h', Math.ceil(state.toolbar.getBoundingClientRect().height) + 'px');
    }
    /* The caret line stays between the top bar and the docked format bar (8px clear of each). */
    function mobCaret() {
        if (!mob.on || !state) return;
        var view = state.editor.view, c;
        if (!view.hasFocus()) return;
        try { c = view.coordsAtPos(view.state.selection.head); } catch (e) { return; }
        var b = vvBox(), bar = topBar();
        var top = b.top + (bar ? bar.getBoundingClientRect().height : 0) + 8;
        var bottom = b.top + b.h - state.toolbar.getBoundingClientRect().height - 8;
        if (c.bottom > bottom) window.scrollBy(0, Math.ceil(c.bottom - bottom));
        else if (c.top < top) window.scrollBy(0, Math.floor(c.top - top));
    }
    function mobSync(caret) {
        if (!mob.on) return;
        if (mob.raf) cancelAnimationFrame(mob.raf);
        mob.raf = requestAnimationFrame(function () { mob.raf = 0; mobPlace(); if (caret) mobCaret(); });
    }
    /* A blur / backdrop-filter / transform on an ancestor (the admin's frosted .content-area) makes position: fixed
       follow that box instead of the screen: lift those while docked, put them back after. */
    var CLIP_PROPS = ['backdropFilter', 'webkitBackdropFilter', 'transform', 'filter', 'perspective', 'contain'];
    function unclip() {
        for (var e = state.toolbar.parentElement; e && e !== document.body && e !== document.documentElement; e = e.parentElement) {
            var cs = getComputedStyle(e);
            CLIP_PROPS.forEach(function (p) {
                var v = cs[p];
                if (v && v !== 'none' && v !== 'normal') { mob.patched.push([e, p, e.style[p]]); e.style[p] = 'none'; }
            });
        }
    }
    function reclip() {
        mob.patched.forEach(function (x) { x[0].style[x[1]] = x[2]; });
        mob.patched = [];
    }
    function setWriting(on) {
        if (!state || on === mob.on) return;
        var anchor = state.mountEl.getBoundingClientRect().top;
        mob.on = on;
        if (on) unclip(); else reclip();
        document.documentElement.classList.toggle('sb-ed-writing', on);
        mobPlace();
        /* keep the text where the eye is: the fields above it collapsed (or came back) */
        var moved = state.mountEl.getBoundingClientRect().top - anchor;
        if (moved) window.scrollBy(0, Math.round(moved));
        if (on) mobSync(true);
    }
    function mobFocusIn() {
        clearTimeout(mob.timer);
        if (isPhone()) setWriting(true);
    }
    function mobFocusOut() {
        clearTimeout(mob.timer);
        mob.timer = setTimeout(function () {
            if (!state) return;
            var a = document.activeElement;
            if (a && (state.mountEl.contains(a) || state.toolbar.contains(a))) return;   // still writing (or the link field)
            setWriting(false);
        }, 150);
    }
    function mobDone() {
        if (!state) return;
        clearTimeout(mob.timer);
        try { state.editor.commands.blur(); } catch (e) { /* already blurred */ }
        var a = document.activeElement; if (a && a.blur && state.mountEl.contains(a)) a.blur();
        setWriting(false);
    }
    function onVvResize() { mobSync(true); }
    function onVvScroll() { mobSync(false); }
    function onMq() { if (!isPhone()) setWriting(false); }
    /* iPhones do not move the focus to a tapped button, so the body keeps it: a press on the top bar (All posts,
       Preview, View) ends writing first; Save and Publish keep the keyboard up. Hiding the editor ends it too. */
    function onBarPress(e) {
        if (!mob.on || !state) return;
        var bar = topBar(), t = e.target;
        if (!bar || !t || !t.closest || !bar.contains(t)) return;
        if (t.closest('#bm2-save, #bm2-publish, .ipui-ask, .ipui-in, .ipui-msg')) return;
        mobDone();
    }
    function onHidden() {
        if (mob.on && state && !state.mountEl.getClientRects().length) setWriting(false);
    }
    function mobBind() {
        state.mountEl.addEventListener('focusin', mobFocusIn);
        state.mountEl.addEventListener('focusout', mobFocusOut);
        state.toolbar.addEventListener('focusin', mobFocusIn);
        state.toolbar.addEventListener('focusout', mobFocusOut);
        if (mob.bound) return;
        mob.bound = true;
        document.addEventListener('click', onBarPress, true);
        var form = state.mountEl.closest('form');
        if (form && window.MutationObserver) new MutationObserver(onHidden).observe(form, { attributes: true, attributeFilter: ['hidden'] });
        window.addEventListener('hashchange', function () { setTimeout(onHidden, 0); });
        var v = window.visualViewport;
        if (v) { v.addEventListener('resize', onVvResize); v.addEventListener('scroll', onVvScroll); }
        window.addEventListener('resize', onVvResize);
        if (window.matchMedia) {
            var mq = window.matchMedia(MOB_MQ);
            if (mq.addEventListener) mq.addEventListener('change', onMq); else if (mq.addListener) mq.addListener(onMq);
        }
        /* Chromium (Android): the keyboard shrinks the page itself, not only the visible part. This page only. */
        var meta = document.querySelector('meta[name="viewport"]');
        if (isPhone() && meta && !/interactive-widget/.test(meta.content)) meta.content = meta.content + ', interactive-widget=resizes-content';
    }

    function syncToolbar() {
        if (!state) return;
        var e = state.editor;
        var active = {
            bold: e.isActive('bold'), italic: e.isActive('italic'),
            underline: e.isActive('underline'), strike: e.isActive('strike'),
            h2: e.isActive('heading', { level: 2 }), h3: e.isActive('heading', { level: 3 }),
            bulletList: e.isActive('bulletList'), orderedList: e.isActive('orderedList'),
            blockquote: e.isActive('blockquote'), code: e.isActive('code'),
            codeBlock: e.isActive('codeBlock'), link: e.isActive('link')
        };
        state.toolbar.querySelectorAll('.sb-ed-btn').forEach(function (btn) {
            var c = btn.dataset.cmd;
            btn.classList.toggle('is-active', !!active[c]);
            if (c === 'undo') btn.disabled = !e.can().undo();
            if (c === 'redo') btn.disabled = !e.can().redo();
        });
    }

    function syncFooter() {
        if (!state) return;
        var cc = state.editor.storage.characterCount;
        var words = cc ? cc.words() : 0;
        var mins = Math.max(1, Math.round(words / WPM));
        state.footer.textContent = words.toLocaleString() + (words === 1 ? ' word' : ' words')
            + '  ·  ~' + mins + ' min read';
    }

    /* Push the current doc into the hidden textarea. `silent` skips the
       bubbling input event (used once on mount so the baseline is clean). */
    function syncMirror(silent) {
        if (!state) return;
        state.mirror.value = state.editor.getHTML();
        if (!silent) state.mirror.dispatchEvent(new Event('input', { bubbles: true }));
    }

    /* ── Public API ──────────────────────────────────────────────── */
    var api = window.SBBlogEditor = {
        isMounted: function () { return !!state; },

        mount: function (mountSel, mirrorSel) {
            if (!T || !T.Editor) { console.warn('SBBlogEditor: TipTap bundle not loaded'); return; }
            this.destroy();
            var mountEl = document.querySelector(mountSel);
            var mirror = document.querySelector(mirrorSel);
            if (!mountEl || !mirror) return;

            var toolbar = buildToolbar();
            mountEl.parentNode.insertBefore(toolbar, mountEl);

            var footer = document.createElement('div');
            footer.className = 'sb-ed-footer';
            mountEl.parentNode.insertBefore(footer, mountEl.nextSibling);

            var editor = new T.Editor({
                element: mountEl,
                content: mirror.value || '<p></p>',
                extensions: [
                    T.StarterKit.configure({
                        heading: { levels: [2, 3, 4] },
                        codeBlock: { HTMLAttributes: { spellcheck: 'false' } },
                        link: {
                            openOnClick: false,
                            autolink: true,
                            HTMLAttributes: { rel: 'noopener nofollow', target: '_blank' }
                        }
                    }),
                    buildImageExtension(),
                    buildEmbedExtension(),   // share embeds
                    buildCaptionExtension(), // picture captions
                    T.Placeholder.configure({ placeholder: 'Write your post…' }),
                    T.CharacterCount.configure(),
                    T.Typography
                ],
                editorProps: {
                    attributes: { class: 'sb-ed-surface', spellcheck: 'true' },
                    transformPastedHTML: cleanPastedHtml,
                    handlePaste: function (view, event) {
                        setTimeout(localizeRemoteImages, 0);   // pictures from other sites → local store
                        /* fix: a copied YouTube thumbnail picture (or a copied thumbnail address) is the video.
                           A plain YouTube link keeps the old rule below (embed on an empty line, a link inside text). */
                        var yGet = transferGetter(event.clipboardData);
                        var yText = String(yGet('text/plain') || '').trim();
                        var yt = (yText === '' || ytThumbId(yText)) ? ytFromTransfer(yGet) : null;
                        if (yt && insertShareCard(view, yt, null)) { event.preventDefault(); return true; }
                        var imgs = imageFilesFrom(event.clipboardData && event.clipboardData.files);
                        if (imgs.length) { imgs.forEach(function (f) { insertUploadedImage(f); }); return true; }
                        var text = event.clipboardData && event.clipboardData.getData('text/plain');
                        if (text && pasteShare(view, text)) return true;   //
                        if (text && isUrl(text) && !view.state.selection.empty) {
                            state.editor.chain().focus().extendMarkRange('link')
                                .setLink({ href: text.trim() }).run();
                            return true;
                        }
                        return false;
                    },
                    handleDrop: function (view, event, slice, moved) {
                        if (!moved) setTimeout(localizeRemoteImages, 0);   //
                        /* fix: a video dragged in from YouTube (its link or its thumbnail picture) becomes the
                           YouTube embed card. Moving something already in the post is left alone. */
                        if (!moved && !view.dragging) {
                            var yt = ytFromTransfer(transferGetter(event.dataTransfer));
                            if (yt) {
                                var at = view.posAtCoords({ left: event.clientX, top: event.clientY });
                                event.preventDefault();
                                if (insertShareCard(view, yt, at ? at.pos : null)) return true;
                            }
                        }
                        var imgs = imageFilesFrom(event.dataTransfer && event.dataTransfer.files);
                        if (!imgs.length) return false;
                        event.preventDefault();
                        var coords = view.posAtCoords({ left: event.clientX, top: event.clientY });
                        var at = coords ? coords.pos : null;
                        imgs.forEach(function (f) { insertUploadedImage(f, at); });
                        return true;
                    }
                },
                onUpdate: function () { syncMirror(false); syncFooter(); },
                onSelectionUpdate: syncToolbar,
                onTransaction: function () { syncToolbar(); if (mob.on) mobSync(true); }   // caret stays in view
            });

            state = { editor: editor, mirror: mirror, toolbar: toolbar, footer: footer, mountEl: mountEl };
            mobBind();   //

            // ⌘K / Ctrl+K → link prompt (StarterKit has no default for this).
            mountEl.addEventListener('keydown', function (ev) {
                if ((ev.metaKey || ev.ctrlKey) && !ev.altKey && (ev.key === 'k' || ev.key === 'K')) {
                    ev.preventDefault();
                    promptLink();
                }
            });

            syncMirror(true);   // baseline-clean write, no input event
            syncToolbar();
            syncFooter();
        },

        destroy: function () {
            if (!state) return;
            setWriting(false);   // the page chrome comes back with the editor gone
            clearTimeout(mob.timer);
            try { state.editor.destroy(); } catch (e) { /* already gone */ }
            if (state.toolbar && state.toolbar.parentNode) state.toolbar.parentNode.removeChild(state.toolbar);
            if (state.footer && state.footer.parentNode) state.footer.parentNode.removeChild(state.footer);
            state = null;
        },

        getHTML: function () { return state ? state.editor.getHTML() : null; },
        /* Luminal the featured image's address (editor-only badge + border); onUseFeatured(src) is set by the page */
        onUseFeatured: null,
        onReplaceFeatured: null,   // Luminal "Replace?" on the featured picture (the page opens its chooser)
        onRemoveFeatured: null,    // Luminal "Remove" (the page empties the field + sets the "removed" flag)
        /* Luminal set by the page: url → Promise<{saved, url, label, error}> (the server copies the picture) */
        localizeImage: null,
        localizeNow: function () { localizeRemoteImages(); },
        /* Luminal the server changed the body on save (pictures copied here): show its version, quietly */
        setHTML: function (html) {
            if (!state) return;
            state.editor.commands.setContent(html || '<p></p>', { emitUpdate: false });
            syncMirror(true);
        },
        setFeatured: function (src) {
            featuredSrc = String(src || '');
            Array.prototype.forEach.call(document.querySelectorAll('.sb-ed-img'), function (w) {
                var im = w.querySelector('img'); markFeatured(w, im ? im.getAttribute('src') || '' : '');
            });
        },
        focus: function () { if (state) state.editor.commands.focus(); }
    };
})();

/* ── r3: the Blog page on phones ───────────────────────────────────────────────────────────────
   "Smaller buttons and icons for functions so that they fit on one line; no helper-text clutter; the post list and its
   sort tools belong to a list panel, not the editor; Publish at defaults to Now; the Publishing, Organise and Search &
   sharing sections collapsed." This file is loaded by the Blog page only, so the page's phone pieces live here (CSS in
   blog-admin.css does the drawing; icons are CSS masks). Everything waits for a phone-width screen (≤ 720px), except the
   side-section Show/Hide headers, which wide screens get too. No form field is added, removed or renamed: Save still sends what collect()
   reads, by id. One value can differ: see the Publish-at note below. */
(function () {
    'use strict';
    if (typeof document === 'undefined' || typeof document.getElementById !== 'function' || typeof window === 'undefined' || typeof window.matchMedia !== 'function') return;
    var app = document.getElementById('bm2-app');
    if (!app) return;
    var mq = window.matchMedia('(max-width: 720px)');
    var $ = function (s) { return document.querySelector(s); };
    var done = false;

    /* names for the icon-only controls (tooltips + screen readers) */
    var NAMES = { '#bm2-back': 'All posts', '#bm2-view': 'View the post', '#bm2-pv-toggle': 'Preview' };
    function name(el, text) { if (el && !el.hasAttribute('aria-label')) { el.setAttribute('aria-label', text); if (!el.title) el.title = text; } }

    /* the list panel: Show / Sort / List-Grid wait behind one "Sort & filter" icon (a second row, in place) */
    function listTools() {
        var bar = $('#bm2-list-view .bm2-bar'), search = $('#bm2-filter');
        if (!bar || !search || bar.querySelector('.bm2-tools-btn')) return;
        var b = document.createElement('button');
        b.type = 'button';
        b.className = 'bm2-btn bm2-tools-btn';
        b.setAttribute('aria-expanded', 'false');
        b.setAttribute('aria-label', 'Sort and filter');
        b.title = 'Sort and filter';
        b.addEventListener('click', function () {
            var open = !bar.classList.contains('is-tools-open');
            bar.classList.toggle('is-tools-open', open);
            b.setAttribute('aria-expanded', open ? 'true' : 'false');
        });
        search.parentNode.insertBefore(b, search.nextSibling);
        search.setAttribute('placeholder', 'Search posts');
    }

    /* the editor's side sections: Publishing, Organise and Search & sharing fold to one tappable line each, which says
       what is set (brings the values forward). Phones: they start folded every time a post opens (Picture stays open).
       Wide screens: the same header toggle; open by default as before, and each
       section's choice is remembered on this browser (localStorage bm2-fold:<name>). */
    var FOLD = { 'Publishing': summaryPublishing, 'Organise': summaryOrganise, 'Search & sharing': summarySeo };
    var folds = [];
    function optText(sel) { var s = $(sel); return s && s.selectedIndex >= 0 ? s.options[s.selectedIndex].text : ''; }
    function summaryPublishing() {
        var st = $('#bm2-f-status').value, parts = [optText('#bm2-f-status')];
        if (st === 'scheduled') { var v = $('#bm2-f-publish-at').value; parts.push(v ? v.replace('T', ' ') : 'no time yet'); }
        if ($('#bm2-f-tier').value !== 'open') parts.push('Members');
        if ($('#bm2-f-comments').value) parts.push('Comments ' + optText('#bm2-f-comments').split(' ')[0].toLowerCase());
        return parts.join(', ');
    }
    function summaryOrganise() {
        var parts = [], c = $('#bm2-f-category').value.trim(), t = $('#bm2-f-tags').value.split(',').filter(function (x) { return x.trim() !== ''; }).length;
        parts.push(c || 'No category');
        if (t) parts.push(t + (t === 1 ? ' tag' : ' tags'));
        if ($('#bm2-f-series').value) parts.push('in a series');
        return parts.join(', ');
    }
    function summarySeo() {
        var set = ['#bm2-f-seo-title', '#bm2-f-seo-desc', '#bm2-f-seo-og', '#bm2-f-seo-canon'].filter(function (s) { return $(s).value.trim() !== ''; }).length;
        return set ? set + ' of 4 set' : 'Uses the post’s own title and picture';
    }
    function foldInit() {
        Array.prototype.forEach.call(document.querySelectorAll('#bm2-editor .bm2-side > fieldset.bm2-box'), function (fs) {
            var lg = fs.querySelector('legend'); if (!lg || fs.dataset.fold) return;
            var label = lg.textContent.trim(), fn = FOLD[label]; if (!fn) return;
            fs.dataset.fold = '1';
            var b = document.createElement('button');
            b.type = 'button';
            b.className = 'bm2-fold-btn';
            b.setAttribute('aria-expanded', 'false');
            var t = document.createElement('span'); t.className = 'bm2-fold-t'; t.textContent = label;
            var s = document.createElement('span'); s.className = 'bm2-fold-s';
            b.appendChild(t); b.appendChild(s);
            lg.textContent = ''; lg.appendChild(b);
            b.addEventListener('click', function () {
                var open = !fs.classList.contains('is-open');
                setFold(fs, open);
                if (!mq.matches) store(label, open);
            });
            fs.addEventListener('input', refresh); fs.addEventListener('change', refresh);
            folds.push({ fs: fs, btn: b, sum: s, fn: fn, label: label });
        });
        refresh();
    }
    function setFold(fs, open) {
        fs.classList.toggle('is-open', open);
        fs.classList.add('bm2-fold');
        var b = fs.querySelector('.bm2-fold-btn'); if (b) b.setAttribute('aria-expanded', open ? 'true' : 'false');
    }
    function store(label, open) { try { window.localStorage.setItem('bm2-fold:' + label, open ? 'open' : 'closed'); } catch (e) { /* private mode: not remembered */ } }
    function stored(label) { try { return window.localStorage.getItem('bm2-fold:' + label) !== 'closed'; } catch (e) { return true; } }
    function refresh() { folds.forEach(function (f) { try { f.sum.textContent = f.fn(); } catch (e) { f.sum.textContent = ''; } }); }

    /* Publish at defaults to Now. Today the field is empty until the author types a time, and a Scheduled
       post with no time is refused by the server. Now: choosing Scheduled with an empty field fills in the current time
       (the author can change it); switching back to Draft or Published while that filled-in time is untouched empties
       the field again, so a draft or published save sends exactly what it sends today (publish_at ''). A Scheduled save
       with the time left at Now goes live at once (a scheduled post whose time has passed counts as published): the
       line under the field says so. */
    var filled = '';
    function localNow() {
        var d = new Date(), p = function (n) { return (n < 10 ? '0' : '') + n; };
        return d.getFullYear() + '-' + p(d.getMonth() + 1) + '-' + p(d.getDate()) + 'T' + p(d.getHours()) + ':' + p(d.getMinutes());
    }
    function nowNote() {
        var at = $('#bm2-f-publish-at'), wrap = $('#bm2-when-wrap'); if (!at || !wrap) return;
        var n = wrap.querySelector('.bm2-now-note');
        var show = mq.matches && $('#bm2-f-status').value === 'scheduled' && at.value !== '' && new Date(at.value) <= new Date(Date.now() + 60000);
        if (show && !n) { n = document.createElement('span'); n.className = 'bm2-now-note'; n.setAttribute('role', 'status'); wrap.appendChild(n); }
        if (n) { n.textContent = show ? 'Now: it goes live when you save. Pick a later time to schedule it.' : ''; n.hidden = !show; }
    }
    function onStatus() {
        if (!mq.matches) return;
        var st = $('#bm2-f-status').value, at = $('#bm2-f-publish-at');
        if (st === 'scheduled' && at.value === '') { at.value = localNow(); filled = at.value; }
        else if (st !== 'scheduled' && filled !== '' && at.value === filled) { at.value = ''; filled = ''; }
        nowNote(); refresh();
    }

    function onEditorShown() {
        var ed = $('#bm2-editor'); if (!ed || ed.hidden) return;
        filled = '';
        folds.forEach(function (f) { setFold(f.fs, mq.matches ? false : stored(f.label)); });
        nowNote(); refresh();
    }

    var foldsDone = false;
    function initFolds() {
        if (foldsDone) return;
        foldsDone = true;
        foldInit();
        var ed = $('#bm2-editor');
        if (ed && window.MutationObserver) {
            new MutationObserver(function () { setTimeout(onEditorShown, 0); }).observe(ed, { attributes: true, attributeFilter: ['hidden'] });
            var sv = $('#bm2-save'); if (sv) new MutationObserver(function () { refresh(); }).observe(sv, { childList: true, characterData: true, subtree: true });
        }
        onEditorShown();
    }
    function onWidth() {
        /* crossing 720px: phones fold everything, wide screens go back to the remembered choices */
        folds.forEach(function (f) { setFold(f.fs, mq.matches ? false : stored(f.label)); });
        init();
    }

    function init() {
        if (done || !mq.matches) return;
        done = true;
        Object.keys(NAMES).forEach(function (s) { name($(s), NAMES[s]); });
        Array.prototype.forEach.call(document.querySelectorAll('.bm2-tabs [role=tab]'), function (t) { name(t, t.textContent.trim()); });
        name($('#bm2-new'), 'New post');
        listTools();
        var st = $('#bm2-f-status'), at = $('#bm2-f-publish-at');
        if (st) st.addEventListener('change', onStatus);
        if (at) at.addEventListener('input', function () { if (at.value !== filled) filled = ''; nowNote(); });
        nowNote();
    }
    if (mq.addEventListener) mq.addEventListener('change', onWidth); else if (mq.addListener) mq.addListener(onWidth);
    initFolds();
    init();
})();
