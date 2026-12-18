/*!
 * save-hotkey.js — CMS-wide Ctrl+S (Windows/Linux) and Cmd+S (Mac) = press this screen's Save button.
 *
 * Loaded on every admin page from admin_header.php. It used to load only from admin_footer.php,
 * and HTML Blocks, Site Settings, Podcast Manager and ~20 other modules never include the footer, so
 * there the key opened the browser's "Save page as" dialog.
 *
 * WHAT IT DOES
 *  - Finds the Save button a person would press on this screen and clicks it, so the save runs through
 *    the module's own code: its checks, its CSRF token, its in-place "Processing…" / "Saved" feedback.
 *    The pressed button also flashes a ring for a moment so you can see which Save ran.
 *  - Stops the browser's "Save page as" dialog ONLY when there is a Save to press. A screen with no Save
 *    action is left completely alone (the browser's default happens).
 *  - Never double-saves: it listens last (window, bubble phase, re-added at page load) and stands aside
 *    when a module's own Ctrl+S handler already took the key (event.defaultPrevented).
 *  - Works with the caret inside a same-origin editor iframe (the Page/Article visual editor is a
 *    contenteditable in an iframe; keys typed there never reach this page). Each such frame is bridged
 *    when it loads, unless the frame runs this script itself.
 *
 * WHICH BUTTON (first tier that has one wins; inside the topmost open modal first, then the page)
 *  1. Tagged:  data-save-shortcut  (alias: data-cms-save, the 2026-09 name — both work)
 *              data-save-shortcut="section" = only when the cursor is inside that button's section/form/card
 *  2. Known primary Save ids of editors that are not tagged yet (see KNOWN below)
 *  3. Heuristic: a button whose label starts with "Save" and is not a dangerous cousin
 *              (Save as / template / draft / copy / export / revision / version / …)
 *  With more than one candidate: the one in the nearest section around the cursor; within that, the
 *  first Save button AFTER the cursor (else the last one before it). Untagged buttons with no cursor to
 *  go by are ambiguous: the key is taken and a short note says to click into the part to save.
 *  A matching Save button that is disabled (a save already running) = the key is taken, nothing pressed.
 *
 *  Opt out: data-cms-save-skip on a container whose module runs its own Ctrl+S.
 *  No browser popups (house rule): the only message is a small non-blocking note that fades.
 */
