/* Luminal shared Tidy tools.
 *   LuminalTidy.html(str)  - the HTML Tidy: the SAME prettifier as Page Manager's "Pretty" button
 *                            (pmPrettyHtml in page-manager-edit.js, copied verbatim; Page Manager keeps its own copy).
 *   LuminalTidy.css(str)   - CSS Tidy: one rule per block, 2-space indented declarations, comments kept.
 *                            Never changes a value; @media / @supports nesting, strings and url() are left intact.
 *   LuminalTidy.wire(btn, textarea, kind, msgEl) - button behaviour: shows "Processing…" in place, tidies only the
 *                            editor text (nothing is saved), reports errors beside the button. No browser popups.
 */
(function (root) {
  'use strict';
  if (root.LuminalTidy) return;

  function htmlTidy(html) {
    if (!html) return '';
    var VOID = /^<(br|img|hr|input|meta|link|source|area|base|col|embed|param|track|wbr)\b/i;
    var INLINE_TEXT_OK = /^(p|h[1-6]|li|figcaption|blockquote|span|strong|em|b|i|a|code|small|sub|sup|u|s|kbd|mark|time|abbr|label|button|caption|td|th|summary|title|option)$/i;
    html = html.replace(/>\s+</g, '><').trim();
    var parts = html.split(/(<[^>]+>)/).filter(Boolean);
    var tab = '  ';
    var out = '';
    var depth = 0;
    for (var i = 0; i < parts.length; i++) {
      var tk = parts[i];
      if (tk[0] === '<' && tk[1] === '!') {
        out += tab.repeat(depth) + tk + '\n';
      } else if (tk.startsWith('</')) {
        depth = Math.max(0, depth - 1);
        out += tab.repeat(depth) + tk + '\n';
      } else if (tk[0] === '<') {
        var tag = tk.match(/^<\s*([a-zA-Z0-9-]+)/);
        var name = tag ? tag[1] : '';
        out += tab.repeat(depth) + tk;
        if (INLINE_TEXT_OK.test(name) && parts[i+1] && parts[i+1][0] !== '<') {
          var textTk = parts[i+1];
          var closeTk = parts[i+2];
          var closeRe = new RegExp('^</\\s*' + name + '\\s*>', 'i');
          if (closeTk && closeRe.test(closeTk)) {
            out += textTk + closeTk + '\n';
            i += 2;
            continue;
          }
        }
        out += '\n';
        if (!tk.endsWith('/>') && !VOID.test(tk)) depth++;
      } else {
        var text = tk.trim();
        if (text) out += tab.repeat(depth) + text + '\n';
      }
    }
    return out.trimEnd();
  }

  // CSS Tidy: a single-pass scanner. Strings, comments, url(...) and (...) groups are copied atomically,
  // so a "{", "}" or ";" inside them never splits anything.
  function cssTidy(src) {
    src = String(src == null ? '' : src).replace(/\r\n?/g, '\n');
    var n = src.length, i = 0, depth = 0, par = 0, buf = '', out = '', IND = '  ';
    function pad() { return new Array(depth + 1).join(IND); }
    function line(s) { out += pad() + s + '\n'; }
    function blankBefore() { if (out && out.slice(-2) !== '\n\n') out += '\n'; }
    function space() { if (buf && buf.slice(-1) !== ' ') buf += ' '; }
    function flushDecl(addSemi) {
      var t = buf.trim(); buf = '';
      if (!t) return;
      if (t.charAt(0) !== '@' && depth > 0) {                      // "prop:value" -> "prop: value" (first colon only)
        var m = /^(--[^\s:]*|[^\s:]+)\s*:\s*([\s\S]*)$/.exec(t);
        if (m && m[2]) t = m[1] + ': ' + m[2];
      }
      line(t + (addSemi && t.slice(-1) !== ';' ? ';' : ''));
    }
    while (i < n) {
      var c = src.charAt(i);
      if (c === '/' && src.charAt(i + 1) === '*') {                // comment: kept verbatim
        var e = src.indexOf('*/', i + 2); e = e < 0 ? n : e + 2;
        var cm = src.slice(i, e); i = e;
        if (!buf.trim() && par === 0) { if (depth === 0) blankBefore(); line(cm); buf = ''; }
        else buf += cm;
      } else if (c === '"' || c === "'") {                         // string, with escapes
        var j = i + 1;
        while (j < n && src.charAt(j) !== c) { if (src.charAt(j) === '\\') j++; j++; }
        j = Math.min(n, j + 1); buf += src.slice(i, j); i = j;
      } else if (c === '\\') { buf += src.substr(i, 2); i += 2;
      } else if ((c === 'u' || c === 'U') && /^url\(/i.test(src.substr(i, 4))) {
        var k = i + 4; while (k < n && /\s/.test(src.charAt(k))) k++;
        if (src.charAt(k) === '"' || src.charAt(k) === "'") { buf += src.slice(i, k); i = k; }   // quoted url: string rule handles it
        else { var cl = src.indexOf(')', k); cl = cl < 0 ? n : cl + 1; buf += src.slice(i, cl); i = cl; }   // raw url: ; { } inside stay
      } else if (c === '(') { par++; buf += c; i++;
      } else if (c === ')') { if (par > 0) par--; buf += c; i++;
      } else if (par > 0) { if (/\s/.test(c)) space(); else buf += c; i++;
      } else if (c === '{') {
        var sel = buf.trim(); buf = '';
        if (depth === 0) blankBefore();
        line((sel ? sel + ' ' : '') + '{'); depth++; i++;
      } else if (c === '}') {
        flushDecl(true); if (depth > 0) depth--;
        line('}'); i++;
        if (depth === 0) out += '\n';
      } else if (c === ';') { buf += ';'; flushDecl(false); i++;
      } else if (/\s/.test(c)) { space(); i++;
      } else { buf += c; i++; }
    }
    var tail = buf.trim(); buf = '';
    if (tail) line(tail);
    return out.replace(/\n{3,}/g, '\n\n').replace(/^\n+/, '').trimEnd();
  }

  function setText(ta, v) {                                        // keeps the browser's own Undo working where it can
    ta.focus(); ta.select();
    var ok = false; try { ok = document.execCommand('insertText', false, v); } catch (e) {}
    if (!ok || ta.value !== v) ta.value = v;
    try { ta.setSelectionRange(0, 0); ta.scrollTop = 0; } catch (e) {}
    ta.dispatchEvent(new Event('input', { bubbles: true }));
  }

  function wire(btn, ta, kind, msg) {
    if (!btn || !ta) return;
    var label = btn.innerHTML, timer = 0;
    function say(t, bad) {
      if (!msg) return;
      clearTimeout(timer); msg.textContent = t; msg.className = 'hbm-tidy-msg' + (bad ? ' bad' : ' ok');
      if (!bad && t) timer = setTimeout(function () { msg.textContent = ''; msg.className = 'hbm-tidy-msg'; }, 6000);
    }
    btn.addEventListener('click', function () {
      if (btn.disabled) return;
      btn.disabled = true; btn.innerHTML = 'Processing…'; say('');
      setTimeout(function () {                                     // let "Processing…" paint first
        try {
          var before = ta.value;
          if (!before.trim()) { say('Nothing to tidy.', false); return; }
          var after = kind === 'css' ? cssTidy(before) : htmlTidy(before);
          if (after === before) say('Already tidy.', false);
          else { setText(ta, after); say('Tidied. Not saved until you press Save.', false); }
        } catch (err) {
          say('Tidy failed: ' + (err && err.message ? err.message : 'unknown error') + '. Your text was not changed.', true);
        } finally { btn.disabled = false; btn.innerHTML = label; }
      }, 30);
    });
  }

  root.LuminalTidy = { html: htmlTidy, css: cssTidy, wire: wire };
})(window);
