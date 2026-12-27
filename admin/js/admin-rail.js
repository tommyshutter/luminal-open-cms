/* My Admin Rail.
 * Each admin arranges the rail their way: drag to reorder top items, sections and the items inside a section; hide
 * what they don't use; Save. "Mine" = their arrangement (the default once saved); "Full" = everything, standard order.
 * The server still decides what a person may see; this only reorders/hides within that. New modules show up on their
 * own (anything not in the saved order keeps its standard place, after the saved ones).
 * A FULL reorg — any item can move anywhere (top area or any section), sections reorder among sections,
 * and anything can be hidden. Every row remembers its standard home (data-home) so Full / Reset put it back. */
(function () {
  'use strict';
  // fail-closed InPlace accessor (no browser popups)
  function IP() { return window.InPlace || { ask: function () { return Promise.resolve(false); }, input: function () { return Promise.resolve(null); },
    say: function (a, m) { try { console.error(m); } catch (x) {} }, busy: function () { return function () {}; } }; }
  var BOOT = window.AM_RAIL || {}, API = '/admin/ajax/admin-rail.php';
  var nav, top, VIEW_KEY = 'am_rail_view';
  var saved = BOOT.layout && typeof BOOT.layout === 'object' ? BOOT.layout : null;

  function $(s, r) { return (r || document).querySelector(s); }
  function $$(s, r) { return Array.prototype.slice.call((r || document).querySelectorAll(s)); }
  function sections() { return $$('.am-section[data-section]', nav); }
  function sectionParent() { var s = sections()[0]; return s ? s.parentNode : null; }
  function rowsIn(box) { return $$(':scope > .am-row[data-rk]', box); }

  // remember the standard order once, so Full / Reset can put everything back without a reload
  function stampStandard() {
    rowsIn(top).forEach(function (r, i) { r.dataset.std = i; r.dataset.home = '_top'; });
    sections().forEach(function (s, i) {
      s.dataset.std = i;
      rowsIn($('.am-section-items', s)).forEach(function (r, j) { r.dataset.std = j; r.dataset.home = s.dataset.section; });
    });
  }
  function box(id) { if (id === '_top') return top; var s = $('.am-section[data-section="' + id + '"]', nav); return s ? $('.am-section-items', s) : null; }
  function allRows() { return $$('.am-row[data-rk][data-home]', nav); }
  function rowByKey(k) { var r = null; allRows().some(function (x) { if (x.dataset.rk === k) { r = x; return true; } return false; }); return r; }
  // listed rows first (in the saved order, wherever they came from), then the box's other rows in standard order
  function fillBox(b, list) {
    if (!b) return;
    var listed = [];
    (list || []).forEach(function (k) { var r = rowByKey(k); if (r && listed.indexOf(r) < 0) listed.push(r); });
    listed.forEach(function (r) { b.appendChild(r); });
    rowsIn(b).filter(function (r) { return listed.indexOf(r) < 0; })
      .sort(function (a, c) { return (+a.dataset.std || 0) - (+c.dataset.std || 0); })
      .forEach(function (r) { b.appendChild(r); });
  }
  function hideEmptySections() {   // a section whose items all moved away or are hidden is not shown in Mine
    sections().forEach(function (s) {
      var vis = rowsIn($('.am-section-items', s)).some(function (r) { return !r.classList.contains('am-rail-hidden'); });
      s.classList.toggle('am-rail-empty', !vis);
    });
  }
  function orderBy(box, els, keyOf, list) {
    var pos = {}; (list || []).forEach(function (k, i) { pos[k] = i; });
    els.slice().sort(function (a, b) {
      var pa = keyOf(a) in pos ? pos[keyOf(a)] : 1e6 + (+a.dataset.std || 0);
      var pb = keyOf(b) in pos ? pos[keyOf(b)] : 1e6 + (+b.dataset.std || 0);
      return pa - pb;
    }).forEach(function (el) { box.appendChild(el); });
  }
  function standardOrder() {
    allRows().forEach(function (r) { var b = box(r.dataset.home); if (b && r.parentNode !== b) b.appendChild(r); });   // every row back home
    orderBy(top, rowsIn(top), function (r) { return r.dataset.rk; }, []);
    var sp = sectionParent(); if (sp) orderBy(sp, sections(), function (s) { return s.dataset.section; }, []);
    sections().forEach(function (s) { var b = $('.am-section-items', s); orderBy(b, rowsIn(b), function (r) { return r.dataset.rk; }, []); });
    $$('.am-rail-hidden, .am-rail-empty', nav).forEach(function (el) { el.classList.remove('am-rail-hidden', 'am-rail-empty'); });
  }
  function apply(L) {
    standardOrder();
    if (!L) return;
    var hidRows = {}, hidSecs = {};
    ((L.hidden || {}).rows || []).forEach(function (k) { hidRows[k] = 1; });
    ((L.hidden || {}).sections || []).forEach(function (k) { hidSecs[k] = 1; });
    var sp = sectionParent(); if (sp) orderBy(sp, sections(), function (s) { return s.dataset.section; }, L.sections);
    // rows: the top list and each section list may hold rows from ANYWHERE (full reorg)
    fillBox(top, L.top);
    sections().forEach(function (s) {
      fillBox($('.am-section-items', s), (L.items || {})[s.dataset.section]);
      if (hidSecs[s.dataset.section]) s.classList.add('am-rail-hidden');
    });
    $$('.am-row[data-rk]', nav).forEach(function (r) { if (hidRows[r.dataset.rk] && !r.classList.contains('active')) r.classList.add('am-rail-hidden'); });
    hideEmptySections();
  }
  function currentLayout() {
    var L = { top: rowsIn(top).map(function (r) { return r.dataset.rk; }), sections: [], items: {}, hidden: { rows: [], sections: [] } };
    sections().forEach(function (s) {
      L.sections.push(s.dataset.section);
      L.items[s.dataset.section] = rowsIn($('.am-section-items', s)).map(function (r) { return r.dataset.rk; });
      if (s.classList.contains('am-rail-off')) L.hidden.sections.push(s.dataset.section);
    });
    $$('.am-row.am-rail-off[data-rk]', nav).forEach(function (r) { L.hidden.rows.push(r.dataset.rk); });
    return L;
  }
  function post(body) {
    return fetch(API, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': BOOT.csrf || '' }, body: JSON.stringify(body) })
      .then(function (r) { return r.json(); });
  }
  function toast(level, msg) { try { if (window.adminToaster) window.adminToaster.push({ level: level, msg: msg }); else if (level === 'error') IP().say(null, msg, {kind:'error'}); } catch (e) {} }

  /* ── Mine | Full ── */
  function view() { try { return sessionStorage.getItem(VIEW_KEY) || 'mine'; } catch (e) { return 'mine'; } }
  function setView(v) {
    try { sessionStorage.setItem(VIEW_KEY, v); } catch (e) {}
    if (v === 'mine' && saved) apply(saved); else standardOrder();
    $$('#amRailView .am-rv-btn').forEach(function (b) { b.classList.toggle('on', b.dataset.view === (saved ? v : 'full')); b.setAttribute('aria-pressed', String(b.dataset.view === v)); });
  }

  /* ── Arrange mode ── */
  var dragEl = null;
  function handle(el) {
    if (el.querySelector(':scope > .am-rail-tools')) return;
    var t = document.createElement('span'); t.className = 'am-rail-tools';
    t.innerHTML = '<span class="am-rail-grip" title="Drag to move">⠿</span><button type="button" class="am-rail-eye" title="Hide / show in my rail">👁</button>';
    var eye = t.querySelector('.am-rail-eye');
    function paintEye() { var off = el.classList.contains('am-rail-off'); eye.textContent = off ? '🙈' : '👁'; eye.title = off ? 'Hidden in my rail — click to show it again' : 'Hide this in my rail'; eye.setAttribute('aria-pressed', String(off)); countHidden(); }
    // pointerdown too: on a draggable row some browsers swallow the click once a tiny drag begins
    eye.addEventListener('pointerdown', function (e) { e.stopPropagation(); });
    eye.addEventListener('click', function (e) { e.preventDefault(); e.stopPropagation(); el.classList.toggle('am-rail-off'); paintEye(); });
    eye.setAttribute('draggable', 'false');
    paintEye();
    (el.classList.contains('am-section') ? $('.am-section-heading', el) : el).appendChild(t);
    el.setAttribute('draggable', 'true');
    el.addEventListener('dragstart', onStart); el.addEventListener('dragover', onOver); el.addEventListener('dragend', onEnd);
  }
  function countHidden() {   // the Save button says how many are hidden, so a click on 👁 always shows an effect
    var n = $$('.am-rail-off', nav).length, b = $('#amArrangeSave');
    if (b) b.textContent = 'Save my rail' + (n ? ' (' + n + ' hidden)' : '');
  }
  function onStart(e) {
    if (e.target && e.target.closest && e.target.closest('.am-rail-eye')) { e.preventDefault(); return; }
    if (!document.body.classList.contains('am-arranging')) return;
    dragEl = e.currentTarget; e.stopPropagation(); dragEl.classList.add('am-rail-dragging');
    try { e.dataTransfer.effectAllowed = 'move'; e.dataTransfer.setData('text/plain', ''); } catch (x) {}
  }
  function isRow(el) { return el && el.classList.contains('am-row'); }
  function onOver(e) {
    var t = e.currentTarget;
    if (!dragEl || t === dragEl) return;
    var rowOnRow = isRow(dragEl) && isRow(t);                                   // an item can go next to ANY item
    var secOnSec = !isRow(dragEl) && !isRow(t) && t.parentNode === dragEl.parentNode;   // sections reorder among sections
    if (!rowOnRow && !secOnSec) return;
    e.preventDefault(); e.stopPropagation();
    var r = t.getBoundingClientRect(), after = (e.clientY - r.top) > r.height / 2;
    t.parentNode.insertBefore(dragEl, after ? t.nextSibling : t);
  }
  // an item dropped on a box's empty space (or a section heading) goes into that box
  function onOverBox(e) {
    if (!dragEl || !isRow(dragEl)) return;
    var b = e.currentTarget.classList.contains('am-section-heading') ? $('.am-section-items', e.currentTarget.parentNode) : e.currentTarget;
    if (!b) return;
    e.preventDefault(); e.stopPropagation();
    if (e.currentTarget.classList.contains('am-section-heading')) { b.insertBefore(dragEl, b.firstChild); }
    else if (dragEl.parentNode !== b) { b.appendChild(dragEl); }
  }
  var boxesWired = false;
  function wireBoxes() {
    if (boxesWired) return; boxesWired = true;
    [top].concat(sections().map(function (s) { return $('.am-section-items', s); })).forEach(function (b) { if (b) b.addEventListener('dragover', onOverBox); });
    sections().forEach(function (s) { var h = $('.am-section-heading', s); if (h) h.addEventListener('dragover', onOverBox); });
  }
  function onEnd() { if (dragEl) dragEl.classList.remove('am-rail-dragging'); dragEl = null; }
  function arrange(on) {
    document.body.classList.toggle('am-arranging', on);
    $('#amArrangeBar').hidden = !on; $('#amArrangeBtn').hidden = on;
    if (on) {
      apply(saved);   // start from the person's own rail
      $$('.am-rail-hidden', nav).forEach(function (el) { el.classList.remove('am-rail-hidden'); el.classList.add('am-rail-off'); });
      $$('.am-rail-empty', nav).forEach(function (el) { el.classList.remove('am-rail-empty'); });   // empty sections show, to drop into
      sections().forEach(function (s) { s.classList.remove('sec-collapsed'); handle(s); });
      $$('.am-row[data-rk]', nav).forEach(handle);
      wireBoxes();
    } else {
      $$('.am-rail-tools', nav).forEach(function (t) { t.remove(); });
      $$('[draggable]', nav).forEach(function (el) { el.removeAttribute('draggable'); });
      $$('.am-rail-off', nav).forEach(function (el) { el.classList.remove('am-rail-off'); });
    }
  }

  function init() {
    nav = $('.admin-nav'); top = $('#amTop');
    if (!nav || !top) return;
    // while arranging, a click on a rail link never navigates (and a heading click never collapses)
    nav.addEventListener('click', function (e) {
      if (!document.body.classList.contains('am-arranging')) return;
      if (e.target.closest('.am-rail-eye')) return;
      if (e.target.closest('a.am-row, button.am-row, .am-section-heading')) { e.preventDefault(); e.stopPropagation(); }
    }, true);
    stampStandard();
    var vbox = $('#amRailView'); if (vbox && saved) vbox.hidden = false;
    setView(view());
    $$('#amRailView .am-rv-btn').forEach(function (b) { b.addEventListener('click', function () { setView(b.dataset.view); }); });
    $('#amArrangeBtn').addEventListener('click', function () { arrange(true); });
    $('#amArrangeCancel').addEventListener('click', function () { arrange(false); setView(view()); });
    $('#amArrangeSave').addEventListener('click', function () {
      var L = currentLayout();
      post({ action: 'save', layout: L }).then(function (j) {
        if (!j.ok) { toast('error', j.error || 'Could not save your rail.'); return; }
        saved = L; arrange(false);
        var vb = $('#amRailView'); if (vb) vb.hidden = false;
        setView('mine'); toast('success', 'Saved — this is your rail on this site.');
      }).catch(function () { toast('error', 'Could not save your rail.'); });
    });
    $('#amArrangeReset').addEventListener('click', function (ev) {
      // was a browser popup
      IP().ask(ev.currentTarget, 'Go back to the standard rail? Your arrangement on this site is removed.', {yes:'Reset', danger:true}).then(function (ok) {
        if (!ok) return;
        post({ action: 'reset' }).then(function (j) {
          if (!j.ok) { toast('error', j.error || 'Could not reset.'); return; }
          saved = null; arrange(false); standardOrder();
          var vb = $('#amRailView'); if (vb) vb.hidden = true;
          toast('success', 'Back to the standard rail.');
        });
      });
    });
  }
  /* ── Rail width: drag the right edge ──
   * Everything already follows --admin-aside-open (rail width, page margin, collapse button), so the handle only
   * sets that. Remembered in this browser; double-click the edge for the standard 280 px. Desktop and iPad. */
  var W_KEY = 'am_rail_w', W_MIN = 220, W_MAX = 520, W_STD = 280;
  function setW(px) { document.documentElement.style.setProperty('--admin-aside-open', Math.round(px) + 'px'); }
  function initResize() {
    var aside = document.getElementById('adminAside');
    if (!aside || window.innerWidth <= 600) return;   // iPads too (was 960)
    try { var w0 = parseInt(localStorage.getItem(W_KEY), 10); if (w0 >= W_MIN && w0 <= W_MAX) setW(w0); } catch (e) {}
    var h = document.createElement('div');
    h.className = 'am-rail-resize'; h.title = 'Drag to widen the rail · double-click for the standard width';
    h.setAttribute('role', 'separator'); h.setAttribute('aria-orientation', 'vertical'); h.setAttribute('aria-label', 'Rail width');
    document.body.appendChild(h);   // fixed strip on the rail's edge (the rail itself scrolls and clips sideways)
    var syncCollapsed = function () { document.body.classList.toggle('am-rail-collapsed', aside.classList.contains('collapsed')); document.body.classList.toggle('am-rail-open', aside.classList.contains('open')); };   // open = the iPad slide-over
    syncCollapsed(); new MutationObserver(syncCollapsed).observe(aside, { attributes: true, attributeFilter: ['class'] });
    var dragging = false;
    h.addEventListener('pointerdown', function (e) {
      if (aside.classList.contains('collapsed')) return;
      dragging = true; document.body.classList.add('am-rail-resizing'); e.preventDefault();
      try { h.setPointerCapture(e.pointerId); } catch (x) {}
    });
    h.addEventListener('pointermove', function (e) {
      if (!dragging) return;
      var rc = aside.getBoundingClientRect(), k = aside.offsetWidth ? rc.width / aside.offsetWidth : 1;   // screen px -> CSS px under the admin Zoom
      setW(Math.max(W_MIN, Math.min(W_MAX, (e.clientX - rc.left) / (k || 1))));
    });
    function end(e) {
      if (!dragging) return; dragging = false; document.body.classList.remove('am-rail-resizing');
      try { h.releasePointerCapture(e.pointerId); } catch (x) {}
      try { localStorage.setItem(W_KEY, String(parseInt(getComputedStyle(document.documentElement).getPropertyValue('--admin-aside-open'), 10))); } catch (x) {}
    }
    h.addEventListener('pointerup', end); h.addEventListener('pointercancel', end);
    h.addEventListener('dblclick', function () { setW(W_STD); try { localStorage.removeItem(W_KEY); } catch (x) {} });
  }

  function boot() { init(); initResize(); }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot); else boot();
})();
