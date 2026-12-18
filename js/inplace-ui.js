/**
 * /js/inplace-ui.js  —  InPlace: in-place confirm / input / message / busy, NO browser popups.
 * never window.confirm / alert / prompt. The pressed button turns into "Processing…",
 * a question appears inline where the click was, results and errors show next to it (selectable, with Copy).
 *
 * API (frozen 12-03 — consumers may rely on exactly this):
 *   InPlace.busy(btn [, text])            -> done(restore=true)   button shows "Processing…", disabled; done() restores it
 *   InPlace.ask(btn, question [, opts])   -> Promise<boolean>     inline "question [Yes] [Cancel]" in the button's place
 *        (ask/input: btn null -> the last control the user pressed; none -> fail closed: false / null)
 *        opts: { yes:'Yes', no:'Cancel', danger:false }
 *   InPlace.input(btn, label [, opts])    -> Promise<string|null> inline field + [OK] [Cancel] in the button's place
 *        opts: { value:'', placeholder:'', ok:'OK', no:'Cancel', required:true, match:null (exact text required, e.g. 'CLEAR'),
 *                multiline:false }
 *   InPlace.say(anchor, message [, opts]) -> the message element  message shown right after anchor (or after the last
 *        clicked control when anchor is null). opts: { kind:'info'|'ok'|'error', timeout:ms (0 = stays; errors stay) }
 *        errors get a Copy button. Text is set with textContent (never HTML).
 *
 * Declarative (fail-closed — the control is type="button", so without this script nothing happens):
 *   <button type="button" data-inplace-ask="Delete this message?" [data-inplace-yes="Delete"] name="do" value="del">
 *      inside a <form>: click -> inline question -> Yes submits the form WITH the button's name/value, button shows
 *      "Processing…". On an <a href> with data-inplace-ask: Yes follows the link.
 *   <button type="submit" data-inplace-busy> : on submit the pressed button shows "Processing…" (submitter kept).
 *
 * Back/forward cache: buttons left on "Processing…" are restored on pageshow.
 */
