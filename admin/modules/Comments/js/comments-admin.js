/* Developed for & licensed to Brightborn Group for Luminal CMS by Tim Morgan & Morphient AI */
/**
 * Luminal CMS — Comments: the admin page script
 * @file /admin/modules/Comments/js/comments-admin.js
 *
 * The queue goes through BlogManager's blog_api.php (one queue for the whole site); settings and page threads through
 * this module's api.php. No browser popups: InPlace (/js/inplace-ui.js) turns the pressed button into "Processing…"
 * and asks its questions where the click was. Text from members is always set as text, never as HTML.
 */
(function () {
  'use strict';
  var app = document.getElementById('cmt-app');
  if (!app || app.getAttribute('data-blog') !== '1') return;
  var CSRF = app.getAttribute('data-csrf') || '', ROLE = app.getAttribute('data-role') || 'staff';
  var IP = window.InPlace;
  function $(s, r) { return (r || document).querySelector(s); }
  function $$(s, r) { return Array.prototype.slice.call((r || document).querySelectorAll(s)); }
  function el(t, c, x) { var e = document.createElement(t); if (c) e.className = c; if (x !== undefined && x !== null) e.textContent = x; return e; }
  function btn(t, c) { var b = el('button', 'cmt-btn' + (c ? ' ' + c : ''), t); b.type = 'button'; return b; }
  function req(url, body) {
    var o = { credentials: 'same-origin', headers: { Accept: 'application/json' } };
    if (body) { o.method = 'POST'; o.headers['Content-Type'] = 'application/json'; o.headers['X-CSRF-Token'] = CSRF; o.body = JSON.stringify(body); }
    return fetch(url, o).then(function (r) { return r.json().catch(function () { return { ok: false, error: 'The site answered with an error (' + r.status + ').' }; }); })
      .catch(function () { return { ok: false, error: 'No answer from the site. Please try again.' }; });
  }
  var BLOG = '/admin/modules/BlogManager/blog_api.php', MINE = '/admin/modules/Comments/api.php';
  function busy(b) { if (IP) return IP.busy(b); b.disabled = true; var t = b.textContent; b.textContent = 'Processing…'; return function () { b.disabled = false; b.textContent = t; }; }
  function ask(b, q, o) { return IP ? IP.ask(b, q, o) : Promise.resolve(false); }   // no InPlace: fail closed, never a popup
  function say(anchor, msg, kind) { if (IP) IP.say(anchor, msg, { kind: kind || 'info', timeout: kind === 'error' ? 0 : 4000 }); }
  function when(t) { try { return new Date(t * 1000).toLocaleString(); } catch (e) { return ''; } }

  /* ── tabs + deep links ── */
  function show(tab) {
    $$('.cmt-tabs [role=tab]').forEach(function (t) { t.setAttribute('aria-selected', t.getAttribute('data-tab') === tab ? 'true' : 'false'); });
    $$('.cmt-pane').forEach(function (p) { p.hidden = p.id !== 'cmt-pane-' + tab; });
  }
  $$('.cmt-tabs [role=tab]').forEach(function (t) { t.addEventListener('click', function () { show(t.getAttribute('data-tab')); history.replaceState(null, '', '#' + t.getAttribute('data-tab')); }); });
  var h = (location.hash || '').slice(1);
  if (/^(pending|approved|all)$/.test(h)) { $('#cmt-f-status').value = h === 'all' ? '' : h; show('queue'); }
  else if ($('#cmt-pane-' + h)) show(h);

  /* ── the queue ── */
  var rows = [], canBan = false;
  var REASON = { first_comment: 'first comment', moderation: 'every comment is held', links: 'many links', short_link: 'a link shortener', word: 'a listed word', shouting: 'mostly capitals', repeats: 'repeated characters' };
  function loadQueue() {
    var q = '?action=comments_list&status=' + encodeURIComponent($('#cmt-f-status').value) + '&type=' + encodeURIComponent($('#cmt-f-type').value);
    return req(BLOG + q).then(function (j) {
      if (!j.ok) { $('#cmt-list').textContent = ''; $('#cmt-list').append(el('p', 'cmt-warn', j.error || 'Could not load.')); return; }
      rows = j.comments || []; canBan = !!j.can_ban;
      $('#cmt-q-summary').textContent = (j.pending || 0) + ' waiting for approval';
      $('#cmt-tab-queue').textContent = 'Queue' + (j.pending ? ' (' + j.pending + ')' : '');
      paint();
    });
  }
  function paint() {
    var box = $('#cmt-list'); box.textContent = '';
    if (!rows.length) { box.append(el('p', 'cmt-hint', 'Nothing here.')); return; }
    rows.forEach(function (c) {
      var a = el('article', 'cmt-item' + (c.status === 'pending' ? ' cmt-item--held' : ''));
      var head = el('header');
      head.append(el('b', '', c.name || 'Member'));
      head.append(el('small', '', ' ' + (c.email || '') + (c.banned ? ' · banned' : '')));
      var line = el('div', 'cmt-meta');
      line.append(document.createTextNode('on '));
      if (c.url) { var l = el('a', '', c.label || c.title); l.href = c.url + (c.status === 'approved' ? '#c-' + c.id : ''); l.target = '_blank'; l.rel = 'noopener'; line.append(l); }
      else line.append(document.createTextNode(c.label || c.title || ''));
      line.append(document.createTextNode(' · ' + when(c.at)));
      if (c.re) line.append(document.createTextNode(' · reply to ' + c.re));
      if (c.status === 'pending') { var w = el('b', 'cmt-held', ' · waiting'); line.append(w); if (REASON[c.reason]) line.append(document.createTextNode(' (' + REASON[c.reason] + ')')); }
      var body = el('p', 'cmt-body', c.body);
      var bar = el('div', 'cmt-bar');
      if (c.status === 'pending') { var ap = btn('Approve', 'cmt-btn--primary'); ap.addEventListener('click', function () { moderate(ap, c, 'approve'); }); bar.append(ap); }
      var del = btn('Delete', 'cmt-btn--danger'); del.addEventListener('click', function () { ask(del, 'Delete this comment?' + (c.status === 'approved' ? ' Replies under it stay, under "Comment removed".' : ''), { yes: 'Delete', danger: true }).then(function (y) { if (y) moderate(del, c, 'delete'); }); });
      bar.append(del);
      if (canBan && !c.banned) {
        var ban = btn('Ban this member'); ban.addEventListener('click', function () {
          ask(ban, 'Ban ' + (c.email || c.name) + '? They are signed out; what they post later is dropped without telling them; their comments waiting for approval are deleted.', { yes: 'Ban', danger: true }).then(function (y) {
            if (!y) return; var done = busy(ban);
            req(BLOG, { action: 'reader_ban', id: c.rid, ban: true, delete_pending: true }).then(function (r) { done(); if (!r.ok) say(ban, r.error || 'It could not be done.', 'error'); else loadQueue(); });
          });
        }); bar.append(ban);
      }
      head.append(line); a.append(head, body, bar); box.append(a);
    });
  }
  function moderate(b, c, act) {
    var done = busy(b);
    req(BLOG, { action: 'comment_moderate', key: c.key, id: c.id, act: act }).then(function (r) {
      done();
      if (!r.ok) { say(b, r.error || 'It could not be done.', 'error'); return; }
      loadQueue();
      $('#cmt-status').textContent = act === 'approve' ? 'Approved.' : 'Deleted.';
    });
  }
  $('#cmt-f-status').addEventListener('change', loadQueue);
  $('#cmt-f-type').addEventListener('change', loadQueue);

  /* ── settings + threads ── */
  var STATE = { open: 'Open', closed: 'Closed', off: 'Hidden' };
  function paintThreads(list) {
    var box = $('#cmt-threads'); box.textContent = '';
    if (!list.length) { box.append(el('p', 'cmt-hint', 'No page threads yet.')); return; }
    list.forEach(function (t) {
      var a = el('article', 'cmt-item'), head = el('header');
      var l = el('a', '', t.title || t.page || t.key); l.href = t.page || '/'; l.target = '_blank'; l.rel = 'noopener';
      head.append(l, el('small', '', ' · ' + (t.scope === 'block' ? 'follows its block' : 'this page') + ' · ' + t.approved + ' approved, ' + t.pending + ' waiting · ' + STATE[t.state]));
      var bar = el('div', 'cmt-bar');
      ['open', 'closed', 'off'].forEach(function (s) {
        if (s === t.state) return;
        var b = btn(s === 'open' ? 'Open it' : (s === 'closed' ? 'Close it' : 'Hide it'), s === 'off' ? 'cmt-btn--danger' : '');
        b.addEventListener('click', function () {
          var go = function () { var done = busy(b); req(MINE, { action: 'thread_state', key: t.key, state: s }).then(function (r) { done(); if (!r.ok) say(b, r.error, 'error'); else paintThreads(r.threads || []); }); };
          if (s === 'off') ask(b, 'Hide this thread and its comments from the page?', { yes: 'Hide' }).then(function (y) { if (y) go(); }); else go();
        });
        bar.append(b);
      });
      a.append(head, el('p', 'cmt-hint', t.key), bar); box.append(a);
    });
  }
  function fill(j) {
    var f = $('#cmt-settings'); if (!f) return;
    var c = j.config || {};
    ['enabled', 'articles', 'pages', 'reply_notify', 'notify_held'].forEach(function (k) { f.elements[k].checked = !!c[k]; });
    f.elements.min_seconds.value = c.min_seconds; f.elements.max_depth.value = String(c.max_depth);
    f.elements.owner_email.value = c.owner_email || ''; f.elements.blocklist.value = (c.blocklist || []).join('\n');
    if (j.moderation) f.elements.comment_moderation.value = j.moderation;
    var m = j.mail === 'newsletter' ? 'Email goes out through the Newsletter sender.' : (j.mail === 'site' ? 'Email goes out through the site mailer: send yourself a code once to check it arrives.' : 'No mailer is set up here: members cannot get their sign-in code.');
    $('#cmt-mail-line').textContent = m + (j.owner_fallback ? ' Held-comment emails go to ' + j.owner_fallback + '.' : ' Held-comment emails: no address yet.');
  }
  function loadMine() {
    return req(MINE + '?action=get').then(function (j) {
      if (!j.ok) { $('#cmt-status').textContent = j.error || 'Could not load.'; return; }
      var c = j.config || {};
      $('#cmt-status').textContent = !c.enabled ? 'Comments are OFF on this site (Settings).' : ((c.articles ? 'On under every article' : 'Not under articles') + (c.pages ? ' · [[comments]] on' : ' · [[comments]] off'));
      paintThreads(j.threads || []); fill(j);
    });
  }
  var sf = $('#cmt-settings');
  if (sf && ROLE === 'admin') sf.addEventListener('submit', function (e) {
    e.preventDefault();
    var b = sf.querySelector('button[type=submit]'), done = busy(b), f = sf.elements;
    var body = { action: 'save_config', enabled: f.enabled.checked, articles: f.articles.checked, pages: f.pages.checked, reply_notify: f.reply_notify.checked,
      notify_held: f.notify_held.checked, owner_email: f.owner_email.value.trim(), min_seconds: +f.min_seconds.value || 0, max_depth: +f.max_depth.value || 4,
      blocklist: f.blocklist.value, comment_moderation: f.comment_moderation.value };
    req(MINE, body).then(function (r) {
      done();
      $('#cmt-s-msg').textContent = r.ok ? 'Saved.' : (r.error || 'It could not be saved.');
      $('#cmt-s-msg').setAttribute('data-kind', r.ok ? 'ok' : 'error');
      if (r.ok) loadMine();
    });
  });
  loadMine(); loadQueue();
})();
