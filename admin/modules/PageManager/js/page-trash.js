/* Page Manager: Trash panel + "Moved to Trash / Undo".
   - Trash button (admins): a list of deleted pages with a filter, Preview, Restore and Delete for good.
   - After any delete: the card's place shows "Moved to Trash" with an Undo button right there (window.PMTrash.moved).
   Rules kept: no browser popups (questions and results appear where the button was), a pressed button turns into
   "Processing…" in place, every piece of text from the server is set with textContent (never innerHTML).
   Needs window.PMT = { api, admin, count } (printed by PageManager.php). */
(function () {
  'use strict';
  var CFG = window.PMT || null;
  if (!CFG) return;

  var root = null, listEl = null, statusEl = null, filterEl = null, countEl = null, openBtn = null, items = [], dirty = false, loaded = false;

  function el(tag, cls, text, id) {
    var n = document.createElement(tag);
    if (cls) n.className = cls;
    if (text != null) n.textContent = text;
    if (id) n.id = id;
    return n;
  }
  function btn(label, cls, title) {
    var b = el('button', 'pmt-btn' + (cls ? ' ' + cls : ''), label);
    b.type = 'button';
    if (title) b.title = title;
    return b;
  }
  function IP() { return window.InPlace || null; }

  function call(action, data, method) {
    var url = CFG.api, opt = { credentials: 'same-origin', headers: { 'Accept': 'application/json' } };
    var p = new URLSearchParams(Object.assign({ action: action }, data || {}));
    if (method === 'GET') { url += '?' + p.toString(); }
    else { opt.method = 'POST'; opt.body = p; }
    return fetch(url, opt).then(function (r) {
      return r.text().then(function (t) {
        var j = null; try { j = JSON.parse(t); } catch (e) { /* not JSON */ }
        if (!j) return { ok: false, error: r.status === 401 ? 'You were signed out. Reload the page and sign in again.' : 'The server sent an unexpected answer (' + r.status + ').' };
        if (!j.ok && !j.error) j.error = 'Something went wrong (' + r.status + ').';
        j._status = r.status;
        return j;
      });
    }).catch(function () { return { ok: false, error: 'Could not reach the server. Check your connection and try again.' }; });
  }

  /* an in-place "Processing…" for one button; returns a function that puts it back */
  function busy(b, text) {
    var was = b.textContent, dis = b.disabled;
    b.disabled = true; b.setAttribute('aria-busy', 'true'); b.classList.add('is-busy'); b.textContent = text || 'Processing…';
    return function () { b.disabled = dis; b.removeAttribute('aria-busy'); b.classList.remove('is-busy'); b.textContent = was; };
  }

  /* the "are you sure" that stays where the button was. InPlace when the page has it, else a small built-in twin */
  function ask(anchor, question, yes) {
    var ip = IP();
    if (ip && ip.ask) return ip.ask(anchor, question, { yes: yes, danger: true });
    return new Promise(function (resolve) {
      var box = el('span', 'pmt-ask'), q = el('span', 'pmt-ask-q', question), y = btn(yes, 'pmt-danger'), n = btn('Cancel');
      box.setAttribute('role', 'group'); box.appendChild(q); box.appendChild(y); box.appendChild(n);
      anchor.style.display = 'none'; anchor.parentNode.insertBefore(box, anchor);
      function end(v) { box.remove(); anchor.style.display = ''; resolve(v); }
      y.addEventListener('click', function () { end(true); });
      n.addEventListener('click', function () { end(false); });
    });
  }

  function setCount(n) {
    CFG.count = Math.max(0, n);
    var c = document.getElementById('pmt-count'); if (c) c.textContent = String(CFG.count);
    if (countEl) countEl.textContent = '(' + CFG.count + ')';
  }

  /* ───────────────────────── after a delete: "Moved to Trash" + Undo ───────────────────────── */
  function moved(o) {
    o = o || {};
    var result = o.result || {}, card = o.card || null, title = o.title || o.slug || 'The page';
    var ghost = el('div', 'pmt-ghost', null, 'pmt-ghost-' + String(o.slug || '').replace(/[^A-Za-z0-9_-]/g, ''));
    ghost.setAttribute('role', 'status');
    var msg = el('span', 'pmt-ghost-msg');
    msg.appendChild(el('strong', 'pmt-ghost-title', '\u201C' + title + '\u201D'));
    msg.appendChild(document.createTextNode(' \u2014 Moved to Trash.'));
    ghost.appendChild(msg);
    var extra = el('span', 'pmt-ghost-extra');
    if (result.was_home) extra.textContent = ' This was the home page. The site has no home page until you Undo or pick another.';
    if (result.warnings && result.warnings.length) extra.textContent += ' ' + result.warnings.join(' ');
    if (extra.textContent) ghost.appendChild(extra);
    var undo = btn('Undo', 'pmt-undo-btn', 'Put the page back, including its place in the menu');
    var x = btn('\u00D7', 'pmt-ghost-x', 'Dismiss'); x.setAttribute('aria-label', 'Dismiss');
    ghost.appendChild(undo); ghost.appendChild(x);
    if (card && card.parentNode) card.replaceWith(ghost);
    else { var grid = document.getElementById('pm-cards-grid'); if (grid) grid.insertBefore(ghost, grid.firstChild); else document.body.appendChild(ghost); }
    setCount(CFG.count + 1); loaded = false;
    try { if (typeof window.pmRecount === 'function') window.pmRecount(); } catch (e) { /* counts are cosmetic */ }
    x.addEventListener('click', function () { ghost.remove(); });
    undo.addEventListener('click', function () {
      var done = busy(undo, 'Processing…');
      call('undo', { folder: result.moved_to || '' }).then(function (r) {
        if (r.ok) {
          setCount(CFG.count - 1);
          if (card) { ghost.replaceWith(card); } else { ghost.textContent = ''; ghost.appendChild(el('span', 'pmt-ghost-msg', 'Put back. Reload the page list to see it.')); }
          try { if (typeof window.pmRecount === 'function') window.pmRecount(); } catch (e) { /* cosmetic */ }
          if (card) { var n = el('div', 'pmt-flash', 'Put back' + (r.menu && r.menu.mode && r.menu.mode !== 'already' ? ' (and in the menu where it was)' : '') + '.', 'pmt-flash'); n.setAttribute('role', 'status'); card.appendChild(n); setTimeout(function () { n.remove(); }, 4000); }
        } else {
          done();
          var err = ghost.querySelector('.pmt-ghost-err') || el('span', 'pmt-ghost-err'); err.textContent = ' ' + r.error; ghost.insertBefore(err, undo);
        }
      });
    });
    return ghost;
  }

  /* ───────────────────────── the Trash panel ───────────────────────── */
  function build() {
    root = document.getElementById('pmt-root');
    if (!root) return false;
    if (root.parentNode !== document.body) document.body.appendChild(root);   // out of any transformed ancestor, so the overlay covers the whole window
    root.textContent = '';
    root.classList.add('pmt-overlay');
    root.setAttribute('role', 'dialog'); root.setAttribute('aria-modal', 'true'); root.setAttribute('aria-labelledby', 'pmt-title');
    var panel = el('div', 'pmt-panel', null, 'pmt-panel');
    var head = el('div', 'pmt-head', null, 'pmt-head');
    var h = el('div', 'pmt-title', 'Trash ', 'pmt-title'); h.setAttribute('role', 'heading'); h.setAttribute('aria-level', '2'); countEl = el('span', 'pmt-title-count', '(' + CFG.count + ')'); h.appendChild(countEl);
    var close = btn('Close', 'pmt-close', 'Close the Trash'); close.id = 'pmt-close';
    head.appendChild(h); head.appendChild(close);
    var help = el('p', 'pmt-help', 'Pages you deleted. Nothing here is removed by itself. Restore puts a page back exactly as it was; Delete for good removes one page forever.', 'pmt-help');
    var tools = el('div', 'pmt-tools', null, 'pmt-tools');
    filterEl = el('input', 'pmt-filter', null, 'pmt-filter'); filterEl.type = 'search'; filterEl.placeholder = 'Filter by title, address or date'; filterEl.setAttribute('aria-label', 'Filter trashed pages'); filterEl.autocomplete = 'off';
    tools.appendChild(filterEl);
    statusEl = el('div', 'pmt-status', '', 'pmt-status'); statusEl.setAttribute('role', 'status'); statusEl.setAttribute('aria-live', 'polite');
    listEl = el('div', 'pmt-list', null, 'pmt-list');
    panel.appendChild(head); panel.appendChild(help); panel.appendChild(tools); panel.appendChild(statusEl); panel.appendChild(listEl);
    root.appendChild(panel);
    close.addEventListener('click', closePanel);
    root.addEventListener('mousedown', function (e) { if (e.target === root) closePanel(); });
    filterEl.addEventListener('input', applyFilter);
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && !e.defaultPrevented && root && !root.hidden) closePanel(); });
    return true;
  }

  function openPanel() {
    if (!root && !build()) return;
    root.hidden = false; root.setAttribute('aria-hidden', 'false'); document.body.classList.add('pmt-open');
    load();
    setTimeout(function () { try { filterEl.focus(); } catch (e) { /* hidden */ } }, 30);
  }
  function closePanel() {
    if (!root) return;
    root.hidden = true; root.setAttribute('aria-hidden', 'true'); document.body.classList.remove('pmt-open');
    if (dirty) { location.reload(); return; }   // a page came back: refresh the page cards
    if (openBtn) try { openBtn.focus(); } catch (e) { /* gone */ }
  }

  function say(text, kind) { statusEl.textContent = text || ''; statusEl.className = 'pmt-status' + (kind ? ' is-' + kind : ''); }

  function load() {
    say('Loading the Trash…');
    call('list', {}, 'GET').then(function (r) {
      if (!r.ok) { listEl.textContent = ''; say(r.error, 'error'); return; }
      items = r.items || []; loaded = true; setCount(items.length); say('');
      render();
    });
  }

  function render() {
    listEl.textContent = '';
    if (!items.length) { listEl.appendChild(el('p', 'pmt-empty', 'The Trash is empty.', 'pmt-empty')); return; }
    items.forEach(function (it) { listEl.appendChild(row(it)); });
    listEl.appendChild(el('p', 'pmt-nomatch', 'No trashed page matches that filter.', 'pmt-nomatch')).hidden = true;
    applyFilter();
  }

  function applyFilter() {
    var q = (filterEl.value || '').trim().toLowerCase(), shown = 0;
    listEl.querySelectorAll('.pmt-row').forEach(function (r) {
      var hit = !q || (r.getAttribute('data-search') || '').indexOf(q) !== -1;
      r.hidden = !hit; if (hit) shown++;
    });
    var nm = document.getElementById('pmt-nomatch'); if (nm) nm.hidden = !(q && !shown);
  }

  function badge(text, cls) { return el('span', 'pmt-badge ' + (cls || ''), text); }

  function row(it) {
    var r = el('article', 'pmt-row');
    r.setAttribute('data-folder', it.folder);
    r.setAttribute('data-search', [it.title, it.slug, it.when, it.folder].join(' ').toLowerCase());
    var main = el('div', 'pmt-row-main');
    var ttl = el('div', 'pmt-row-title', it.title); ttl.setAttribute('role', 'heading'); ttl.setAttribute('aria-level', '3'); main.appendChild(ttl);
    var meta = el('div', 'pmt-row-meta');
    meta.appendChild(el('span', 'pmt-slug', '/' + it.slug));
    meta.appendChild(el('span', 'pmt-when', it.when));
    meta.appendChild(el('span', 'pmt-size', it.size_text + (it.files ? ' \u00B7 ' + it.files + (it.files === 1 ? ' file' : ' files') : '')));
    main.appendChild(meta);
    var bs = el('div', 'pmt-badges');
    if (it.was_home) bs.appendChild(badge('Was the home page', 'is-home'));
    if (it.was_in_menu) bs.appendChild(badge('Was in the menu', ''));
    if (it.taken) bs.appendChild(badge('Address is used now', 'is-warn'));
    if (!it.has_page_file) bs.appendChild(badge('No page file inside', 'is-warn'));
    if (it.same_slug_total > 1) bs.appendChild(badge('Trashed ' + it.same_slug_total + ' times (newest first)', ''));
    if (bs.children.length) main.appendChild(bs);
    var act = el('div', 'pmt-row-actions');
    var pv = btn('Preview', 'pmt-preview'), rs = btn('Restore', 'pmt-restore'), dl = btn('Delete for good', 'pmt-delete');
    act.appendChild(pv); act.appendChild(rs); if (CFG.admin) act.appendChild(dl);
    var extra = el('div', 'pmt-row-extra');
    r.appendChild(main); r.appendChild(act); r.appendChild(extra);

    pv.addEventListener('click', function () { togglePreview(it, pv, extra); });
    rs.addEventListener('click', function () { restoreForm(it, r, rs, extra); });
    dl.addEventListener('click', function () {
      ask(dl, 'Delete for good? This can\u2019t be undone', 'Delete for good').then(function (yes) {
        if (!yes) return;
        var done = busy(dl, 'Processing…');
        call('purge', { folder: it.folder, confirm: '1' }).then(function (res) {
          if (res.ok) {
            items = items.filter(function (x) { return x.folder !== it.folder; });
            r.remove(); setCount(items.length); say('\u201C' + it.title + '\u201D was deleted for good.', 'ok');
            if (!items.length) render();
          } else { done(); showRowMsg(extra, res.error, 'error'); }
        });
      });
    });
    return r;
  }

  function showRowMsg(extra, text, kind) {
    var m = extra.querySelector('.pmt-msg') || el('p', 'pmt-msg');
    m.className = 'pmt-msg' + (kind ? ' is-' + kind : ''); m.textContent = text; m.setAttribute('role', kind === 'error' ? 'alert' : 'status');
    extra.insertBefore(m, extra.firstChild);
  }

  function togglePreview(it, pv, extra) {
    var ex = extra.querySelector('.pmt-preview-box');
    if (ex) { ex.remove(); pv.textContent = 'Preview'; return; }
    var box = el('div', 'pmt-preview-box'); box.appendChild(el('p', 'pmt-msg', 'Loading the preview…'));
    extra.appendChild(box); pv.textContent = 'Hide preview';
    call('preview', { folder: it.folder }, 'GET').then(function (r) {
      box.textContent = '';
      if (!r.ok) { box.appendChild(el('p', 'pmt-msg is-error', r.error)); return; }
      var f = document.createElement('iframe');
      f.className = 'pmt-preview-frame'; f.title = 'Preview of ' + it.title;
      f.setAttribute('sandbox', '');   // no scripts, no same-origin: stored page code cannot run in the admin
      f.setAttribute('referrerpolicy', 'no-referrer'); f.setAttribute('loading', 'lazy');
      f.srcdoc = r.doc;
      box.appendChild(f);
    });
  }

  function restoreForm(it, r, rsBtn, extra) {
    var old = extra.querySelector('.pmt-restore-form');
    if (old) { old.remove(); return; }
    var f = el('div', 'pmt-restore-form');
    var origOk = it.slug_ok && !it.taken;
    var target = it.slug;
    var lead = el('p', 'pmt-restore-lead');
    var addrInput = null, addrNote = null, seq = 0, timer = null, freeNow = origOk;
    if (origOk) {
      lead.textContent = 'Restore \u201C' + it.title + '\u201D at /' + it.slug + ', with all its saved versions.';
      f.appendChild(lead);
    } else {
      lead.textContent = it.slug_ok ? 'A page already uses /' + it.slug + '. Nothing will be overwritten. Restore it under a new address instead:' : 'The old address (/' + it.slug + ') can not be used. Restore it under a new address:';
      f.appendChild(lead);
      var lab = el('label', 'pmt-addr-label', 'New address  /'); lab.setAttribute('for', 'pmt-addr-' + idOf(it));
      addrInput = el('input', 'pmt-addr', null, 'pmt-addr-' + idOf(it)); addrInput.type = 'text'; addrInput.autocomplete = 'off'; addrInput.spellcheck = false; addrInput.maxLength = 120;
      addrInput.value = it.suggest || suggest(it.slug);
      addrNote = el('span', 'pmt-addr-note', ''); addrNote.setAttribute('aria-live', 'polite');
      var line = el('div', 'pmt-addr-line'); line.appendChild(lab); line.appendChild(addrInput); line.appendChild(addrNote); f.appendChild(line);
      freeNow = false;
    }
    var mline = el('label', 'pmt-menu-line');
    var cb = document.createElement('input'); cb.type = 'checkbox'; cb.id = 'pmt-menu-' + idOf(it); cb.className = 'pmt-menu-cb';
    var recorded = it.menu_recorded && it.was_in_menu;
    cb.checked = !!recorded;
    mline.setAttribute('for', cb.id);
    mline.appendChild(cb);
    mline.appendChild(el('span', 'pmt-menu-text', recorded ? ' Put it back in the menu where it was' : ' Add it to the menu'));
    f.appendChild(mline);
    if (it.was_home) f.appendChild(el('p', 'pmt-note', 'This was the home page. Restoring will not change which page is the home page; I will tell you where it stands afterwards.'));
    var go = btn('Restore', 'pmt-go'), cancel = btn('Cancel', 'pmt-cancel');
    var bar = el('div', 'pmt-restore-bar'); bar.appendChild(go); bar.appendChild(cancel); f.appendChild(bar);
    extra.insertBefore(f, extra.firstChild);

    function refresh() { go.disabled = !(freeNow); }
    function check() {
      var v = addrInput.value.trim(), my = ++seq; freeNow = false; refresh();
      if (!v) { addrNote.textContent = 'Type an address.'; addrNote.className = 'pmt-addr-note is-bad'; return; }
      addrNote.textContent = 'Checking…'; addrNote.className = 'pmt-addr-note';
      call('check', { slug: v }, 'GET').then(function (res) {
        if (my !== seq) return;
        freeNow = !!(res.ok && res.valid && !res.taken);
        addrNote.textContent = res.ok ? res.message : res.error; addrNote.className = 'pmt-addr-note ' + (freeNow ? 'is-good' : 'is-bad'); refresh();
      });
    }
    if (addrInput) { addrInput.addEventListener('input', function () { clearTimeout(timer); freeNow = false; refresh(); timer = setTimeout(check, 250); }); check(); }
    refresh();
    cancel.addEventListener('click', function () { f.remove(); });
    go.addEventListener('click', function () {
      var data = { folder: it.folder, menu: cb.checked ? '1' : '0' };
      if (addrInput) data.slug = addrInput.value.trim();
      var done = busy(go, 'Processing…'); cancel.disabled = true; if (addrInput) addrInput.disabled = true; cb.disabled = true;
      call('restore', data).then(function (res) {
        if (!res.ok) {
          done(); cancel.disabled = false; cb.disabled = false;
          if (addrInput) { addrInput.disabled = false; if (res.code === 'taken') check(); }
          else if (res.code === 'taken') { it.taken = true; f.remove(); restoreForm(it, r, rsBtn, extra); }
          showRowMsg(extra, res.error, 'error'); return;
        }
        dirty = true; items = items.filter(function (x) { return x.folder !== it.folder; }); setCount(items.length);
        r.classList.add('is-restored'); extra.textContent = '';
        var ok = el('div', 'pmt-done'); ok.setAttribute('role', 'status');
        ok.appendChild(el('p', 'pmt-done-line', '\u201C' + res.title + '\u201D is back at /' + res.slug + '.'));
        if (res.menu) {
          var mt = { position: 'Put back in the menu at place ' + (res.menu.position || '?') + ' of ' + (res.menu.of || '?') + '.', index: 'Put back in the menu at its old place (the menu has changed since, so this is the nearest spot): place ' + (res.menu.position || '?') + ' of ' + (res.menu.of || '?') + '.', added: 'Added to the end of the menu.', already: 'It was already in the menu.', failed: res.menu.error || 'It could not be added to the menu.' }[res.menu.mode];
          if (mt) ok.appendChild(el('p', 'pmt-done-menu' + (res.menu.mode === 'failed' ? ' is-bad' : ''), mt));
        }
        (res.notes || []).concat(res.warnings || []).forEach(function (n) { ok.appendChild(el('p', 'pmt-done-note', n)); });
        var a = el('a', 'pmt-done-open', 'Open it in the editor'); a.href = location.pathname + '?edit=' + encodeURIComponent(res.slug);
        ok.appendChild(a);
        extra.appendChild(ok);
        r.querySelector('.pmt-row-actions').textContent = '';
        say('Restored \u201C' + res.title + '\u201D. The page list refreshes when you close the Trash.', 'ok');
      });
    });
    try { (addrInput || go).focus(); } catch (e) { /* hidden */ }
  }

  function idOf(it) { return it.folder.replace(/[^A-Za-z0-9_-]/g, '_'); }
  function suggest(slug) { return (String(slug).replace(/[^A-Za-z0-9_-]/g, '-') || 'page').slice(0, 100) + '-restored'; }

  document.addEventListener('DOMContentLoaded', function () {
    openBtn = document.getElementById('pmt-open');
    if (openBtn) openBtn.addEventListener('click', openPanel);
  });
  if (document.readyState !== 'loading') { openBtn = document.getElementById('pmt-open'); if (openBtn) openBtn.addEventListener('click', openPanel); }

  window.PMTrash = { moved: moved, open: openPanel };
})();