(function () {
  'use strict';
  if (window.InPlace) return;

  var CSS = '.ipui-ask,.ipui-in{display:inline-flex;flex-wrap:wrap;align-items:center;gap:.4em;vertical-align:middle}' +
    '.ipui-q{font-weight:600;white-space:pre-line}.ipui-ask.danger .ipui-q{color:#b42318}' +
    '.ipui-ask button,.ipui-in button,.ipui-msg button{font:inherit;cursor:pointer;padding:.25em .8em;border-radius:6px;border:1px solid currentColor;background:transparent;color:inherit}' +
    '.ipui-ask .ipui-yes{background:#1d4ed8;border-color:#1d4ed8;color:#fff}.ipui-ask.danger .ipui-yes{background:#b42318;border-color:#b42318}' +
    '.ipui-in input,.ipui-in textarea{font:inherit;padding:.25em .5em;min-width:12em}' +
    '.ipui-msg{display:block;margin:.4em 0;padding:.45em .7em;border-radius:6px;border:1px solid #93c5fd;background:#eff6ff;color:#1e3a8a;' +
    'user-select:text;-webkit-user-select:text;white-space:pre-wrap;word-break:break-word;font-size:.95em;max-width:60em}' +
    '.ipui-msg.ok{border-color:#86efac;background:#f0fdf4;color:#14532d}.ipui-msg.error{border-color:#fca5a5;background:#fef2f2;color:#7f1d1d}' +
    '.ipui-msg .ipui-x{float:right;border:0;padding:0 .3em;margin-left:.5em;opacity:.6}.ipui-msg .ipui-copy{margin-left:.6em;font-size:.85em;padding:.1em .6em}' +
    '.ipui-busy{cursor:progress!important;font-style:italic;opacity:1!important}';
  function addCss() {
    if (document.getElementById('ipui-css')) return;
    var s = document.createElement('style'); s.id = 'ipui-css'; s.textContent = CSS; (document.head || document.documentElement).appendChild(s);
  }

  var lastCtl = null;   // the last control the user pressed: where a message with no anchor appears
  document.addEventListener('pointerdown', function (e) { var c = e.target.closest && e.target.closest('button,a,input,select,textarea,[role=button]'); if (c) lastCtl = c; }, true);
  document.addEventListener('keydown', function (e) { if (e.key === 'Enter' || e.key === ' ') { var a = document.activeElement; if (a && a !== document.body) lastCtl = a; } }, true);

  function el(tag, cls, text) { var n = document.createElement(tag); if (cls) n.className = cls; if (text != null) n.textContent = text; return n; }

  function busy(btn, text) {
    if (!btn) return function () {};
    if (btn.getAttribute('data-ipui-label') == null) btn.setAttribute('data-ipui-label', btn.tagName === 'INPUT' ? btn.value : btn.innerHTML);
    var wasDis = btn.disabled;
    btn.classList.add('ipui-busy'); btn.setAttribute('aria-busy', 'true');
    if (btn.tagName === 'INPUT') btn.value = text || 'Processing…'; else btn.textContent = text || 'Processing…';
    btn.disabled = true;
    return function done(restore) {
      if (restore === false) return;
      var l = btn.getAttribute('data-ipui-label');
      if (l != null) { if (btn.tagName === 'INPUT') btn.value = l; else btn.innerHTML = l; }
      btn.removeAttribute('data-ipui-label'); btn.classList.remove('ipui-busy'); btn.removeAttribute('aria-busy'); btn.disabled = wasDis;
    };
  }

  // Replace btn visually with a box; returns restore()
  // No anchor given (handler fired from an inline onclick with no reference): use the last control pressed, if still on the page.
  function pick(btn) { if (btn) return btn; return (lastCtl && lastCtl.isConnected && lastCtl !== document.body) ? lastCtl : null; }

  function swapIn(btn, box) {
    var prevDisplay = btn.style.display;
    btn.parentNode.insertBefore(box, btn.nextSibling);
    btn.style.display = 'none';
    return function () { if (box.parentNode) box.parentNode.removeChild(box); btn.style.display = prevDisplay; };
  }

  function ask(btn, question, opts) {
    opts = opts || {}; addCss();
    btn = pick(btn);
    return new Promise(function (resolve) {
      if (!btn || !btn.parentNode) { resolve(false); return; }   // fail closed
      if (btn.getAttribute('data-ipui-open')) { resolve(false); return; }
      btn.setAttribute('data-ipui-open', '1');
      var box = el('span', 'ipui-ask' + (opts.danger ? ' danger' : '')); box.setAttribute('role', 'group');
      var q = el('span', 'ipui-q', question); var y = el('button', 'ipui-yes', opts.yes || 'Yes'); var n = el('button', 'ipui-no', opts.no || 'Cancel');
      y.type = 'button'; n.type = 'button'; box.appendChild(q); box.appendChild(y); box.appendChild(n);
      var restore = swapIn(btn, box);
      function end(v) { restore(); btn.removeAttribute('data-ipui-open'); document.removeEventListener('keydown', esc, true); if (!v) try { btn.focus(); } catch (x) {} resolve(v); }
      function esc(e) { if (e.key === 'Escape') { e.preventDefault(); end(false); } }
      y.addEventListener('click', function (e) { e.preventDefault(); e.stopPropagation(); end(true); });
      n.addEventListener('click', function (e) { e.preventDefault(); e.stopPropagation(); end(false); });
      document.addEventListener('keydown', esc, true);
      try { n.focus(); } catch (x) {}
    });
  }

  function input(btn, label, opts) {
    opts = opts || {}; addCss();
    btn = pick(btn);
    return new Promise(function (resolve) {
      if (!btn || !btn.parentNode) { resolve(null); return; }
      if (btn.getAttribute('data-ipui-open')) { resolve(null); return; }
      btn.setAttribute('data-ipui-open', '1');
      var box = el('span', 'ipui-in'); box.setAttribute('role', 'group');
      var lab = el('label', 'ipui-q', label);
      var f = el(opts.multiline ? 'textarea' : 'input');
      if (!opts.multiline) f.type = 'text';
      f.value = opts.value || ''; if (opts.placeholder) f.placeholder = opts.placeholder;
      var id = 'ipui-f' + Math.random().toString(36).slice(2, 8); f.id = id; lab.htmlFor = id;
      var ok = el('button', 'ipui-yes', opts.ok || 'OK'); var no = el('button', 'ipui-no', opts.no || 'Cancel'); ok.type = 'button'; no.type = 'button';
      var hint = el('span', 'ipui-hint'); hint.style.cssText = 'color:#b42318;font-size:.9em';
      box.appendChild(lab); box.appendChild(f); box.appendChild(ok); box.appendChild(no); box.appendChild(hint);
      var restore = swapIn(btn, box);
      function end(v) { restore(); btn.removeAttribute('data-ipui-open'); if (v == null) try { btn.focus(); } catch (x) {} resolve(v); }
      function submit() {
        var v = f.value;
        if (opts.match != null && v.trim() !== String(opts.match)) { hint.textContent = 'Type ' + opts.match + ' to go ahead.'; f.focus(); return; }
        if (opts.required !== false && opts.match == null && v.trim() === '') { hint.textContent = 'Please fill this in.'; f.focus(); return; }
        end(v);
      }
      ok.addEventListener('click', function (e) { e.preventDefault(); e.stopPropagation(); submit(); });
      no.addEventListener('click', function (e) { e.preventDefault(); e.stopPropagation(); end(null); });
      f.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') { e.preventDefault(); end(null); }
        else if (e.key === 'Enter' && (!opts.multiline || e.ctrlKey || e.metaKey)) { e.preventDefault(); submit(); }
      });
      try { f.focus(); f.select(); } catch (x) {}
    });
  }

  function say(anchor, message, opts) {
    opts = opts || {}; addCss();
    var kind = opts.kind || 'info';
    var a = anchor || lastCtl;
    if (a && !a.isConnected) a = null;
    if (a && a.style && a.style.display === 'none' && a.nextSibling) a = a.nextSibling;   // anchor swapped out by ask/input
    // one message per anchor: replace the previous one
    var prev = a && a.nextElementSibling && a.nextElementSibling.classList && a.nextElementSibling.classList.contains('ipui-msg') ? a.nextElementSibling : null;
    if (prev) prev.parentNode.removeChild(prev);
    var m = el('div', 'ipui-msg ' + kind); m.setAttribute('role', kind === 'error' ? 'alert' : 'status');
    var x = el('button', 'ipui-x', '×'); x.type = 'button'; x.title = 'Dismiss'; x.setAttribute('aria-label', 'Dismiss');
    x.addEventListener('click', function () { if (m.parentNode) m.parentNode.removeChild(m); });
    m.appendChild(x);
    m.appendChild(document.createTextNode(String(message == null ? '' : message)));
    if (kind === 'error') {
      var c = el('button', 'ipui-copy', 'Copy'); c.type = 'button';
      c.addEventListener('click', function () {
        var t = String(message); var okd = function () { c.textContent = 'Copied'; setTimeout(function () { c.textContent = 'Copy'; }, 1500); };
        if (navigator.clipboard && navigator.clipboard.writeText) navigator.clipboard.writeText(t).then(okd, function () { selectIn(m); });
        else selectIn(m);
      });
      m.appendChild(c);
    }
    if (a && a.parentNode) {
      // inside an inline context (a row of buttons) put it after the row's block container so layout holds
      var host = a; var p = a.parentNode;
      while (p && p !== document.body && getComputedStyle(p).display.indexOf('inline') === 0) { host = p; p = p.parentNode; }
      host.parentNode.insertBefore(m, host.nextSibling);
    } else {
      // no anchor at all: bottom-right corner (never the top of the page)
      m.style.cssText = 'position:fixed;right:16px;bottom:16px;z-index:99999;max-width:min(32em,90vw);box-shadow:0 4px 18px rgba(0,0,0,.18)';
      document.body.appendChild(m);
    }
    var to = opts.timeout != null ? opts.timeout : (kind === 'error' ? 0 : 6000);
    if (to > 0) setTimeout(function () { if (m.parentNode) m.parentNode.removeChild(m); }, to);
    return m;
  }
  function selectIn(n) { try { var r = document.createRange(); r.selectNodeContents(n); var s = getSelection(); s.removeAllRanges(); s.addRange(r); } catch (x) {} }

  function submitWith(form, btn) {
    var h = null;
    if (btn.name) { h = document.createElement('input'); h.type = 'hidden'; h.name = btn.name; h.value = btn.value; h.setAttribute('data-ipui-h', '1'); form.appendChild(h); }
    // requestSubmit fires the form's submit listeners (pages that save in place with fetch, guards); the hidden input carries name/value
    if (typeof form.requestSubmit === 'function') {
      var prevented = false, spy = function (e) { prevented = e.defaultPrevented; };
      window.addEventListener('submit', spy);                      // bubbles last: sees whether a page script took the submit over
      var done = busy(btn);
      try { form.requestSubmit(); } finally { window.removeEventListener('submit', spy); }
      if (prevented) { done(); if (h && h.parentNode) h.parentNode.removeChild(h); }   // handled in the page (fetch): it owns its own buttons
      else Array.prototype.forEach.call(form.querySelectorAll('button,input[type=submit]'), function (b) { b.disabled = true; });
      return;
    }
    busy(btn);
    Array.prototype.forEach.call(form.querySelectorAll('button,input[type=submit]'), function (b) { b.disabled = true; });
    HTMLFormElement.prototype.submit.call(form);
  }

  // Declarative: data-inplace-ask
  document.addEventListener('click', function (e) {
    var t = e.target.closest && e.target.closest('[data-inplace-ask]');
    if (!t) return;
    e.preventDefault(); e.stopPropagation();
    var form = t.form || t.closest('form');
    ask(t, t.getAttribute('data-inplace-ask'), { yes: t.getAttribute('data-inplace-yes') || 'Yes', no: t.getAttribute('data-inplace-no') || 'Cancel',
      danger: t.hasAttribute('data-inplace-danger') }).then(function (ok) {
      if (!ok) return;
      if (t.tagName === 'A' && t.href) { busy(t); location.href = t.href; return; }
      if (form) {
        if (typeof form.reportValidity === 'function' && !form.reportValidity()) return;
        submitWith(form, t);
      }
    });
  }, true);

  // Declarative: data-inplace-busy on submit buttons
  document.addEventListener('submit', function (e) {
    var f = e.target, s = e.submitter;
    if (!s || !s.hasAttribute || !s.hasAttribute('data-inplace-busy')) return;
    if (f.getAttribute('data-ipui-sent')) { e.preventDefault(); return; }
    setTimeout(function () { if (e.defaultPrevented) return; f.setAttribute('data-ipui-sent', '1');
      busy(s); }, 0);   // the form data (with the submitter's name/value) was already taken at submit time
  });

  // Back/forward cache: never come back to a page stuck on "Processing…"
  window.addEventListener('pageshow', function (e) {
    if (!e.persisted) return;
    Array.prototype.forEach.call(document.querySelectorAll('.ipui-busy'), function (b) {
      var l = b.getAttribute('data-ipui-label'); if (l != null) { if (b.tagName === 'INPUT') b.value = l; else b.innerHTML = l; }
      b.removeAttribute('data-ipui-label'); b.classList.remove('ipui-busy'); b.removeAttribute('aria-busy'); b.disabled = false;
    });
    Array.prototype.forEach.call(document.querySelectorAll('input[data-ipui-h]'), function (h) { h.parentNode.removeChild(h); });
    Array.prototype.forEach.call(document.querySelectorAll('form[data-ipui-sent],form[data-gob-busy]'), function (f) {
      f.removeAttribute('data-ipui-sent'); f.removeAttribute('data-gob-busy');
      Array.prototype.forEach.call(f.querySelectorAll('button,input[type=submit]'), function (b) { b.disabled = false; });
    });
  });

  window.InPlace = { busy: busy, ask: ask, input: input, say: say, version: '2026.12.03' };
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', addCss); else addCss();
})();
