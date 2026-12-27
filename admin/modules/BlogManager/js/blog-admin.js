/*
 * Luminal CMS — Blog (BlogManager 2.0) admin
 * File: /admin/modules/BlogManager/js/blog-admin.js
 *
 * Developed for & licensed to Brightborn Group for Luminal CMS by Tim Morgan & Morphient AI
 *
 * The Posts / Series / Authors / Import & Export / Settings tabs, after the original siteblog-admin.js, rebuilt
 * lean for Phase 1. No browser popups: every button uses InPlace.busy ("Processing…"), questions are
 * InPlace.ask beside the button, results and errors are InPlace.say right after the control.
 * Every write is a POST to blog_api.php with X-CSRF-Token.
 * fix: the post editor's Preview pane (iframe of the post's page, refreshed on each save).
 * UI: the sticky header's rack (counters + red badges) refreshed from the 'status' read after
 * every change; "Posts" anywhere lands on the posts list (closing the editor, unsaved changes asked in place);
 * List | Grid cards and sort tools (remembered per user in localStorage; first visit = newest first); Save draft /
 * Publish buttons; the first picture as featured image shown after save; autosave of drafts (Settings, default off).
 */
(function () {
  'use strict';
  var BOOT = window.SB_BOOT || {};
  var IP = window.InPlace;
  var $ = function (s, r) { return (r || document).querySelector(s); };
  var $$ = function (s, r) { return Array.prototype.slice.call((r || document).querySelectorAll(s)); };
  var esc = function (s) { var d = document.createElement('div'); d.textContent = String(s == null ? '' : s); return d.innerHTML; };

  var state = { posts: [], series: [], authors: [], config: {}, editing: null, baseline: '', bodyBaseline: '', legacy: false,
    storedStatus: 'draft', featCleared: false, useFirst: false, post: null };

  /* per-user preferences (this browser), keyed by site user so two editors on one machine keep their own. */
  var PREF = 'bm2.' + (BOOT.user || 'u') + '.';
  function pref(k, d) { try { var v = window.localStorage.getItem(PREF + k); return v === null ? d : v; } catch (e) { return d; } }
  function setPref(k, v) { try { window.localStorage.setItem(PREF + k, v); } catch (e) {} }
  function hhmm(d) { var p = function (n) { return (n < 10 ? '0' : '') + n; }; return p(d.getHours()) + ':' + p(d.getMinutes()); }

  function note(msg, kind, anchor) {
    if (IP) IP.say(anchor || null, msg, { kind: kind || 'info', timeout: kind === 'error' ? 0 : 4000 });
    var st = $('#bm2-status'); if (st && kind !== 'error') st.textContent = msg;
  }
  window.BM = { note: function (m, k) { note(m, k === 'success' ? 'ok' : k); } };

  /* GET reads; everything else is a POST with the CSRF token. Rejects with the server's message. */
  function api(action, data, opts) {
    opts = opts || {};
    var url = BOOT.api + '?action=' + encodeURIComponent(action);
    var init = { credentials: 'same-origin', headers: { 'Accept': 'application/json' } };
    if (opts.get) {
      Object.keys(data || {}).forEach(function (k) { url += '&' + encodeURIComponent(k) + '=' + encodeURIComponent(data[k]); });
    } else {
      init.method = 'POST';
      init.headers['X-CSRF-Token'] = BOOT.csrf || '';
      if (data instanceof FormData) { data.append('action', action); init.body = data; }
      else { init.headers['Content-Type'] = 'application/json'; init.body = JSON.stringify(Object.assign({ action: action }, data || {})); }
    }
    return fetch(url, init).then(function (r) {
      return r.json().catch(function () { return { ok: false, error: 'The server answered with something that is not JSON (HTTP ' + r.status + '). Reload the page.' }; });
    }).then(function (j) { if (!j || !j.ok) throw new Error((j && j.error) || 'Failed'); return j; });
  }

  /* Run a button's job: "Processing…" in place, error shown beside it. */
  function run(btn, job, okMsg) {
    var done = IP ? IP.busy(btn) : function () {};
    return Promise.resolve().then(job).then(function (r) { done(); if (okMsg) note(okMsg, 'ok', btn); return r; })
      .catch(function (e) { done(); note(e.message || String(e), 'error', btn); throw e; });
  }

  /* ── tabs ──────────────────────────────────────────────── */
  function showTab(k) {
    $$('.bm2-tabs [role=tab]').forEach(function (t) { var on = t.dataset.tab === k; t.setAttribute('aria-selected', on ? 'true' : 'false'); });
    $$('.bm2-pane').forEach(function (p) { p.hidden = p.id !== 'bm2-pane-' + k; });
    if (k === 'series') loadSeries();
    if (k === 'authors') loadAuthors();
    if (k === 'settings') fillSettings();
    if (k === 'guide') loadGuide();
    if (k === 'readers') loadReaders();
    if (k === 'comments') loadComments();
  }
  $$('.bm2-tabs [role=tab]').forEach(function (t) {
    t.addEventListener('click', function () { if (t.dataset.tab === 'posts') goPosts(t); else showTab(t.dataset.tab); });
  });

  /* ── "Posts" (the tab, the header's Posts link, the Dashboard's, #posts) always lands on the LIST.
     Before, the tab only switched panes, so from inside the editor it stayed in the editor, and the header link
     to the hash already in the address bar did nothing (no hashchange). Unsaved changes: with autosave on for
     this post they are saved first; otherwise the question appears in place beside what was clicked. */
  function goPosts(anchor) {
    var show = function () {
      showTab('posts');
      var top = $('#bm2-list-view'); if (top && top.scrollIntoView) { var y = top.getBoundingClientRect().top + window.pageYOffset - headOffset() - 8; window.scrollTo(0, Math.max(0, y)); }
    };
    if ($('#bm2-editor').hidden) { show(); return Promise.resolve(true); }
    if (!isDirty()) { closeEditor(); show(); return Promise.resolve(true); }
    if (autosaveEligible() === '') {
      return autosaveNow().then(function (ok) {
        if (ok && !isDirty()) { closeEditor(); show(); return true; }
        return askLeave(anchor, show);
      });
    }
    return askLeave(anchor, show);
  }
  function askLeave(anchor, show) {
    return IP.ask(anchor || $('#bm2-back'), 'This post has unsaved changes. Leave without saving?', { yes: 'Leave', danger: true }).then(function (y) {
      if (y) { closeEditor(); show(); } return y;
    });
  }
  function headOffset() { var h = $('#bm2-head'); return h ? h.getBoundingClientRect().height + (parseFloat(getComputedStyle(h).top) || 0) : 0; }

  /* ── the header's rack (counters + red badges), patched in place from the 'status' read ── */
  function paintRack(r) {
    if (!r || !r.posts) return;
    $$('[data-bm-rack]').forEach(function (rack) {
      var c = r.posts;
      ['published', 'draft', 'scheduled'].forEach(function (k) {
        var el = $('[data-bm-c="' + k + '"]', rack); if (!el) return;
        var n = +c[k] || 0;
        el.innerHTML = '<b>' + n + '</b> ' + (k === 'draft' ? (n === 1 ? 'draft' : 'drafts') : k);
      });
      var off = $('[data-bm-off]', rack); if (off) off.hidden = !!r.comments_on;
      var badge = function (kind, text, n) {
        var b = $('[data-bm-badge="' + kind + '"]', rack); if (!b) return;
        var label = kind === 'posts' ? (n === 1 ? '1 draft not published yet' : n + ' drafts not published yet')
          : (n === 1 ? '1 comment waiting for approval' : n + ' comments waiting for approval');
        b.hidden = text == null; b.title = label;
        b.firstChild.textContent = text == null ? '' : text; b.lastChild.textContent = ': ' + label;
      };
      badge('posts', r.badges && r.badges.posts, +c.draft || 0);
      badge('comments', r.badges && r.badges.comments, +r.pending || 0);
      var cl = $('[data-bm-link="comments"]', rack);
      if (cl) cl.setAttribute('href', (cl.getAttribute('data-bm-base') || '') + (r.badges && r.badges.comments != null ? '#comments/pending' : '#comments'));
    });
  }
  /* Rack links on this page: route even when the address already has that hash (no hashchange would fire). */
  var rackHost = $('#bm2-head');
  if (rackHost) rackHost.addEventListener('click', function (e) {
    var a = e.target.closest('a[data-bm-link]'); if (!a) return;
    var h = a.getAttribute('href') || ''; if (h.charAt(0) !== '#') return;
    e.preventDefault();
    if (location.hash !== h && history.replaceState) history.replaceState(null, '', h);
    route(a);
  });

  /* ── posts list ────────────────────────────────────────── */
  var STATUS = { draft: 'Draft', scheduled: 'Scheduled', published: 'Published' };
  var TIER = { open: 'Everyone', free: 'Members', paid: 'Members' };   // no paid tier: a stored "paid" reads as members (free)
  function tierOf(t) { return !t || t === 'open' ? 'open' : 'free'; }   // like the server's read rule: unknown = members, never public
  function fmtDate(iso) { if (!iso) return ''; var d = new Date(iso); return isNaN(d) ? '' : d.toLocaleDateString(undefined, { year: 'numeric', month: 'short', day: 'numeric' }); }

  function loadStatus() {
    return api('status', {}, { get: true }).then(function (j) {
      state.config = j.config || {};
      var c = j.counts || {};
      $('#bm2-status').textContent = state.config.engine === 'off' ? 'ENGINE OFF (the site shows the old blog files)'
        : (j.rack ? '' : (c.published || 0) + ' published · ' + (c.scheduled || 0) + ' scheduled · ' + (c.draft || 0) + ' drafts');
      paintRack(j.rack);
    });
  }
  function loadPosts() {
    return api('list_posts', {}, { get: true }).then(function (j) { state.posts = j.posts || []; renderPosts(); fillCats(); });
  }
  /* sort tools. "Newest" = the date a post went live (published_at, or its scheduled time); a draft has
     none, so it sorts by when it was last saved. */
  function ts(iso) { var t = iso ? Date.parse(iso) : NaN; return isNaN(t) ? 0 : t; }
  function postDate(p) {
    if (p.status === 'published') return ts(p.published_at) || ts(p.publish_at) || ts(p.updated_at);
    if (p.status === 'scheduled') return ts(p.publish_at) || ts(p.updated_at);
    return ts(p.updated_at) || ts(p.created_at);
  }
  var SORTS = {
    newest: function (a, b) { return postDate(b) - postDate(a); },
    oldest: function (a, b) { return postDate(a) - postDate(b); },
    title: function (a, b) { return (a.title || '').localeCompare(b.title || '', undefined, { sensitivity: 'base', numeric: true }); },
    updated: function (a, b) { return ts(b.updated_at) - ts(a.updated_at); },
    status: function (a, b) { var o = { published: 0, scheduled: 1, draft: 2 }; return ((o[a.status] || 0) - (o[b.status] || 0)) || (postDate(b) - postDate(a)); }
  };
  function sortedPosts(list, key) { return list.slice().sort(SORTS[key] || SORTS.newest); }
  window.BM.sortedPosts = sortedPosts;   // for the rig's checks
  function postWhen(p) {
    var d = postDate(p); if (!d) return '';
    var w = new Date(d).toISOString();
    return (p.status === 'published' ? 'Published ' : p.status === 'scheduled' ? 'Scheduled for ' : 'Saved ') + fmtDate(w);
  }
  function setView(v, save) {
    v = v === 'grid' ? 'grid' : 'list';
    $$('[data-view]').forEach(function (b) { b.setAttribute('aria-pressed', b.dataset.view === v ? 'true' : 'false'); });
    $('#bm2-posts').closest('.bm2-table-wrap').hidden = v !== 'list';
    $('#bm2-cards').hidden = v !== 'grid';
    if (save) setPref('view', v);
    state.view = v;
  }
  function renderPosts() {
    var q = ($('#bm2-filter').value || '').toLowerCase(), st = $('#bm2-filter-status').value;
    var rows = sortedPosts(state.posts.filter(function (p) {
      if (st && p.status !== st) return false;
      if (!q) return true;
      return (p.title || '').toLowerCase().indexOf(q) >= 0 || (p.tags || []).join(' ').indexOf(q) >= 0;
    }), $('#bm2-sort').value);
    var tb = $('#bm2-posts tbody'), cards = $('#bm2-cards');
    var empty = state.posts.length ? 'No post matches.' : 'No posts yet. Press "+ New post".';
    state.shown = rows.map(function (p) { return p.slug; });
    if (!rows.length) { syncSel(); tb.innerHTML = '<tr><td colspan="7">' + empty + '</td></tr>'; cards.innerHTML = '<p class="bm2-hint">' + empty + '</p>'; return; }
    cards.innerHTML = rows.map(function (p) {
      var cm = p.comments || {}, img = p.featured_image || '';
      return '<article class="bm2-card" data-slug="' + esc(p.slug) + '">'
        + '<a href="#" class="bm2-card-img" data-act="edit" tabindex="-1" aria-hidden="true">' + (img ? '<img src="' + esc(img) + '" alt="" loading="lazy" onerror="this.remove()">' : '<span>No picture</span>') + '</a>'
        + '<div class="bm2-card-body"><div class="bm2-card-meta">' + selBox(p) + '<span class="bm2-badge bm2-badge--' + esc(p.status) + '">' + esc(STATUS[p.status] || p.status) + '</span>'
        + '<span>' + esc(postWhen(p)) + '</span>'
        + (cm.approved ? '<span title="Approved comments">' + (+cm.approved) + ' comment' + (cm.approved === 1 ? '' : 's') + '</span>' : '')
        + (cm.pending ? '<span class="bm2-pill-red" title="' + (+cm.pending) + ' waiting for approval">' + (+cm.pending) + ' waiting</span>' : '') + '</div>'
        + '<h3 class="bm2-card-title"><a href="#" data-act="edit">' + esc(p.title || '(untitled draft)') + '</a></h3>'
        + (p.excerpt ? '<p class="bm2-card-ex">' + esc(p.excerpt) + '</p>' : '')
        + '<div class="bm2-card-actions"><button type="button" class="bm2-btn bm2-btn--small bm2-btn--save" data-act="edit">Edit</button>'
        + '<button type="button" class="bm2-btn bm2-btn--small bm2-btn--outline" data-act="dup">Duplicate</button>'
        + '<button type="button" class="bm2-btn bm2-btn--small bm2-btn--danger" data-act="del">Delete</button></div></div></article>';
    }).join('');
    tb.innerHTML = rows.map(function (p) {
      var sched = p.status === 'scheduled' ? (p.live ? ' (live since ' + fmtDate(p.publish_at) + ')' : ' for ' + fmtDate(p.publish_at)) : '';
      return '<tr data-slug="' + esc(p.slug) + '"' + (sel[p.slug] ? ' class="bm2-row-sel"' : '') + '><td class="bm2-sel">' + selBox(p) + '</td><td><a href="#" data-act="edit">' + esc(p.title || '(untitled draft)') + '</a>'
        + (p.legacy_markup ? ' <span class="bm2-tag">old blog</span>' : '') + '<div class="bm2-mono bm2-dim">/blog/' + esc(p.slug) + '</div></td>'
        + '<td><span class="bm2-badge bm2-badge--' + esc(p.status) + '">' + esc(STATUS[p.status] || p.status) + '</span>' + esc(sched) + '</td>'
        + '<td class="bm2-hide-sm">' + esc(TIER[p.effective_tier] || p.effective_tier) + '</td>'
        + '<td class="bm2-hide-sm">' + esc(p.series_key || '') + (p.series_order ? ' #' + esc(p.series_order) : '') + '</td>'
        + '<td class="bm2-hide-sm">' + esc(fmtDate(p.updated_at)) + '</td>'
        + '<td class="bm2-actions"><button type="button" class="bm2-btn bm2-btn--small bm2-btn--save" data-act="edit">Edit</button>'
        + '<button type="button" class="bm2-btn bm2-btn--small bm2-btn--outline" data-act="dup">Duplicate</button>'
        + '<button type="button" class="bm2-btn bm2-btn--small bm2-btn--danger" data-act="del">Delete</button></td></tr>';
    }).join('');
    syncSel();
  }
  /* select posts for a bulk delete. The selection survives filter/sort/view changes; select-all takes the posts SHOWN. */
  var sel = {};
  function selBox(p) { return '<input type="checkbox" class="bm2-pick" data-pick="' + esc(p.slug) + '"' + (sel[p.slug] ? ' checked' : '') + ' aria-label="Select ' + esc(p.title || p.slug) + '">'; }
  function selCount() { return Object.keys(sel).length; }
  function syncSel() {
    var live = {}; (state.posts || []).forEach(function (p) { live[p.slug] = 1; });
    Object.keys(sel).forEach(function (k) { if (!live[k]) delete sel[k]; });
    var n = selCount(), shown = state.shown || [], on = shown.filter(function (k) { return sel[k]; }).length;
    $('#bm2-bulk').hidden = n === 0;
    $('#bm2-bulk-n').textContent = n + ' selected';
    $('#bm2-bulk-del').textContent = n === 1 ? 'Delete 1 post' : 'Delete ' + n + ' posts';
    var all = $('#bm2-sel-all'); all.checked = shown.length > 0 && on === shown.length; all.indeterminate = on > 0 && on < shown.length;
    $$('[data-pick]').forEach(function (c) { c.checked = !!sel[c.dataset.pick]; var tr = c.closest('tr'); if (tr) tr.classList.toggle('bm2-row-sel', c.checked); });
  }
  function onPick(e) {
    var c = e.target.closest('[data-pick]'); if (!c) return;
    if (c.checked) sel[c.dataset.pick] = 1; else delete sel[c.dataset.pick];
    syncSel();
  }
  $('#bm2-posts').addEventListener('change', onPick);
  $('#bm2-cards').addEventListener('change', onPick);
  $('#bm2-sel-all').addEventListener('change', function () {
    var on = this.checked; (state.shown || []).forEach(function (k) { if (on) sel[k] = 1; else delete sel[k]; }); syncSel();
  });
  $('#bm2-bulk-clear').addEventListener('click', function () { sel = {}; syncSel(); });
  $('#bm2-bulk-del').addEventListener('click', function () {
    var btn = this, slugs = Object.keys(sel), n = slugs.length; if (!n) return;
    IP.ask(btn, 'Delete ' + n + (n === 1 ? ' post' : ' posts') + ' and their comments? This cannot be undone.', { yes: 'Delete ' + n, danger: true }).then(function (yes) {
      if (!yes) return;
      run(btn, function () { return api('delete_posts', { slugs: slugs }); }).then(function (j) {
        (j.deleted || []).forEach(function (k) { delete sel[k]; });
        var sk = j.skipped || [], d = (j.deleted || []).length;
        note(d + (d === 1 ? ' post' : ' posts') + ' deleted.' + (sk.length ? ' Not deleted (still selected): ' + sk.map(function (x) { return x.slug + ' (' + x.why + ')'; }).join('; ') : ''), sk.length ? 'error' : 'ok', btn);
        loadPosts(); loadStatus();
      }).catch(function () {});
    });
  });
  $('#bm2-filter').addEventListener('input', renderPosts);
  $('#bm2-filter-status').addEventListener('change', renderPosts);
  $('#bm2-sort').value = SORTS[pref('sort', 'newest')] ? pref('sort', 'newest') : 'newest';
  $('#bm2-sort').addEventListener('change', function () { setPref('sort', this.value); renderPosts(); });
  $$('[data-view]').forEach(function (b) { b.addEventListener('click', function () { setView(b.dataset.view, true); }); });
  setView(pref('view', 'list'), false);
  function postAction(e) {
    var el = e.target.closest('[data-act]'); if (!el) return;
    e.preventDefault();
    var slug = el.closest('[data-slug]').dataset.slug, act = el.dataset.act;
    if (act === 'edit') openEditor(slug, el);
    if (act === 'dup') run(el, function () { return api('duplicate_post', { slug: slug }); }, 'Copied as a draft.').then(function () { loadPosts(); loadStatus(); });
    if (act === 'del') IP.ask(el, 'Delete this post? This cannot be undone.', { yes: 'Delete', danger: true }).then(function (yes) {
      if (!yes) return;
      run(el, function () { return api('delete_post', { slug: slug }); }).then(function () { loadPosts(); loadStatus(); }).catch(function () {});
    });
  }
  $('#bm2-posts').addEventListener('click', postAction);
  $('#bm2-cards').addEventListener('click', postAction);

  /* ── editor ────────────────────────────────────────────── */
  function fillCats() {
    var cats = {}; state.posts.forEach(function (p) { if (p.category) cats[p.category] = 1; });
    $('#bm2-cats').innerHTML = Object.keys(cats).sort().map(function (c) { return '<option value="' + esc(c) + '">'; }).join('');
  }
  function fillPickers() {
    var a = $('#bm2-f-author-id'), s = $('#bm2-f-series');
    a.innerHTML = '<option value="">— name only —</option>' + state.authors.map(function (x) { return '<option value="' + esc(x.id) + '">' + esc(x.name) + '</option>'; }).join('');
    s.innerHTML = '<option value="">— none —</option>' + state.series.map(function (x) { return '<option value="' + esc(x.key) + '">' + esc(x.title) + '</option>'; }).join('');
  }
  function toLocalInput(iso) {
    if (!iso) return ''; var d = new Date(iso); if (isNaN(d)) return '';
    var p = function (n) { return (n < 10 ? '0' : '') + n; };
    return d.getFullYear() + '-' + p(d.getMonth() + 1) + '-' + p(d.getDate()) + 'T' + p(d.getHours()) + ':' + p(d.getMinutes());
  }
  function syncStatusUI() {
    var st = $('#bm2-f-status').value, tier = $('#bm2-f-tier').value;
    $('#bm2-when-wrap').hidden = st !== 'scheduled';
    $('#bm2-tier-hint').hidden = tier === 'open';
    /* Save says what it will do; Publish (green) is there until the post is set to publish */
    var sv = $('#bm2-save');
    if (!sv.hasAttribute('data-ipui-label')) sv.textContent = st === 'draft' ? 'Save draft' : st === 'scheduled' ? 'Save schedule' : (state.storedStatus === 'published' ? 'Update' : 'Publish');
    sv.classList.toggle('bm2-btn--publish', st === 'published' && state.storedStatus !== 'published');
    sv.classList.toggle('bm2-btn--save', !(st === 'published' && state.storedStatus !== 'published'));
    var pb = $('#bm2-publish'); pb.hidden = st === 'published';
    if (!pb.hasAttribute('data-ipui-label')) pb.textContent = st === 'scheduled' ? 'Publish now' : 'Publish';
    paintAutosave();
  }
  $('#bm2-f-status').addEventListener('change', syncStatusUI);
  $('#bm2-f-tier').addEventListener('change', syncStatusUI);
  $('#bm2-f-author-id').addEventListener('change', function () {
    var a = state.authors.filter(function (x) { return x.id === this.value; }, this)[0];
    if (a) $('#bm2-f-author').value = a.name;
  });
  $('#bm2-f-image').addEventListener('input', function () { state.featCleared = this.value.trim() === ''; state.useFirst = false; showThumb(); paintFeatNote(); syncFeatured(); });
  /* the editor marks the featured picture (badge + border, editor only) and offers "Use as featured image" */
  function syncFeatured() {
    if (!window.SBBlogEditor || !window.SBBlogEditor.setFeatured) return;
    var v = $('#bm2-f-image').value.trim();
    /* empty, not removed by the author: the first picture is the one that becomes the featured image on save */
    if (!v && !state.featCleared && !(state.post && state.post.featured_opt_out)) v = firstImage($('#bm2-f-body').value);
    window.SBBlogEditor.setFeatured(v);
  }
  $('#bm2-f-body').addEventListener('input', function () { if (!$('#bm2-f-image').value.trim()) syncFeatured(); });   // automatic: the badge follows the first picture
  /* a picture from another site dropped or pasted in → the server keeps a copy (blog_api localize_image) */
  if (window.SBBlogEditor) window.SBBlogEditor.localizeImage = function (url) {
    return api('localize_image', { url: url }).catch(function (e) { return { saved: false, error: e.message }; });
  };
  if (window.SBBlogEditor) window.SBBlogEditor.onUseFeatured = function (src) {
    if (!src) return;
    $('#bm2-f-image').value = src; state.featCleared = false; state.useFirst = false;
    showThumb(); paintFeatNote(); syncFeatured();
    $('#bm2-image-note').hidden = false; $('#bm2-image-note').textContent = 'This picture is now the featured image. Save to keep it.';
    note('Now the featured image: save to keep it.', 'ok', $('#bm2-f-image'));
  };
  if (window.SBBlogEditor) window.SBBlogEditor.onReplaceFeatured = function () {
    /* the picture box's own chooser, in place: upload, paste an address, or "Make Featured?" on another picture */
    var f = $('#bm2-f-image'); f.scrollIntoView({ block: 'center', behavior: 'smooth' }); f.focus(); f.select();
    $('#bm2-image-note').hidden = false;
    $('#bm2-image-note').textContent = 'Pick the new featured image: Upload…, paste an address here, or press "Make Featured?" on another picture in the post.';
  };
  if (window.SBBlogEditor) window.SBBlogEditor.onRemoveFeatured = function () {
    $('#bm2-f-image').value = ''; state.featCleared = true; state.useFirst = false;
    showThumb(); paintFeatNote(); syncFeatured();
    $('#bm2-image-note').hidden = false;
    $('#bm2-image-note').textContent = 'No featured image. The first picture will not be added back; save to keep this.';
  };
  function showThumb() { var v = $('#bm2-f-image').value.trim(), im = $('#bm2-image-preview'); im.hidden = !v; if (v) im.src = v; }
  /* the first picture in the body (the same pick as lib/featured.php: a real picture before a YouTube thumbnail) */
  function firstImage(html) {
    var d = document.createElement('div'); d.innerHTML = String(html || '').replace(/<(script|style|iframe)[\s\S]*?<\/\1>/gi, '');
    var yt = '', imgs = d.querySelectorAll('img[src]');
    for (var i = 0; i < imgs.length; i++) {
      var u = (imgs[i].getAttribute('src') || '').trim();
      if (!/^(https?:\/\/[^\s"<>]+|\/[^\s"<>]*)$/i.test(u) || u.indexOf('//') === 0) continue;
      if (/^https?:\/\/(i\.ytimg\.com|img\.youtube\.com)\//i.test(u)) { if (!yt) yt = u; continue; }
      return u;
    }
    return yt;
  }
  function paintFeatNote() {
    var p = state.post || {}, v = $('#bm2-f-image').value.trim(), n = $('#bm2-image-note'), first = firstImage($('#bm2-f-body').value);
    var auto = v !== '' && p.featured_auto && p.featured_auto === v && !state.featCleared;
    n.hidden = !(auto || (v === '' && first));
    n.textContent = auto ? 'From the first picture in the post. It follows that picture until you choose another.'
      : (p.featured_opt_out || state.featCleared ? 'No featured image (you removed it).' : 'The first picture in the post becomes the featured image when you save.');
    $('#bm2-image-first').hidden = !(v === '' && first && (p.featured_opt_out || state.featCleared));
  }
  $('#bm2-image-first').addEventListener('click', function () {
    var u = firstImage($('#bm2-f-body').value); if (!u) return;
    $('#bm2-f-image').value = u; state.useFirst = true; state.featCleared = false; showThumb();
    $('#bm2-image-first').hidden = true; $('#bm2-image-note').hidden = false; $('#bm2-image-note').textContent = 'The first picture will be the featured image when you save.';
    syncFeatured();
  });

  function formSnapshot() {
    return JSON.stringify(collect(true));
  }
  function collect(includeBody) {
    var d = {
      title: $('#bm2-f-title').value, excerpt: $('#bm2-f-excerpt').value, status: $('#bm2-f-status').value,
      access_tier: $('#bm2-f-tier').value, category: $('#bm2-f-category').value, tags: $('#bm2-f-tags').value,
      author_id: $('#bm2-f-author-id').value, author: $('#bm2-f-author').value,
      series_key: $('#bm2-f-series').value, series_order: $('#bm2-f-series-order').value,
      featured_image: $('#bm2-f-image').value, allow_comments: $('#bm2-f-comments').value || null,
      seo: { meta_title: $('#bm2-f-seo-title').value, meta_description: $('#bm2-f-seo-desc').value, og_image: $('#bm2-f-seo-og').value, canonical_url: $('#bm2-f-seo-canon').value }
    };
    var when = $('#bm2-f-publish-at').value;
    d.publish_at = when ? new Date(when).toISOString() : '';
    if (includeBody) d.body_html = $('#bm2-f-body').value;
    return d;
  }
  function bodyDirty() { return $('#bm2-f-body').value !== state.bodyBaseline; }
  window.BM.isDirty = function () { return isDirty(); };
  function isDirty() { return state.editing !== undefined && formSnapshot() !== state.baseline; }

  function fillEditor(p) {
    state.editing = p ? p.slug : '';
    state.post = p || null; state.storedStatus = p ? p.status : 'draft'; state.featCleared = false; state.useFirst = false;
    as.lastAt = null; as.note = '';
    state.legacy = !!(p && p.legacy_markup);
    $('#bm2-f-title').value = p ? p.title || '' : '';
    $('#bm2-f-slug').value = p ? p.slug : '';
    $('#bm2-f-slug').readOnly = !!(p && p.slug_locked);
    $('#bm2-slug-hint').textContent = p && p.slug_locked ? '(fixed: the post has been published)' : '(follows the title until first published)';
    $('#bm2-f-excerpt').value = p ? p.excerpt || '' : '';
    $('#bm2-f-status').value = p ? p.status : 'draft';
    $('#bm2-f-publish-at').value = p ? toLocalInput(p.publish_at) : '';
    $('#bm2-f-tier').value = p ? tierOf(p.access_tier) : tierOf(state.config.default_access_tier);
    $('#bm2-f-category').value = p ? p.category || '' : '';
    $('#bm2-f-tags').value = p ? (p.tags || []).join(', ') : '';
    $('#bm2-f-author-id').value = p && p.author_id ? p.author_id : '';
    $('#bm2-f-author').value = p ? p.author || '' : (state.config.default_author || '');
    $('#bm2-f-series').value = p && p.series_key ? p.series_key : '';
    $('#bm2-f-series-order').value = p && p.series_order ? p.series_order : '';
    $('#bm2-f-image').value = p ? p.featured_image || '' : '';
    $('#bm2-f-comments').value = p && ['open', 'closed', 'off'].indexOf(p.allow_comments) >= 0 ? p.allow_comments : '';
    var seo = (p && p.seo) || {};
    $('#bm2-f-seo-title').value = seo.meta_title || ''; $('#bm2-f-seo-desc').value = seo.meta_description || '';
    $('#bm2-f-seo-og').value = seo.og_image || ''; $('#bm2-f-seo-canon').value = seo.canonical_url || '';
    $('#bm2-f-body').value = p ? p.body_html || '' : '';
    $('#bm2-legacy-note').hidden = !state.legacy;
    showThumb(); paintFeatNote(); syncStatusUI();
    /* mount() before the baseline, so TipTap's normalised HTML is the baseline */
    if (window.SBBlogEditor) window.SBBlogEditor.mount('#bm2-body-mount', '#bm2-f-body');
    syncFeatured();
    state.bodyBaseline = $('#bm2-f-body').value;
    state.baseline = formSnapshot();
    setLinks(p);
    asStart();
    pvReset();   // fix: the pane starts closed for each post; the Preview button opens it
    if (p && p.slug) { pv.post = p; pv.url = previewUrl(p); $('#bm2-pv-open').href = pv.url || '#'; }
  }
  function setLinks(p, url) {
    var v = $('#bm2-view'), pw = $('#bm2-preview-wrap');
    if (!p || !p.slug) { v.hidden = true; pw.hidden = true; return; }
    var live = p.status === 'published' || (p.status === 'scheduled' && p.publish_at && new Date(p.publish_at) <= new Date());
    v.hidden = !live; v.href = '/blog/' + encodeURIComponent(p.slug);
    pw.hidden = live || !p.preview_token;
    if (!live && p.preview_token) $('#bm2-preview').href = '/blog/' + encodeURIComponent(p.slug) + '?bp=' + encodeURIComponent(p.preview_token);
  }
  /* ── fix: Preview pane, like Articles and PageManager ─────────────────────────────
     The post's own page in an iframe. A live post is its public address; a draft or scheduled post is
     /blog/<slug>?preview=1 (signed-in editors, the same guard as /articles/<slug>?preview=1), or its private
     ?bp= link when this site has no ArticlesManager. Refreshed after every save; Hide / Preview toggles it. */
  var pv = { post: null, url: '', hiddenByUser: false };
  function previewUrl(p) {
    if (!p || !p.slug) return '';
    var live = p.status === 'published' || (p.status === 'scheduled' && p.publish_at && new Date(p.publish_at) <= new Date());
    var u = '/blog/' + encodeURIComponent(p.slug);
    if (live) return u;
    if (BOOT.adminPreview) return u + '?preview=1';   // nothing else may ride on this address (the guard refuses extra parameters)
    return p.preview_token ? u + '?bp=' + encodeURIComponent(p.preview_token) : '';
  }
  function pvShow(on) {
    $('#bm2-pv').hidden = !on;
    $('#bm2-pv-toggle').setAttribute('aria-expanded', on ? 'true' : 'false');
    $('#bm2-pv-toggle').textContent = on ? 'Hide preview' : 'Preview';
  }
  /* Load (or reload) the frame; "Processing…" on the button that asked until the page has loaded. */
  function pvLoad(btn) {
    var f = $('#bm2-pv-frame');
    if (!pv.url) return;
    $('#bm2-pv-open').href = pv.url;
    var done = (btn && IP) ? IP.busy(btn) : function () {};
    var finished = false, finish = function () { if (finished) return; finished = true; done(); };
    f.addEventListener('load', finish, { once: true });
    setTimeout(finish, 15000);
    f.src = pv.url;   // setting src (even to the same address) loads it again, as PageManager does
  }
  function pvReset() {
    pv.post = null; pv.url = ''; pv.hiddenByUser = false;
    pvShow(false);
    var f = $('#bm2-pv-frame'); if (f.getAttribute('src') !== 'about:blank') f.src = 'about:blank';
    $('#bm2-pv-open').href = '#';
  }
  /* After a save: open the pane (unless it was hidden for this post) and show the saved version. */
  function pvAfterSave(p) {
    pv.post = p; pv.url = previewUrl(p);
    $('#bm2-pv-note').textContent = 'The post as this site shows it, from the last save' + (pv.url.indexOf('/blog/') === 0 && pv.url.indexOf('?') > 0 ? ' (not public).' : '.');
    if (pv.hiddenByUser) { $('#bm2-pv-open').href = pv.url || '#'; return; }
    pvShow(true);
    pvLoad(null);
  }
  $('#bm2-pv-toggle').addEventListener('click', function () {
    var b = this;
    if (!$('#bm2-pv').hidden) { pv.hiddenByUser = true; pvShow(false); return; }
    if (!pv.url) { note('Save the post first: the preview shows the saved post.', 'info', b); return; }
    pv.hiddenByUser = false;
    pvShow(true);
    if (isDirty()) note('The preview shows the last save. Save to see your latest changes.', 'info', b);
    pvLoad(b);
  });
  $('#bm2-pv-refresh').addEventListener('click', function () {
    if (isDirty()) note('The preview shows the last save. Save to see your latest changes.', 'info', this);
    pvLoad(this);
  });
  $('#bm2-pv-hide').addEventListener('click', function () { pv.hiddenByUser = true; pvShow(false); $('#bm2-pv-toggle').focus(); });

  function openEditor(slug, btn) {
    var go = function (p) { $('#bm2-list-view').hidden = true; $('#bm2-editor').hidden = false; fillEditor(p); $('#bm2-f-title').focus(); };
    if (!slug) return go(null);
    run(btn, function () { return api('get_post', { slug: slug }, { get: true }); }).then(function (j) { go(j.post); }).catch(function () {});
  }
  function closeEditor() {
    asStop();
    if (window.SBBlogEditor) window.SBBlogEditor.destroy();
    pvReset();   // fix: no preview page left loaded behind the list
    state.editing = undefined;
    $('#bm2-editor').hidden = true; $('#bm2-list-view').hidden = false;
    loadPosts(); loadStatus();
  }
  $('#bm2-new').addEventListener('click', function () { openEditor('', this); });
  $('#bm2-back').addEventListener('click', function () { goPosts(this); });

  var saving = false, inflight = null;   // fix: one save at a time (button, Ctrl+S / Cmd+S, autosave)
  function save(btn) {
    if (saving) {
      /* an autosave is running: the button/shortcut waits for it, then saves (never dropped) */
      if (inflight && inflight.auto) return inflight.then(function () { return save(btn); });
      return Promise.resolve();
    }
    saving = true;
    inflight = saveNow(btn).then(function () { saving = false; inflight = null; }, function () { saving = false; inflight = null; });
    return inflight;
  }
  /* The request a save sends (the body travels only when it was changed: TipTap rewrites markup on load, and a
     metadata-only save of a migrated post must not strip its styling, legacy_markup rule). */
  function saveRequest() {
    var d = collect(false);
    if (bodyDirty() || !state.editing) d.body_html = $('#bm2-f-body').value;
    if (state.editing) d.original_slug = state.editing;
    var want = $('#bm2-f-slug').value.trim();
    if (want && want !== state.editing) d.slug = want;
    if (state.featCleared) d.featured_cleared = true;   // the author emptied the featured image themselves
    if (state.useFirst) d.featured_use_first = true;
    return d;
  }
  /* After a save: take the server's answer, then re-baseline from what was SENT (keys typed while the request
     was out stay unsaved). The featured image the server picked is shown in its slot. */
  function applySaved(j, sent) {
    var p = j.post;
    state.editing = p.slug; state.legacy = !!p.legacy_markup; state.post = p; state.storedStatus = p.status;
    $('#bm2-legacy-note').hidden = !state.legacy;
    $('#bm2-f-slug').value = p.slug; $('#bm2-f-slug').readOnly = !!p.slug_locked;
    var untouched = formSnapshot() === sent.snap;
    /* the server copied pictures from other sites here (and captioned them): show that body when nothing was
       typed since the save went out; otherwise the next save carries the change (the server's step is idempotent) */
    if (j.body_changed && $('#bm2-f-body').value === sent.body && window.SBBlogEditor && window.SBBlogEditor.setHTML) {
      window.SBBlogEditor.setHTML(p.body_html || '');
      sent.body = $('#bm2-f-body').value;
      if (untouched) sent.snap = formSnapshot();
    }
    if (j.localized && j.localized.added) note(j.localized.added === 1 ? 'Image added to local store.' : j.localized.added + ' images added to local store.', 'ok', $('#bm2-save'));
    if (j.localized && j.localized.failed) note('Couldn\u2019t save a local copy of ' + (j.localized.failed === 1 ? 'a picture' : j.localized.failed + ' pictures') + ' \u2014 still linked to the source.', 'info', $('#bm2-save'));
    if ($('#bm2-f-image').value === sent.featured) { $('#bm2-f-image').value = p.featured_image || ''; showThumb(); }
    state.featCleared = false; state.useFirst = false;
    state.bodyBaseline = sent.body;
    state.baseline = untouched ? formSnapshot() : sent.snap;
    paintFeatNote(); syncStatusUI(); syncFeatured();
    setLinks(p);
    loadStatus().catch(function () {});   // the header's counters + badges
  }
  function sentState() { return { snap: formSnapshot(), body: $('#bm2-f-body').value, featured: $('#bm2-f-image').value }; }
  function saveNow(btn) {
    var d = saveRequest(), sent = sentState();
    var ask = (state.legacy && bodyDirty())
      ? IP.ask(btn, 'This post came from the old blog. Saving your text changes converts it to the new format; some of its old styling may change. Save?', { yes: 'Save and convert' })
      : Promise.resolve(true);
    return ask.then(function (yes) {
      if (!yes) return;
      return run(btn, function () { return api('save_post', d); }, 'Saved.').then(function (j) {
        applySaved(j, sent);
        as.lastAt = new Date(); as.note = ''; paintAutosave();
        pvAfterSave(j.post);   // fix: show / refresh the preview of what was just saved
        if (j.warning) note(j.warning, 'info', btn);
      }).catch(function () {});
    });
  }
  $('#bm2-save').addEventListener('click', function () { save(this); });
  /* Publish = set the status to Published and save (the status goes back if the save is refused) */
  $('#bm2-publish').addEventListener('click', function () {
    var b = this, sel = $('#bm2-f-status'), was = sel.value;
    sel.value = 'published'; syncStatusUI();
    save(b).then(function () { if (state.storedStatus !== 'published') { sel.value = was; syncStatusUI(); } });
  });

  /* ── autosave of drafts. Settings → Editor (off by default) + interval. Saves only when
     something changed, only a post that is a draft (stored AND in the Status box), always as a draft (the
     server forces it too). Published / scheduled posts: off, with a note (no revision copy exists: the post's
     one file IS the live post). Quiet: no "Processing…" on the Save button, the preview is not reloaded. */
  var as = { timer: null, lastAt: null, note: '', busy: false };
  function asOn() { return !!state.config.autosave_enabled; }
  function asInterval() { var n = +state.config.autosave_interval; return n >= 2 && n <= 600 ? n : 60; }   // Settings offers 30 / 60 / 120 (the server refuses others)
  /* '' = may autosave now; otherwise the reason it will not */
  function autosaveEligible() {
    if (!asOn()) return 'off';
    if (state.storedStatus !== 'draft') return 'Autosave is off for ' + (state.storedStatus === 'published' ? 'published' : 'scheduled') + ' posts: press ' + ($('#bm2-save').textContent || 'Save') + ' to update it.';
    if ($('#bm2-f-status').value !== 'draft') return 'Autosave paused: press ' + ($('#bm2-save').textContent || 'Save') + ' to ' + ($('#bm2-f-status').value === 'published' ? 'publish' : 'schedule') + '.';
    if (state.legacy && bodyDirty()) return 'Autosave paused: this old-blog post needs one Save to convert it.';
    return '';
  }
  function paintAutosave() {
    var el = $('#bm2-autosave'); if (!el || $('#bm2-editor').hidden) return;
    var why = autosaveEligible();
    if (as.busy) { el.textContent = 'Saving…'; el.dataset.kind = 'busy'; return; }
    if (as.note) { el.textContent = as.note; el.dataset.kind = 'error'; return; }
    if (why && why !== 'off') { el.textContent = why; el.dataset.kind = 'info'; return; }
    el.dataset.kind = 'ok';
    el.textContent = as.lastAt ? 'Saved ' + hhmm(as.lastAt) : (why === 'off' ? '' : 'Autosave on');
  }
  function asStop() { if (as.timer) clearInterval(as.timer); as.timer = null; }
  function asStart() {
    asStop(); paintAutosave();
    if (!asOn()) return;
    as.timer = setInterval(function () { if (!$('#bm2-editor').hidden && isDirty() && autosaveEligible() === '') autosaveNow(); else paintAutosave(); }, asInterval() * 1000);
  }
  window.BM.autosaveNow = function () { return autosaveNow(); };
  function autosaveNow() {
    if (saving || autosaveEligible() !== '' || !isDirty()) return Promise.resolve(false);
    var d = saveRequest(), sent = sentState();
    d.autosave = true; d.status = 'draft';
    saving = true; as.busy = true; as.note = ''; paintAutosave();
    var pr = api('save_post', d).then(function (j) {
      applySaved(j, sent);
      as.lastAt = new Date();
      if (j.post) { pv.post = j.post; pv.url = previewUrl(j.post); $('#bm2-pv-open').href = pv.url || '#'; }   // the open preview is not reloaded
      return true;
    }, function (e) { as.note = 'Autosave failed: ' + (e.message || e) + ' Your changes are still here; press Save.'; return false; })
      .then(function (ok) { saving = false; inflight = null; as.busy = false; paintAutosave(); return ok; });
    pr.auto = true; inflight = pr;
    return pr;
  }
  /* Leaving the page with unsaved changes: the browser's own "leave site?" check, only when autosave is not
     looking after this post. Not an alert()/confirm(): the browser draws it, nothing is asked. */
  window.addEventListener('beforeunload', function (e) {
    if ($('#bm2-editor').hidden || !isDirty() || autosaveEligible() === '') return;
    e.preventDefault(); e.returnValue = '';
  });
  /* Ctrl+S (Cmd+S on a Mac) = the Save button, wherever the focus is on the editor screen.
     Capture phase, so the TipTap body or a field cannot swallow it; the browser's "Save page" never opens
     while the editor is open. Ignored on the other screens, and while a save is already running. */
  document.addEventListener('keydown', function (e) {
    if (!(e.metaKey || e.ctrlKey) || e.altKey || (e.key !== 's' && e.key !== 'S')) return;
    if ($('#bm2-editor').hidden || !$('#bm2-pane-posts') || $('#bm2-pane-posts').hidden) return;
    e.preventDefault();
    if (!saving) save($('#bm2-save'));
  }, true);

  function upload(fileInput, kind, target, btn) {
    var f = fileInput.files && fileInput.files[0]; if (!f) return;
    var fd = new FormData(); fd.append('file', f); fd.append('kind', kind);
    run(btn, function () { return api('upload_image', fd); }, 'Picture uploaded.').then(function (j) {
      target.value = j.url; target.dispatchEvent(new Event('input', { bubbles: true }));
    }).catch(function () {}).then(function () { fileInput.value = ''; });
  }
  $('#bm2-image-upload').addEventListener('click', function () { $('#bm2-image-file').click(); });
  $('#bm2-image-file').addEventListener('change', function () { upload(this, 'post', $('#bm2-f-image'), $('#bm2-image-upload')); });

  /* ── series ────────────────────────────────────────────── */
  var sEditing = '';
  function loadSeries() {
    return api('list_series', {}, { get: true }).then(function (j) {
      state.series = j.series || []; fillPickers();
      var tb = $('#bm2-series tbody'); if (!tb) return;
      tb.innerHTML = state.series.length ? state.series.map(function (s) {
        return '<tr data-key="' + esc(s.key) + '"><td><a href="#" data-act="edit">' + esc(s.title) + '</a><div class="bm2-mono bm2-dim">/blog/series/' + esc(s.key) + '</div></td><td>'
          + (s.type === 'course' ? 'Course' : 'Series') + '</td><td>' + (s.count || 0) + '</td><td><button type="button" class="bm2-btn bm2-btn--small bm2-btn--danger" data-act="del">Delete</button></td></tr>';
      }).join('') : '<tr><td colspan="4">No series yet.</td></tr>';
    });
  }
  function clearSeries() {
    sEditing = ''; $('#bm2-series-h').textContent = 'New series';
    ['#bm2-s-title', '#bm2-s-key', '#bm2-s-desc'].forEach(function (s) { $(s).value = ''; });
    $('#bm2-s-type').value = 'blog-series'; $('#bm2-s-tier').value = ''; $('#bm2-s-key').readOnly = false; $('#bm2-s-members').innerHTML = '';
  }
  function renderMembers(members, order) {
    var box = $('#bm2-s-members');
    if (!members.length) { box.innerHTML = '<p class="bm2-hint">No posts in it yet: choose this series in a post\'s "Organise" box.</p>'; return; }
    var warn = '';
    if (order && (order.duplicates.length || order.unset_count || order.gaps.length)) warn = '<p class="bm2-hint bm2-warn">The order has ' + [order.duplicates.length ? 'repeated numbers' : '', order.unset_count ? order.unset_count + ' unnumbered' : '', order.gaps.length ? 'gaps' : ''].filter(Boolean).join(', ') + '. Save the order below to renumber.</p>';
    box.innerHTML = warn + '<ol class="bm2-order">' + members.map(function (m) {
      return '<li data-slug="' + esc(m.slug) + '"><span>' + esc(m.title || m.slug) + (m.status !== 'published' ? ' <em>(' + esc(m.status) + ')</em>' : '') + '</span>'
        + '<button type="button" class="bm2-btn bm2-btn--small bm2-btn--ghost" data-mv="-1" aria-label="Move up">&uarr;</button><button type="button" class="bm2-btn bm2-btn--small bm2-btn--ghost" data-mv="1" aria-label="Move down">&darr;</button></li>';
    }).join('') + '</ol><button type="button" class="bm2-btn bm2-btn--small" id="bm2-s-order">Save order</button>';
  }
  $('#bm2-s-members').addEventListener('click', function (e) {
    var mv = e.target.closest('[data-mv]');
    if (mv) { var li = mv.closest('li'), d = +mv.dataset.mv; if (d < 0 && li.previousElementSibling) li.parentNode.insertBefore(li, li.previousElementSibling); if (d > 0 && li.nextElementSibling) li.parentNode.insertBefore(li.nextElementSibling, li); return; }
    if (e.target.id === 'bm2-s-order') {
      var slugs = $$('#bm2-s-members li').map(function (li) { return li.dataset.slug; });
      run(e.target, function () { return api('reorder_series', { key: sEditing, slugs: slugs }); }, 'Order saved.').catch(function () {});
    }
  });
  $('#bm2-series').addEventListener('click', function (e) {
    var el = e.target.closest('[data-act]'); if (!el) return; e.preventDefault();
    var key = el.closest('tr').dataset.key;
    if (el.dataset.act === 'edit') run(el, function () { return api('get_series', { key: key }, { get: true }); }).then(function (j) {
      var s = j.series; sEditing = s.key; $('#bm2-series-h').textContent = 'Edit series';
      $('#bm2-s-title').value = s.title || ''; $('#bm2-s-key').value = s.key; $('#bm2-s-key').readOnly = true;
      $('#bm2-s-type').value = s.type || 'blog-series'; $('#bm2-s-desc').value = s.description || ''; $('#bm2-s-tier').value = s.access_tier_override ? 'free' : '';
      renderMembers(j.members || [], j.order);
    }).catch(function () {});
    if (el.dataset.act === 'del') IP.ask(el, 'Delete this series? Its posts are kept, just unlinked.', { yes: 'Delete', danger: true }).then(function (y) {
      if (y) run(el, function () { return api('delete_series', { key: key }); }).then(function () { clearSeries(); loadSeries(); }).catch(function () {});
    });
  });
  $('#bm2-s-new').addEventListener('click', clearSeries);
  $('#bm2-s-save').addEventListener('click', function () {
    var b = this;
    run(b, function () { return api('save_series', { key: sEditing || $('#bm2-s-key').value, title: $('#bm2-s-title').value, type: $('#bm2-s-type').value, description: $('#bm2-s-desc').value, access_tier_override: $('#bm2-s-tier').value }); }, 'Series saved.')
      .then(function (j) { sEditing = j.series.key; $('#bm2-s-key').value = j.series.key; $('#bm2-s-key').readOnly = true; loadSeries(); }).catch(function () {});
  });

  /* ── authors ───────────────────────────────────────────── */
  function loadAuthors() {
    return api('list_authors', {}, { get: true }).then(function (j) {
      state.authors = j.authors || []; fillPickers();
      var tb = $('#bm2-authors tbody'); if (!tb) return;
      tb.innerHTML = state.authors.length ? state.authors.map(function (a) {
        return '<tr data-key="' + esc(a.key) + '"><td><a href="#" data-act="edit">' + esc(a.name) + '</a><div class="bm2-mono bm2-dim">/blog/author/' + esc(a.key) + '</div></td><td>' + (a.type === 'brand' ? 'Brand' : 'Person')
          + '</td><td><button type="button" class="bm2-btn bm2-btn--small bm2-btn--danger" data-act="del">Delete</button></td></tr>';
      }).join('') : '<tr><td colspan="3">No authors yet. Posts can still carry an author name.</td></tr>';
    });
  }
  function clearAuthor() {
    $('#bm2-author-h').textContent = 'New author';
    ['#bm2-a-name', '#bm2-a-key', '#bm2-a-role', '#bm2-a-bio', '#bm2-a-about', '#bm2-a-avatar', '#bm2-a-links'].forEach(function (s) { $(s).value = ''; });
    $('#bm2-a-type').value = 'person'; $('#bm2-a-logo').checked = false; $('#bm2-a-key').readOnly = false;
  }
  $('#bm2-authors').addEventListener('click', function (e) {
    var el = e.target.closest('[data-act]'); if (!el) return; e.preventDefault();
    var key = el.closest('tr').dataset.key, a = state.authors.filter(function (x) { return x.key === key; })[0];
    if (el.dataset.act === 'edit' && a) {
      $('#bm2-author-h').textContent = 'Edit author';
      $('#bm2-a-name').value = a.name || ''; $('#bm2-a-key').value = a.key; $('#bm2-a-key').readOnly = true; $('#bm2-a-type').value = a.type || 'person';
      $('#bm2-a-role').value = a.role || ''; $('#bm2-a-bio').value = a.bio || ''; $('#bm2-a-about').value = a.about || ''; $('#bm2-a-avatar').value = a.avatar || '';
      $('#bm2-a-logo').checked = !!a.use_site_logo;
      $('#bm2-a-links').value = (a.links || []).map(function (l) { return l.label + ' | ' + l.url; }).join('\n');
    }
    if (el.dataset.act === 'del') IP.ask(el, 'Delete this author profile? Posts keep the author name; they just lose the profile.', { yes: 'Delete', danger: true }).then(function (y) {
      if (y) run(el, function () { return api('delete_author', { key: key }); }).then(function () { clearAuthor(); loadAuthors(); }).catch(function () {});
    });
  });
  $('#bm2-a-new').addEventListener('click', clearAuthor);
  $('#bm2-a-upload').addEventListener('click', function () { $('#bm2-a-file').click(); });
  $('#bm2-a-file').addEventListener('change', function () { upload(this, 'author', $('#bm2-a-avatar'), $('#bm2-a-upload')); });
  $('#bm2-a-save').addEventListener('click', function () {
    var links = $('#bm2-a-links').value.split('\n').map(function (l) { var p = l.split('|'); return { label: (p[0] || '').trim(), url: (p.slice(1).join('|') || '').trim() }; }).filter(function (l) { return l.label && l.url; });
    run(this, function () {
      return api('save_author', { key: $('#bm2-a-key').value, name: $('#bm2-a-name').value, type: $('#bm2-a-type').value, role: $('#bm2-a-role').value,
        bio: $('#bm2-a-bio').value, about: $('#bm2-a-about').value, avatar: $('#bm2-a-avatar').value, use_site_logo: $('#bm2-a-logo').checked, links: links });
    }, 'Author saved.').then(function (j) { $('#bm2-a-key').value = j.author.key; $('#bm2-a-key').readOnly = true; loadAuthors(); }).catch(function () {});
  });

  /* ── import & export (admin) ───────────────────────────── */
  var impJob = null;
  if ($('#bm2-imp-analyze')) {
    $('#bm2-imp-analyze').addEventListener('click', function () {
      var f = $('#bm2-imp-file').files[0], out = $('#bm2-imp-result'), b = this;
      if (!f) { note('Choose a file first.', 'error', b); return; }
      var fd = new FormData(); fd.append('file', f);
      run(b, function () { return api('import_analyze', fd); }).then(function (j) {
        impJob = j.job; out.hidden = false;
        out.textContent = 'Format: ' + j.format + '\nPosts: ' + j.posts + (j.drafts ? ' (' + j.drafts + ' drafts)' : '') + '\nAlready on this blog (will be skipped): ' + (j.collisions || 0) + (j.authors ? '\nAuthors: ' + j.authors : '') + (j.series ? '\nSeries: ' + j.series : '')
          + '\nPictures to copy: ' + (j.images || 0) + (j.warnings && j.warnings.length ? '\n\nNotes:\n- ' + j.warnings.join('\n- ') : '');
        $('#bm2-imp-commit').hidden = !j.posts;
      }).catch(function () { $('#bm2-imp-commit').hidden = true; });
    });
    $('#bm2-imp-commit').addEventListener('click', function () {
      var b = this, out = $('#bm2-imp-result');
      IP.ask(b, 'Import these posts now?', { yes: 'Import' }).then(function (y) {
        if (!y) return;
        run(b, function () { return api('import_commit', { job: impJob, keep_published: $('#bm2-imp-publish').checked, images: $('#bm2-imp-images').checked }); }, 'Import finished.').then(function (j) {
          out.textContent = 'Imported: ' + j.imported + '\nSkipped: ' + j.skipped + (j.failed ? '\nFailed: ' + j.failed : '') + (j.errors && j.errors.length ? '\n\nProblems:\n- ' + j.errors.join('\n- ') : '');
          b.hidden = true; impJob = null; loadPosts(); loadStatus(); loadSeries(); loadAuthors();
        }).catch(function () {});
      });
    });
  }

  /* ── settings (admin) ──────────────────────────────────── */
  function fillSettings() {
    var c = state.config; if (!$('#bm2-settings')) return;
    $('#bm2-c-title').value = c.blog_title || ''; $('#bm2-c-tagline').value = c.blog_tagline || ''; $('#bm2-c-desc').value = c.blog_description || '';
    $('#bm2-c-per').value = c.posts_per_page || 12; $('#bm2-c-hero').checked = !!c.hero_carousel; $('#bm2-c-hero-n').value = c.hero_count || 5;
    $('#bm2-c-feed').value = c.feed_items || 20; $('#bm2-c-tier').value = tierOf(c.default_access_tier); $('#bm2-c-engine').value = c.engine === 'off' ? 'off' : 'on';
    $('#bm2-c-readers').checked = !!c.readers_enabled; $('#bm2-c-signup-under').checked = c.signup_under_posts !== false;
    $('#bm2-c-signup-head').value = c.signup_heading || ''; $('#bm2-c-nl-sync').checked = c.newsletter_sync !== false;
    $('#bm2-c-notify').checked = !!c.publish_notify_enabled; $('#bm2-c-comments').checked = !!c.comments_enabled;
    $('#bm2-c-pod-comments').checked = c.podcast_comments !== false; $('#bm2-c-moderation').value = c.comment_moderation || 'first';
    if ($('#bm2-c-art-comments')) $('#bm2-c-art-comments').checked = !!c.article_comments;
    $('#bm2-c-cnotify').checked = !!c.comment_notify_owner; $('#bm2-c-cnotify-to').value = c.comment_notify_email || '';
    $('#bm2-c-dash-slot').value = c.dashboard_ad_slot === undefined ? 'home-break' : (c.dashboard_ad_slot || '');
    $('#bm2-c-market-head').value = c.dashboard_market_heading || ''; $('#bm2-c-market-text').value = c.dashboard_market_text || '';
    $('#bm2-c-market-codes').value = c.dashboard_market_shortcodes || '';
    $('#bm2-c-autosave').checked = !!c.autosave_enabled; $('#bm2-c-autosave-iv').value = String([30, 60, 120].indexOf(+c.autosave_interval) >= 0 ? +c.autosave_interval : 60);
  }
  if ($('#bm2-c-save')) $('#bm2-c-save').addEventListener('click', function () {
    var b = this, eng = $('#bm2-c-engine').value;
    var go = function () {
      run(b, function () {
        return api('save_config', { blog_title: $('#bm2-c-title').value, blog_tagline: $('#bm2-c-tagline').value, blog_description: $('#bm2-c-desc').value,
          posts_per_page: $('#bm2-c-per').value, hero_carousel: $('#bm2-c-hero').checked, hero_count: $('#bm2-c-hero-n').value,
          feed_items: $('#bm2-c-feed').value, default_access_tier: $('#bm2-c-tier').value, engine: eng,
          readers_enabled: $('#bm2-c-readers').checked, signup_under_posts: $('#bm2-c-signup-under').checked, signup_heading: $('#bm2-c-signup-head').value,
          newsletter_sync: $('#bm2-c-nl-sync').checked, publish_notify_enabled: $('#bm2-c-notify').checked, comments_enabled: $('#bm2-c-comments').checked,
          podcast_comments: $('#bm2-c-pod-comments').checked, comment_moderation: $('#bm2-c-moderation').value,
          article_comments: $('#bm2-c-art-comments') ? $('#bm2-c-art-comments').checked : undefined,   // absent where the Comments module owns it (left unchanged)
          comment_notify_owner: $('#bm2-c-cnotify').checked, comment_notify_email: $('#bm2-c-cnotify-to').value,
          dashboard_ad_slot: $('#bm2-c-dash-slot').value, dashboard_market_heading: $('#bm2-c-market-head').value,
          dashboard_market_text: $('#bm2-c-market-text').value, dashboard_market_shortcodes: $('#bm2-c-market-codes').value,
          autosave_enabled: $('#bm2-c-autosave').checked, autosave_interval: +$('#bm2-c-autosave-iv').value });
      }, 'Settings saved.').then(function (j) { state.config = j.config; loadStatus(); }).catch(function () {});
    };
    if (eng === 'off' && state.config.engine !== 'off') IP.ask(b, 'Turn the blog engine off? The site goes back to the old blog files; posts written here stop showing.', { yes: 'Turn off', danger: true }).then(function (y) { if (y) go(); });
    else go();
  });

  /* ── readers (admin) ───────────────────────────── */
  var readers = [];
  function loadReaders() {
    if (!$('#bm2-readers')) return;
    /* the newsletter → blog sync is a write, so it is a POST; the list itself is a plain read */
    api('readers_sync', {}).catch(function () {}).then(function (sy) { return api('readers_list', {}, { get: true }).then(function (j) { j.sync = sy && sy.sync; return j; }); }).then(function (j) {
      readers = j.readers || [];
      var n = j.newsletter || {}, c = j.config || {};
      var act = readers.filter(function (r) { return r.status === 'active'; }).length, subs = readers.filter(function (r) { return r.status === 'active' && r.subscribed && !r.banned; }).length;
      $('#bm2-r-summary').textContent = readers.length + ' readers · ' + act + ' confirmed · ' + subs + ' get new posts' + (c.readers_enabled ? '' : ' · SIGN-UP IS OFF (Settings → Readers)');
      $('#bm2-r-nl').textContent = n.adapter === 'none' ? 'This site has no Newsletter module: the blog keeps its own readers.'
        : 'Newsletter' + (n.list_name ? ' “' + n.list_name + '”' : '') + ': ' + (n.sync ? 'linked both ways' : 'NOT linked (Settings)') + (n.active != null ? ' · ' + n.active + ' active subscribers' : '')
          + (j.sync && (j.sync.added || j.sync.confirmed) ? ' · just added ' + (j.sync.added || 0) + ' from the newsletter, confirmed ' + (j.sync.confirmed || 0) : '')
          + (n.mail_ready ? '' : ' · email sending is not set up (Amazon SES), so emails use the site mailer');
      paintReaders(); paintOutbox(j.outbox || []);
    }).catch(function (e) { $('#bm2-r-summary').textContent = 'Could not load: ' + e.message; });
  }
  function paintReaders() {
    var q = ($('#bm2-r-filter').value || '').toLowerCase(), tb = $('#bm2-readers tbody');
    var rows = readers.filter(function (r) { return !q || (r.email + ' ' + r.name).toLowerCase().indexOf(q) >= 0; });
    if (!rows.length) { tb.innerHTML = '<tr><td colspan="6">' + (readers.length ? 'No reader matches.' : 'No readers yet.') + '</td></tr>'; return; }
    tb.innerHTML = rows.map(function (r) {
      var st = r.banned ? 'Banned' : (r.status === 'active' ? 'Confirmed' : 'Not confirmed yet');
      return '<tr data-id="' + esc(r.id) + '"><td><b>' + esc(r.email) + '</b>' + (r.name ? '<br><small>' + esc(r.name) + '</small>' : '') + '<br><small>via ' + esc(r.source || '?') + '</small></td>'
        + '<td>' + st + '</td><td class="bm2-hide-sm">' + (r.subscribed ? 'On' : 'Off') + '</td><td class="bm2-hide-sm">' + esc(fmtDate(r.created_at)) + '</td>'
        + '<td class="bm2-hide-sm">' + r.comments + '</td><td class="bm2-actions">'
        + '<button type="button" class="bm2-btn bm2-btn--small" data-r="ban">' + (r.banned ? 'Un-ban' : 'Ban') + '</button> '
        + '<button type="button" class="bm2-btn bm2-btn--small bm2-btn--danger" data-r="remove">Remove</button></td></tr>';
    }).join('');
  }
  if ($('#bm2-readers')) {
    $('#bm2-r-filter').addEventListener('input', paintReaders);
    $('#bm2-readers').addEventListener('click', function (e) {
      var b = e.target.closest('button[data-r]'); if (!b) return;
      var id = b.closest('tr').dataset.id, r = readers.filter(function (x) { return x.id === id; })[0]; if (!r) return;
      if (b.dataset.r === 'remove') {
        IP.ask(b, 'Remove ' + r.email + '? Their account and their comments are deleted; the newsletter is not changed.', { yes: 'Remove', danger: true }).then(function (y) {
          if (y) run(b, function () { return api('reader_remove', { id: id }); }, 'Removed.').then(function () { loadReaders(); }).catch(function () {});
        });
      } else if (r.banned) {
        run(b, function () { return api('reader_ban', { id: id, ban: false }); }, 'Ban lifted.').then(function () { loadReaders(); }).catch(function () {});
      } else {
        IP.ask(b, 'Ban ' + r.email + '? They are signed out; anything they post later is dropped without telling them. Their comments waiting for approval are deleted.', { yes: 'Ban', danger: true }).then(function (y) {
          if (y) run(b, function () { return api('reader_ban', { id: id, ban: true, delete_pending: true }); }, 'Banned.').then(function () { loadReaders(); }).catch(function () {});
        });
      }
    });
    $('#bm2-r-send').addEventListener('click', function () {
      var b = this; run(b, function () { return api('notify_run', {}); }).then(function (j) { var r = j.run || {}; note('Sent ' + (r.sent || 0) + (r.failed ? ', ' + r.failed + ' failed' : '') + (r.left ? ', ' + r.left + ' still to go' : '') + '.', 'ok', b); paintOutbox(j.outbox || []); }).catch(function () {});
    });
  }
  function paintOutbox(rows) {
    var box = $('#bm2-r-outbox-box'); if (!box) return;
    box.hidden = !rows.length;
    $('#bm2-r-outbox').innerHTML = rows.map(function (o) {
      return '<p><b>' + esc(o.title || o.slug) + '</b>: ' + o.sent + ' of ' + o.to + ' sent' + (o.failed ? ', ' + o.failed + ' not sent' : '') + (o.done ? ' · done' : ' · sending') + (o.stopped ? ' (' + esc(o.stopped) + ')' : '') + '</p>';
    }).join('');
  }

  /* ── comments (staff + admin) ──────────────────── */
  var comments = [], canBan = false;
  function loadComments() {
    api('comments_list', { status: $('#bm2-cm-filter').value, type: $('#bm2-cm-type') ? $('#bm2-cm-type').value : '' }, { get: true }).then(function (j) {
      comments = j.comments || []; canBan = !!j.can_ban;
      var c = j.config || {};
      $('#bm2-cm-summary').textContent = (j.pending || 0) + ' waiting for approval'
        + (!c.readers_enabled ? ' · READERS ARE OFF (Settings)' : (!c.comments_enabled ? ' · COMMENTS ARE OFF (Settings)' : ''));
      var t = $('#bm2-tab-comments'); if (t) t.textContent = 'Comments' + (j.pending ? ' (' + j.pending + ')' : '');
      paintComments();
      loadStatus().catch(function () {});   // the header's badges follow approvals and deletions
    }).catch(function (e) { $('#bm2-cm-summary').textContent = 'Could not load: ' + e.message; });
  }
  var REASON = { first_comment: 'first comment', moderation: 'all comments are held', links: 'many links' };
  function paintComments() {
    var box = $('#bm2-comments-list');
    if (!comments.length) { box.innerHTML = '<p class="bm2-hint">Nothing here.</p>'; return; }
    box.innerHTML = comments.map(function (c, i) {
      return '<article class="bm2-cm" data-i="' + i + '"><header><b>' + esc(c.name) + '</b> <small>' + esc(c.email) + (c.banned ? ' · banned' : '') + '</small><br>'
        + '<small>on ' + (c.url ? '<a href="' + esc(c.url) + '" target="_blank" rel="noopener">' + esc(c.label || c.title) + '</a>' : esc(c.label || c.title)) + ' · ' + esc(new Date(c.at * 1000).toLocaleString())
        + (c.status === 'pending' ? ' · <b>waiting</b>' + (REASON[c.reason] ? ' (' + REASON[c.reason] + ')' : '') : '') + '</small></header>'
        + '<p class="bm2-cm-body"></p><div class="bm2-bar">'
        + (c.status === 'pending' ? '<button type="button" class="bm2-btn bm2-btn--small bm2-btn--primary" data-c="approve">Approve</button>' : '')
        + '<button type="button" class="bm2-btn bm2-btn--small bm2-btn--danger" data-c="delete">Delete</button>'
        + (canBan && !c.banned ? '<button type="button" class="bm2-btn bm2-btn--small" data-c="ban">Ban this reader</button>' : '') + '</div></article>';
    }).join('');
    $$('.bm2-cm', box).forEach(function (a) { $('.bm2-cm-body', a).textContent = comments[+a.dataset.i].body; });   // as text, never HTML
  }
  if ($('#bm2-comments-list')) {
    $('#bm2-cm-filter').addEventListener('change', loadComments);
    if ($('#bm2-cm-type')) $('#bm2-cm-type').addEventListener('change', loadComments);
    $('#bm2-comments-list').addEventListener('click', function (e) {
      var b = e.target.closest('button[data-c]'); if (!b) return;
      var c = comments[+b.closest('.bm2-cm').dataset.i]; if (!c) return;
      if (b.dataset.c === 'approve') run(b, function () { return api('comment_moderate', { key: c.key, id: c.id, act: 'approve' }); }, 'Approved.').then(loadComments).catch(function () {});
      else if (b.dataset.c === 'delete') IP.ask(b, 'Delete this comment?', { yes: 'Delete', danger: true }).then(function (y) {
        if (y) run(b, function () { return api('comment_moderate', { key: c.key, id: c.id, act: 'delete' }); }, 'Deleted.').then(loadComments).catch(function () {});
      });
      else if (b.dataset.c === 'ban') IP.ask(b, 'Ban ' + (c.email || c.name) + '? They are signed out; what they post later is dropped without telling them; their comments waiting for approval are deleted.', { yes: 'Ban', danger: true }).then(function (y) {
        if (y) run(b, function () { return api('reader_ban', { id: c.rid, ban: true, delete_pending: true }); }, 'Banned.').then(loadComments).catch(function () {});
      });
    });
  }
  /* ── deep links ──
     #posts · #new (a new post) · #comments · #comments/pending · #comments/approved · #comments/all · #settings …
     A tab this role does not have (staff: no Settings) is ignored. Runs after boot, so Settings has its config. */
  function route(anchor) {
    var m = /^#([a-z]+)(?:\/([a-z]+))?$/.exec(location.hash || ''); if (!m) return;
    var tab = m[1], sub = m[2] || '';
    var a = anchor && anchor.nodeType === 1 ? anchor : null;
    if (tab === 'new') { showTab('posts'); if ($('#bm2-editor').hidden) openEditor('', $('#bm2-new')); return; }
    if (tab === 'posts') {   // Posts = the list, always (#posts/draft|scheduled|published filters it)
      if (/^(draft|scheduled|published)$/.test(sub)) { $('#bm2-filter-status').value = sub; renderPosts(); }
      goPosts(a); return;
    }
    var t = $('#bm2-tab-' + tab); if (!t) return;
    if (tab === 'comments' && /^(pending|approved|all)$/.test(sub)) $('#bm2-cm-filter').value = sub === 'all' ? '' : sub;
    showTab(tab); if (!a) t.focus();
  }
  window.addEventListener('hashchange', function () { route(null); });

  /* ── style guide: styleguide.php in an iframe, loaded the first time the tab opens ── */
  function guideDoc() { var f = $('#bm2-guide-frame'); try { return f && f.contentDocument; } catch (e) { return null; } }
  function guideNotes(on) {
    var b = $('#bm2-guide-notes'), d = guideDoc();
    if (b) { b.setAttribute('aria-pressed', on ? 'true' : 'false'); b.textContent = on ? 'Notes: on' : 'Notes: off'; }
    if (d && d.documentElement) d.documentElement.classList.toggle('bm-sg-plain', !on);
  }
  function loadGuide() {
    var f = $('#bm2-guide-frame');
    if (!f || f.getAttribute('src')) return;
    f.addEventListener('load', function () { guideNotes($('#bm2-guide-notes').getAttribute('aria-pressed') !== 'false'); });
    f.setAttribute('src', f.dataset.src);
  }
  if ($('#bm2-guide-frame')) {
    $$('[data-guide-width]').forEach(function (b) {
      b.addEventListener('click', function () {
        $$('[data-guide-width]').forEach(function (x) { x.setAttribute('aria-pressed', x === b ? 'true' : 'false'); });
        $('#bm2-guide-stage').classList.toggle('is-phone', b.dataset.guideWidth !== 'full');
      });
    });
    $('#bm2-guide-notes').addEventListener('click', function () { guideNotes(this.getAttribute('aria-pressed') === 'false'); });
  }

  /* ── boot ──────────────────────────────────────────────── */
  if (!IP) { $('#bm2-status').textContent = 'The page did not load completely (in-place controls missing). Reload the page.'; return; }
  Promise.all([loadStatus(), loadSeries(), loadAuthors()]).then(loadPosts).catch(function (e) { $('#bm2-status').textContent = 'Could not load: ' + e.message; }).then(function () { route(null); });
  /* the sticky editor bar and the editor toolbar sit under the sticky header (its height varies with wrap) */
  var head = $('#bm2-head'), app = $('#bm2-app');
  var actbar = $('#bm2-actbar');
  function headSize() {
    if (!head || !app) return;
    app.style.setProperty('--bm2-head-h', Math.ceil(head.getBoundingClientRect().height) + 'px');
    if (actbar) app.style.setProperty('--bm2-act-h', Math.ceil(actbar.getBoundingClientRect().height) + 'px');
  }
  headSize();
  if (window.ResizeObserver && head) { var ro = new ResizeObserver(headSize); ro.observe(head); if (actbar) ro.observe(actbar); } else window.addEventListener('resize', headSize);
  /* Editor library licences, an in-page box (no browser popup) */
  (function () {
    var dlg = document.getElementById('bm2-licences'), open = document.getElementById('bm2-licences-open'), close = document.getElementById('bm2-licences-close');
    if (!dlg || !open || typeof dlg.showModal !== 'function') { if (open) open.hidden = true; return; }
    open.addEventListener('click', function () { dlg.showModal(); if (close) close.focus(); });
    if (close) close.addEventListener('click', function () { dlg.close(); });
    dlg.addEventListener('click', function (e) { if (e.target === dlg) dlg.close(); });   // a click on the dimmed backdrop closes it
    dlg.addEventListener('close', function () { open.focus(); });
  })();
})();