(function () {
  'use strict';
  if (window.__cmsSaveHotkey) return;
  window.__cmsSaveHotkey = true;

  var TAGGED = '[data-save-shortcut],[data-cms-save]';
  /* Primary Save buttons of editors whose files carry no tag yet. Order = priority.
     #edit-btn-save  Page Manager + Article Editor (already data-cms-save; listed as a belt-and-braces)
     #adx-save       AdminThemes "Save settings"
     #bm2-save       Blog editor (its label is "Save draft", which the heuristic refuses on purpose)
     #cs-modal-save  Content Stacks builder */
  var KNOWN = ['#edit-btn-save', '#adx-save', '#bm2-save', '#cs-modal-save'];
  var SECTION = 'section, form, fieldset, [role="dialog"], [data-save-scope], .card, [class*="-card"]';
  var MODALS = ['.sp-modal.show', '[role="dialog"]', '[aria-modal="true"]', '.modal.show', '.modal.open',
                '.pm-edit-modal', '.as-modal', '.cs-modal-overlay', '.gm-editor', '.hbm-modal.open', '.am-modal.open'];
  var BAD  = /template|draft|\bas\b|copy|export|revision|version|preview|search|filter|delete|discard|regenerate/i;
  var GOOD = /^\s*(💾\s*)?save\b[\w &'’-]{0,24}(\(.*\))?\s*$/i;

  function shown(el) {
    return !!(el && (el.offsetWidth || el.offsetHeight || (el.getClientRects && el.getClientRects().length)));
  }
  function enabled(el) {
    return !el.disabled && !(el.getAttribute && el.getAttribute('aria-disabled') === 'true');
  }
  function all(scope, sel) {
    try { return [].slice.call(scope.querySelectorAll(sel)); } catch (_) { return []; }
  }
  function label(el) { return (el.value || el.textContent || '').replace(/\s+/g, ' ').trim(); }

  function activeScope() {
    var hits = [];
    MODALS.forEach(function (s) { all(document, s).forEach(function (e) { if (shown(e) && hits.indexOf(e) < 0) hits.push(e); }); });
    if (!hits.length) return document;
    // the innermost / last-opened one
    hits.sort(function (a, b) { return a.contains(b) ? 1 : b.contains(a) ? -1 : (a.compareDocumentPosition(b) & 4 ? 1 : -1); });
    return hits[hits.length - 1];
  }

  function tier(scope, n) {
    if (n === 0) return all(scope, TAGGED);
    if (n === 1) {
      var out = [];
      KNOWN.forEach(function (s) { all(scope, s).forEach(function (e) { if (out.indexOf(e) < 0) out.push(e); }); });
      return out;
    }
    return all(scope, 'button, input[type="submit"], a.btn, .btn, [role="button"]').filter(function (el) {
      var t = label(el); return GOOD.test(t) && !BAD.test(t);
    });
  }

  // data-save-shortcut="section": only while the cursor is inside the button's own section
  function eligible(el, focus) {
    if ((el.getAttribute('data-save-shortcut') || '').toLowerCase() !== 'section') return true;
    var sec = el.parentElement && el.parentElement.closest(SECTION);
    return !!(sec && focus && sec.contains(focus));
  }

  /* -> element | 'ambiguous' | null */
  function choose(cands, focus, heuristic) {
    if (!cands.length) return null;
    if (focus) {
      for (var a = focus; a && a.nodeType === 1; a = a.parentElement) {
        var inA = cands.filter(function (c) { return a.contains(c); });
        if (!inA.length) continue;
        if (inA.length === 1) return inA[0];
        var after = inA.filter(function (c) { return focus.compareDocumentPosition(c) & 4; });   // FOLLOWING
        return after.length ? after[0] : inA[inA.length - 1];
      }
    }
    if (cands.length === 1) return cands[0];
    return heuristic ? 'ambiguous' : cands[0];
  }

  /* -> {btn} | {busy:true} | {ambiguous:true} | null (nothing to save here) */
  function resolve(focus) {
    var scopes = [activeScope()];
    if (scopes[0] !== document) scopes.push(document);
    for (var si = 0; si < scopes.length; si++) {
      for (var n = 0; n < 3; n++) {
        var found = tier(scopes[si], n).filter(shown).filter(function (el) { return eligible(el, focus); });
        if (!found.length) continue;
        var ready = found.filter(enabled);
        if (!ready.length) return { busy: true };              // a save is already running: never fall through
        var pick = choose(ready, focus, n === 2);
        if (pick === 'ambiguous') return { ambiguous: true };
        if (pick) return { btn: pick };
      }
    }
    return null;
  }

  var note = null, noteT = 0;
  function say(msg) {
    try {
      if (!note) {
        note = document.createElement('div');
        note.setAttribute('role', 'status'); note.setAttribute('aria-live', 'polite');
        note.style.cssText = 'position:fixed;right:18px;bottom:18px;z-index:2147483000;max-width:360px;padding:10px 14px;'
          + 'border-radius:8px;background:#1f2937;color:#f3f4f6;font:13px/1.4 system-ui,sans-serif;'
          + 'box-shadow:0 6px 24px rgba(0,0,0,.35);transition:opacity .3s;pointer-events:none';
        document.body.appendChild(note);
      }
      note.textContent = msg; note.style.opacity = '1';
      clearTimeout(noteT); noteT = setTimeout(function () { note.style.opacity = '0'; }, 3500);
    } catch (_) {}
  }
  function flash(btn) {
    try { btn.animate([{ boxShadow: '0 0 0 3px rgba(91,155,255,.95)' }, { boxShadow: '0 0 0 0 rgba(91,155,255,0)' }], { duration: 900 }); } catch (_) {}
  }

  var last = 0;
  function handle(e, frameEl) {
    if (e.defaultPrevented) return;                          // a module's own Ctrl+S already took it
    if (e.altKey || e.shiftKey || !(e.ctrlKey || e.metaKey)) return;
    var k = (e.key || '').toLowerCase();                     // layout-aware (Dvorak: the S key is 'o')
    if (/^[a-z]$/.test(k) ? k !== 's' : e.code !== 'KeyS') return;   // physical key only for non-Latin layouts
    var focus = frameEl || (document.activeElement && document.activeElement !== document.body ? document.activeElement : null);
    var origin = frameEl || (e.target && e.target.nodeType === 1 ? e.target : null);
    if (origin && origin.closest && origin.closest('[data-cms-save-skip]')) return;

    var r = resolve(focus);
    if (!r) return;                                          // nothing to save here: leave the browser's default
    e.preventDefault();
    if (r.busy || e.repeat) return;
    if (r.ambiguous) { say('There is more than one Save here. Click into the part you want to save, then press ' + (e.metaKey ? 'Cmd' : 'Ctrl') + '+S.'); return; }
    var now = Date.now();
    if (now - last < 400) return;                            // one key press = one save
    last = now;
    flash(r.btn);
    r.btn.click();                                           // the module's own handler: checks, CSRF, "Processing…"
  }
  function onKey(e) { handle(e, null); }

  // Listen LAST so module handlers (document or window) run first and can claim the key.
  window.addEventListener('keydown', onKey, false);

  // Same-origin editor iframes (Page/Article visual editor, builders) — keys there never reach this page.
  function bridge(f) {
    try {
      var w = f.contentWindow;
      if (!w || w === window || w.__cmsSaveHotkey || w.__cmsSaveBridge) return;
      void w.document;                                       // throws when cross-origin
      w.__cmsSaveBridge = true;
      w.addEventListener('keydown', function (e) { handle(e, f); }, false);
    } catch (_) {}
  }
  document.addEventListener('load', function (e) {
    if (e.target && e.target.tagName === 'IFRAME') bridge(e.target);
  }, true);
  function late() {
    window.removeEventListener('keydown', onKey, false);
    window.addEventListener('keydown', onKey, false);
    all(document, 'iframe').forEach(bridge);
  }
  if (document.readyState === 'complete') late(); else window.addEventListener('load', late);
})();
