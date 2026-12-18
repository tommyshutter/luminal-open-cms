/* Page Manager editor: collapsible Insert Explorer
 * (desktop: folds to a slim rail, remembered; phone: a bar that opens as a
 * bottom sheet and folds itself away after an insert), the phone Layout
 * toggle, and the AutoSave status pill moved into the title strip while the
 * editor is open. Self-contained: it only adds classes and moves the one
 * badge node; every existing id, button and handler is left as it was.
 * No browser popups. */
(function () {
  'use strict';
  if (window.__pmK1130) return; window.__pmK1130 = true;

  var PHONE = window.matchMedia('(max-width: 720px)');
  var KEY = 'pm_ie_collapsed';                       // desktop fold state (phones always start folded)
  var sheetOpen = false;                             // phone sheet state (not remembered)

  function stored() { try { return localStorage.getItem(KEY) === '1'; } catch (e) { return false; } }
  function store(v) { try { localStorage.setItem(KEY, v ? '1' : '0'); } catch (e) {} }

  var sidebars = ['edit-sidebar', 'new-sidebar'].map(function (id) { return document.getElementById(id); }).filter(Boolean);

  // One scrim per explorer, inside the sidebar: the editor overlay is its own stacking context, so a scrim on
  // <body> would sit ON TOP of the sheet and eat every tap on it.
  var scrims = sidebars.map(function (sb) {
    var d = document.createElement('div'); d.className = 'pm-ie-scrim'; d.setAttribute('aria-hidden', 'true');
    sb.insertBefore(d, sb.firstChild);
    d.addEventListener('click', function () { setSheet(false, true); });
    return d;
  });

  function apply() {
    var phone = PHONE.matches, col = stored();
    sidebars.forEach(function (sb) {
      var open = phone ? sheetOpen : !col;
      sb.classList.toggle('pm-ie-collapsed', !open);
      sb.classList.toggle('pm-ie-open', phone && open);
      var head = sb.querySelector('.pm-ie-head');
      if (head) {
        head.setAttribute('aria-expanded', open ? 'true' : 'false');
        head.title = open ? 'Hide the Insert Explorer' : 'Show the Insert Explorer';
        var st = head.querySelector('.pm-ie-state');
        if (st) st.textContent = phone ? (open ? 'Close' : 'Open') : '';
      }
    });
    scrims.forEach(function (d) { d.classList.toggle('on', phone && sheetOpen); });
  }

  function setSheet(open, focusHead) {
    sheetOpen = !!open; apply();
    if (focusHead) {
      var sb = sidebars.filter(function (s) { return s.offsetParent !== null; })[0];
      var h = sb && sb.querySelector('.pm-ie-head'); if (h) try { h.focus({ preventScroll: true }); } catch (e) {}
    }
  }

  function toggle(sb) {
    if (PHONE.matches) { setSheet(!sheetOpen, true); return; }
    store(!sb.classList.contains('pm-ie-collapsed')); apply();
  }

  sidebars.forEach(function (sb) {
    var head = sb.querySelector('.pm-ie-head'); if (!head) return;
    head.addEventListener('click', function () { toggle(sb); });
    head.addEventListener('keydown', function (e) {
      if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); toggle(sb); }
    });
  });
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && sheetOpen && PHONE.matches) setSheet(false, true); });
  (PHONE.addEventListener ? PHONE.addEventListener.bind(PHONE, 'change') : PHONE.addListener.bind(PHONE))(function () { sheetOpen = false; apply(); });

  // Phone: after an insert from the explorer (lightbox Insert / Use), fold the sheet so the
  // editor and the inserted code are in view. The insert itself is page-manager-edit.js's.
  window.addEventListener('message', function (ev) {
    var t = ev.data && ev.data.type;
    if (PHONE.matches && sheetOpen && (t === 'insertSelected' || t === 'mediaSelected' || t === 'htmlBlockSelected')) {
      setTimeout(function () { setSheet(false, false); }, 60);
    }
  });

  // Fold the sheet whenever the editor pane hides (Back to Preview, CSS & JS, close).
  var pane = document.getElementById('edit-editor-pane');
  var overlay = document.getElementById('pm-edit-overlay');
  var newOverlay = document.getElementById('pm-new-overlay');
  function paneWatch() {
    var gone = (pane && pane.classList.contains('hidden')) || (overlay && !overlay.classList.contains('open') && !(newOverlay && newOverlay.classList.contains('open')));
    if (gone && sheetOpen) setSheet(false, false);
  }
  if (window.MutationObserver) {
    var mo = new MutationObserver(paneWatch);
    [pane, overlay, newOverlay].forEach(function (n) { if (n) mo.observe(n, { attributes: true, attributeFilter: ['class', 'style'] }); });
  }

  // Phone Layout button: shows / hides the Column Widths row of the title strip.
  var lay = document.getElementById('pm-k-layout-btn');
  if (lay) lay.addEventListener('click', function () {
    var m = lay.closest('.pm-edit-modal'); if (!m) return;
    var on = !m.classList.contains('pm-k-layout-open');
    m.classList.toggle('pm-k-layout-open', on);
    lay.setAttribute('aria-expanded', on ? 'true' : 'false');
    lay.classList.toggle('active', on);
  });

  // AutoSave status: into the title strip beside Save while the editor is open,
  // back to <body> (its fixed corner) when it closes. Same node, same id: its updater still finds it.
  var btns = overlay && overlay.querySelector('.pm-edit-modal-header-btns');
  function badgeWatch() {
    var b = document.getElementById('pm-autosave-badge'); if (!b || !btns) return;
    var open = overlay.classList.contains('open');
    if (open && b.parentNode !== btns) btns.insertBefore(b, btns.firstChild);
    else if (!open && b.parentNode === btns) document.body.appendChild(b);
  }
  if (overlay && window.MutationObserver) new MutationObserver(badgeWatch).observe(overlay, { attributes: true, attributeFilter: ['class'] });

  apply(); badgeWatch();

  /* ── pattern (the Blog editor, live 12-07): phones get ONE row of small icon buttons, the least-used
     behind "More" (a second row, in place). Buttons keep their ids and handlers; this only marks them
     (data-more) and adds the More / Done / Expand buttons. Names for icon-only buttons: title + aria-label. ── */
  function el(tag, cls, html, title) {
    var e = document.createElement(tag); e.className = cls; if (html) e.insertAdjacentHTML('beforeend', html);
    if (title) { e.title = title; e.setAttribute('aria-label', title); }
    if (tag === 'button') e.type = 'button';
    return e;
  }
  function nameIt(b) {
    if (!b || b.hasAttribute('aria-label')) return;
    var t = (b.textContent || '').replace(/\s+/g, ' ').trim(); if (!t) return;
    b.setAttribute('aria-label', t); if (!b.title) b.title = t;
  }
  var modal = overlay && overlay.querySelector('.pm-edit-modal');
  nameIt(document.getElementById('edit-btn-delete'));
  var dbar = overlay && overlay.querySelector('.pm-drawer-bar');
  if (dbar && modal) {
    dbar.querySelectorAll('.pm-toolbar-btn, .pm-drawer-trig').forEach(nameIt);
    ['edit-btn-swap', 'edit-btn-ai', 'edit-btn-md', 'edit-btn-home', 'edit-btn-add-menu', 'pm-k-layout-btn'].forEach(function (id) {
      var b = document.getElementById(id); if (b) b.setAttribute('data-more', '1');
    });
    var dMore = el('button', 'pm-k-more', '<i class="fa-solid fa-ellipsis" aria-hidden="true"></i>', 'More tools');
    dMore.setAttribute('aria-expanded', 'false');
    dMore.addEventListener('click', function () {
      var on = !modal.classList.contains('pm-k-more-open');
      modal.classList.toggle('pm-k-more-open', on); dMore.setAttribute('aria-expanded', on ? 'true' : 'false');
    });
    dbar.appendChild(dMore); dbar.appendChild(el('span', 'pm-k-break'));
  }

  var tb = document.getElementById('pm-html-toolbar');
  var ta = document.getElementById('edit-textarea');
  var frame = document.getElementById('pm-edit-frame');
  if (tb && modal) {
    ['[data-action="pm-pretty"]', '[data-action="pm-minify"]', '#pm-ht-mode-indicator', '#pm-convert-block', '#pm-convert-sections',
     '#pm-move-cssjs', '#pm-move-all', '#pm-move-all-html', '#pm-edit-shortcode', '#pm-unwind-shortcode'].forEach(function (q) {
      var b = tb.querySelector(q); if (b) b.setAttribute('data-more', '1');
    });
    tb.querySelectorAll('.pm-ht-btn').forEach(nameIt);
    // Expand / Collapse: the editing box takes the whole editor, and back
    var exp = el('button', 'pm-ht-btn pm-k-expand', '<i class="fa-solid fa-up-right-and-down-left-from-center" aria-hidden="true"></i> <span class="pm-k-exp-lbl">Expand</span>');
    exp.setAttribute('data-more', '1'); exp.setAttribute('aria-expanded', 'false');
    exp.title = 'Expand: the editing box takes the whole editor (Collapse brings the tools back)';
    function setExpanded(on) {
      modal.classList.toggle('pm-k-expanded', on);
      exp.setAttribute('aria-expanded', on ? 'true' : 'false');
      exp.querySelector('.pm-k-exp-lbl').textContent = on ? 'Collapse' : 'Expand';
      exp.querySelector('i').className = 'fa-solid ' + (on ? 'fa-down-left-and-up-right-to-center' : 'fa-up-right-and-down-left-from-center');
      exp.setAttribute('aria-label', on ? 'Collapse' : 'Expand');
    }
    exp.addEventListener('click', function () { setExpanded(!modal.classList.contains('pm-k-expanded')); });
    if (pane && window.MutationObserver) new MutationObserver(function () { if (pane.classList.contains('hidden') && modal.classList.contains('pm-k-expanded')) setExpanded(false); })
      .observe(pane, { attributes: true, attributeFilter: ['class'] });
    var tMore = el('button', 'pm-ht-btn pm-k-ht-more', '<i class="fa-solid fa-ellipsis" aria-hidden="true"></i>', 'More formatting and tools');
    tMore.setAttribute('aria-expanded', 'false');
    tMore.addEventListener('click', function () {
      var on = !tb.classList.contains('pm-k-more-open');
      tb.classList.toggle('pm-k-more-open', on); tMore.setAttribute('aria-expanded', on ? 'true' : 'false'); place();
    });
    var done = el('button', 'pm-k-done', '', 'Close the keyboard and show the tools again'); done.textContent = 'Done';
    done.addEventListener('click', function () { finishWriting(); });
    tb.appendChild(exp); tb.appendChild(tMore); tb.appendChild(el('span', 'pm-k-ht-break')); tb.appendChild(done);
    // a fresh editor session starts collapsed (nothing hidden by a previous page's choice)
    if (window.MutationObserver) new MutationObserver(function () { if (!overlay.classList.contains('open')) { setExpanded(false); modal.classList.remove('pm-k-more-open', 'pm-k-layout-open'); tb.classList.remove('pm-k-more-open'); } })
      .observe(overlay, { attributes: true, attributeFilter: ['class'] });
  }

  /* ── Writing on a phone: while the column editor (source textarea or the visual frame)
     has the focus, size the editor to what the keyboard leaves (window.visualViewport), let the chrome step
     aside, keep the Save strip on top and dock the format bar above the keyboard with Done. ── */
  var writing = false, wTimer = 0, root = document.documentElement;
  function vv() { var v = window.visualViewport; return v ? { top: v.offsetTop || 0, h: v.height } : { top: 0, h: window.innerHeight }; }
  function place() {
    if (!writing) return;
    var b = vv(); root.style.setProperty('--pm-vv-top', Math.round(b.top) + 'px'); root.style.setProperty('--pm-vv-h', Math.round(b.h) + 'px');
  }
  function setWriting(on) {
    on = !!on && PHONE.matches && overlay && overlay.classList.contains('open');
    if (on === writing) return;
    writing = on; root.classList.toggle('pm-writing', on); place();
    if (on && sheetOpen) setSheet(false, false);
  }
  function editingFocused() {
    var a = document.activeElement;
    return !!a && (a === ta || a === frame || (tb && tb.contains(a)));
  }
  function finishWriting() {
    clearTimeout(wTimer);
    var a = document.activeElement; if (a && a.blur && (a === ta || a === frame || (tb && tb.contains(a)))) a.blur();
    try { if (frame && frame.contentWindow && frame.contentDocument && frame.contentDocument.activeElement) frame.contentDocument.activeElement.blur(); } catch (e) {}
    setWriting(false);
  }
  function check() { clearTimeout(wTimer); wTimer = setTimeout(function () { if (!editingFocused()) setWriting(false); }, 150); }
  // Only a real tap (or a keyboard that is up) starts writing: the editor focuses the textarea itself when a column
  // opens, and on a phone that must not hide the tools before the person has touched the text.
  var tapAt = 0, baseH = 0;
  function vvH() { var v = window.visualViewport; return v ? v.height : window.innerHeight; }
  function kbUp() { return baseH > 0 && vvH() < baseH - 120; }
  function recordBase() { baseH = Math.max(vvH(), window.innerHeight); }
  if (ta) {
    // a tap on the text (focused already or not: the editor focuses it itself when a column opens)
    ta.addEventListener('pointerdown', function (e) {
      tapAt = Date.now();
      if (e.pointerType === 'mouse') return;
      setTimeout(function () { if (document.activeElement === ta) { clearTimeout(wTimer); setWriting(true); } }, 0);
    });
    ta.addEventListener('focus', function () { clearTimeout(wTimer); if (Date.now() - tapAt < 1500 || kbUp()) setWriting(true); });
    ta.addEventListener('blur', check);
  }
  if (tb) tb.addEventListener('focusout', check);
  window.addEventListener('blur', function () { setTimeout(function () { if (document.activeElement === frame) { clearTimeout(wTimer); setWriting(true); } }, 0); });   // into the visual frame
  window.addEventListener('focus', check);
  if (window.visualViewport) {
    window.visualViewport.addEventListener('resize', function () { if (!writing && kbUp() && editingFocused()) setWriting(true); place(); });
    window.visualViewport.addEventListener('scroll', place);
  }
  window.addEventListener('resize', place);
  (PHONE.addEventListener ? PHONE.addEventListener.bind(PHONE, 'change') : PHONE.addListener.bind(PHONE))(function () { if (!PHONE.matches) setWriting(false); });
  if (pane && window.MutationObserver) new MutationObserver(function () { if (pane.classList.contains('hidden')) setWriting(false); }).observe(pane, { attributes: true, attributeFilter: ['class'] });
  if (overlay && window.MutationObserver) new MutationObserver(function () {
    if (!overlay.classList.contains('open')) setWriting(false); else if (!writing) recordBase();
  }).observe(overlay, { attributes: true, attributeFilter: ['class'] });
  recordBase();
  // Chromium on Android: the keyboard resizes the page itself (as the Blog editor does). Page Manager only.
  var meta = document.querySelector('meta[name="viewport"]');
  if (PHONE.matches && meta && !/interactive-widget/.test(meta.content)) meta.content = meta.content + ', interactive-widget=resizes-content';
})();
