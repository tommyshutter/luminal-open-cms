/**
 * Luminal CMS — BlogManager 2.1: readers on the public pages
 * @file /admin/modules/BlogManager/js/blog-readers.js
 *
 * Developed for & licensed to Brightborn Group for Luminal CMS by Tim Morgan & Morphient AI
 *
 * The sign-up box (email → 6-digit code, typed in place; the emailed link works too), the comment threads under
 * posts and podcast episodes (with emoji reactions), the member dashboard and the email-link pages. No browser
 * popups: a pressed button turns into "Processing…" in place and the answer appears where the click was. Text from
 * people is always set as text (never as HTML); links in comments are built as elements.
 * threaded replies (an in-place reply box under the comment answered; "Comment removed"
 * keeps a deleted comment's replies in place), the hidden bot field and the signed form-time token on every comment
 * POST (one fresh try when the token is stale), [[comments]] threads carrying their signed claim, links to #c-<id>
 * scroll to that comment, and the dashboard's "Replies to my comments" switch.
 */
(function () {
  'use strict';
  if (window.BMR) { window.BMR.init(document); return; }
  var API = '/blog/api?a=', stP = null;

  function el(t, c, x) { var e = document.createElement(t); if (c) e.className = c; if (x !== undefined && x !== null) e.textContent = x; return e; }
  function btn(t, c) { var b = el('button', 'bmr-btn' + (c ? ' ' + c : ''), t); b.type = 'button'; return b; }
  function abs(u) { try { return new URL(u, location.href).href; } catch (e) { return u; } }
  function json(r) { return r.json().catch(function () { return { ok: false, error: 'Something went wrong. Please try again.' }; }); }
  var OFFLINE = { ok: false, error: 'No answer from the site. Please try again.' };
  var RX = ['👍', '❤️', '😂', '😮', '😢', '🔥'];
  var RX_NAME = ['thumbs up', 'heart', 'laughing', 'surprised', 'sad', 'fire'];   // RX is the fallback; the server's list (state/comments 'reactions') wins

  function state(force) {
    if (stP && !force) return stP;
    stP = fetch(API + 'state', { credentials: 'same-origin', headers: { Accept: 'application/json' } }).then(json).catch(function () { return OFFLINE; });
    return stP;
  }
  function get(q) { return fetch(API + q, { credentials: 'same-origin', headers: { Accept: 'application/json' } }).then(json).catch(function () { return OFFLINE; }); }
  function post(a, body, retried) {
    return state(!!retried).then(function (s) {
      if (!s || !s.ok) return s && s.error ? s : OFFLINE;
      return fetch(API + a, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-BMR-CSRF': s.csrf }, body: JSON.stringify(body) })
        .then(json).catch(function () { return OFFLINE; })
        .then(function (r) {
          /* a refused POST ("stale": the page's token no longer matches) gets ONE fresh token and one more go, silently */
          if (r && r.stale && !retried) { stP = null; return post(a, body, true); }
          return r;
        });
    });
  }
  /* A failed send says what happened in plain words and how to try again (the button is live again, the address stays typed). */
  function failText(r) { var e = (r && r.error) || 'That did not work.'; return /try again|later|reload/i.test(e) ? e : e + ' Please try again.'; }
  function busy(b, on) {
    if (on) { b.setAttribute('data-label', b.textContent); b.textContent = 'Processing…'; b.disabled = true; b.setAttribute('aria-busy', 'true'); }
    else { b.textContent = b.getAttribute('data-label') || b.textContent; b.disabled = false; b.removeAttribute('aria-busy'); }
  }
  function say(box, text, kind) {
    var m = box.querySelector(':scope > .bmr-msg') || box.appendChild(el('p', 'bmr-msg'));
    m.setAttribute('role', 'status'); m.setAttribute('aria-live', 'polite');
    m.textContent = text || ''; if (kind) m.setAttribute('data-kind', kind); else m.removeAttribute('data-kind');
  }
  function sayIn(m, text, kind) { if (!m) return; m.textContent = text || ''; if (kind) m.setAttribute('data-kind', kind); else m.removeAttribute('data-kind'); }
  function emailOk(v) { return /^[^\s@<>"]+@[^\s@<>"]+\.[^\s@<>"]+$/.test(v) && v.length <= 254; }
  function when(t) { try { return new Date(t * 1000).toLocaleDateString(undefined, { year: 'numeric', month: 'short', day: 'numeric' }); } catch (e) { return ''; } }
  var JOINED = /[?&]joined=1\b/.test(location.search);
  function joined() { return JOINED; }
  function dropParam(name) {
    try { var u = new URL(location.href); if (!u.searchParams.has(name)) return; u.searchParams.delete(name); history.replaceState(null, '', u.pathname + (u.search ? u.search : '') + u.hash); } catch (e) {}
  }
  function dashLink(text) { var a = el('a', '', text || 'Your dashboard'); a.href = '/blog/account'; return a; }

  /* ── an email box: step 1 the address, step 2 the 6-digit code (in place) ──
     done(r) runs after a good code with the API answer ({reader, first, message, ret}). */
  function emailForm(box, intent, ret, label, done) {
    var f = el('form', 'bmr-form'); f.noValidate = true;
    var id = 'bmr-i-' + Math.random().toString(36).slice(2, 9);
    var lab = el('label', 'bmr-sr', 'Email address'); lab.htmlFor = id;
    var inp = el('input'); inp.type = 'email'; inp.id = id; inp.name = 'email'; inp.maxLength = 254; inp.autocomplete = 'email'; inp.inputMode = 'email'; inp.placeholder = 'you@example.com'; inp.required = true;
    var hp = el('input', 'bmr-hp'); hp.type = 'text'; hp.name = 'website'; hp.tabIndex = -1; hp.autocomplete = 'off'; hp.setAttribute('aria-hidden', 'true');
    var b = el('button', 'bmr-btn', label || 'Send my code'); b.type = 'submit';
    f.append(lab, inp, hp, b);
    wireEmail(box, f, intent, ret, done);
    return f;
  }
  function wireEmail(box, f, intent, ret, done) {
    if (f.__bmr) return; f.__bmr = 1;
    f.addEventListener('submit', function (e) {
      e.preventDefault();
      var inp = f.querySelector('input[name=email]'), hp = f.querySelector('input[name=website]'), b = f.querySelector('button[type=submit]');
      var v = (inp.value || '').trim();
      if (!emailOk(v)) { say(box, 'Please enter a valid email address.', 'error'); inp.focus(); return; }
      busy(b, true); say(box, '');
      post('signup', { email: v, website: hp ? hp.value : '', intent: intent, ret: ret || location.pathname }).then(function (r) {
        busy(b, false);
        if (!r.ok) { say(box, failText(r), 'error'); inp.focus(); return; }
        f.hidden = true;
        codeStep(box, f, v, intent, ret, done, r.message);
      });
    });
  }
  function codeStep(box, emailF, email, intent, ret, done, message) {
    var old = box.querySelector('.bmr-codeform'); if (old) old.remove();
    var cf = el('form', 'bmr-form bmr-codeform'); cf.noValidate = true;
    var id = 'bmr-c-' + Math.random().toString(36).slice(2, 9);
    var lab = el('label', '', 'Enter the 6-digit code we emailed to ' + email); lab.htmlFor = id; lab.style.flexBasis = '100%';
    var inp = el('input', 'bmr-code'); inp.id = id; inp.type = 'text'; inp.name = 'code'; inp.inputMode = 'numeric'; inp.autocomplete = 'one-time-code';
    inp.maxLength = 6; inp.pattern = '[0-9]{6}'; inp.placeholder = '000000'; inp.required = true;
    var vb = el('button', 'bmr-btn', 'Verify'); vb.type = 'submit';
    var row = el('div', 'bmr-row'); row.style.flexBasis = '100%';
    var again = el('button', 'bmr-link', 'Send a new code'), other = el('button', 'bmr-link', 'Use a different email');
    again.type = 'button'; other.type = 'button'; other.style.marginLeft = '16px';
    row.append(again, other);
    cf.append(lab, inp, vb, row);
    var before = box.querySelector(':scope > .bmr-lists') || box.querySelector(':scope > .bmr-msg');
    box.insertBefore(cf, before);
    say(box, (message || 'Check your inbox.') + ' Or press the button in that email.');
    inp.focus();
    inp.addEventListener('input', function () { var d = inp.value.replace(/\D+/g, '').slice(0, 6); if (d !== inp.value) inp.value = d; });
    other.addEventListener('click', function () { cf.remove(); emailF.hidden = false; say(box, ''); var i = emailF.querySelector('input[name=email]'); if (i) i.focus(); });
    again.addEventListener('click', function () {
      busy(again, true);
      post('signup', { email: email, website: '', intent: intent, ret: ret || location.pathname }).then(function (r) {
        busy(again, false);
        say(box, r.ok ? 'A new code is on its way (the old one stops working). It can take a minute; check your spam folder too.' : failText(r), r.ok ? '' : 'error');
      });
    });
    cf.addEventListener('submit', function (e) {
      e.preventDefault();
      var c = (inp.value || '').replace(/\D+/g, '');
      if (c.length !== 6) { say(box, 'The code has 6 digits.', 'error'); inp.focus(); return; }
      busy(vb, true); say(box, '');
      post('verify', { email: email, code: c }).then(function (r) {
        if (!r.ok) { busy(vb, false); say(box, r.error || 'That code did not work.', 'error'); inp.select(); return; }
        stP = null;
        cf.remove();
        say(box, r.message || 'You are signed in.');
        if (done) done(r);
      });
    });
  }

  /* ── [[blog-signup]], the box under each post, a free post's gate, the dashboard sign-in ── */
  function signedInRow(box, reader, justJoined) {
    var row = el('div', 'bmr-row');
    if (reader.subscribed) {
      row.append(el('span', '', justJoined ? 'You are in. New posts will come to your inbox.' : 'You are subscribed' + (reader.name ? ', ' + reader.name : '') + '. New posts come to your inbox.'));
    } else {
      var on = btn('Email me new posts');
      row.append(el('span', '', 'You are signed in. New-post emails from the blog are off.'), on);
      on.addEventListener('click', function () {
        busy(on, true);
        post('subs', { list: 'blog', on: true }).then(function (r) { busy(on, false); if (r.ok) { on.remove(); row.firstChild.textContent = 'Done: new posts will come to your inbox.'; } else say(box, r.error, 'error'); });
      });
    }
    row.append(dashLink('Your dashboard'));
    return row;
  }
  function signupBox(box) {
    if (box.__bmr) return; box.__bmr = 1;
    var f = box.querySelector('form.bmr-form'), lists = box.querySelector(':scope > .bmr-lists');
    var intent = box.getAttribute('data-intent') || 'subscribe', ret = box.getAttribute('data-ret') || location.pathname;
    function done(r) {
      if (box.getAttribute('data-gate') === '1' || /^\/blog\/account\b/.test(location.pathname)) { location.reload(); return; }
      if (f) f.hidden = true;
      box.insertBefore(signedInRow(box, r.reader || {}, !!r.first), lists || box.querySelector(':scope > .bmr-msg'));
      document.querySelectorAll('section[data-bmr=comments], .bmr-ep section[data-thread]').forEach(function (sec) { if (sec.__bmr) reloadThread(sec); });   // the threads on the page open their composer
    }
    if (f) wireEmail(box, f, intent, ret, done);
    state().then(function (s) {
      if (!s || !s.ok || !s.reader) { if (joined()) say(box, 'Check your inbox for the code.'); return; }
      if (f) f.hidden = true;
      if (lists && !joined()) lists.hidden = true;
      var note = box.querySelector(':scope > .bmr-note'); if (note) note.hidden = true;
      box.insertBefore(signedInRow(box, s.reader, joined()), lists || box.querySelector(':scope > .bmr-msg'));
    });
  }

  /* ── one comment ── */
  function linkify(p, text) {
    var parts = text.split(/(https?:\/\/[^\s<>"']+)/i);
    parts.forEach(function (part, i) {
      if (i % 2 === 1) {
        var url = part.replace(/[.,;:!?)]+$/, ''), tail = part.slice(url.length);
        if (/^https?:\/\//i.test(url)) { var a = el('a', '', url); a.href = url; a.rel = 'nofollow ugc noopener'; a.target = '_blank'; p.append(a); }
        else p.append(document.createTextNode(url));
        if (tail) p.append(document.createTextNode(tail));
      } else if (part) p.append(document.createTextNode(part));
    });
  }
  function reactions(c, thread, ctx) {
    var bar = el('div', 'bmr-rx'); bar.setAttribute('role', 'group'); bar.setAttribute('aria-label', 'Reactions');
    var msg = el('p', 'bmr-msg'); msg.setAttribute('role', 'status'); msg.setAttribute('aria-live', 'polite');
    var counts = c.rx || {}, mine = c.myrx || '', set = ctx.rx && ctx.rx.length ? ctx.rx : RX;
    function paint() {
      bar.textContent = '';
      set.forEach(function (e, i) {
        var n = counts[e] || 0, b = el('button', '', n ? e + ' ' + n : e); b.type = 'button';
        b.setAttribute('aria-pressed', mine === e ? 'true' : 'false');
        var nm = RX.indexOf(e) >= 0 ? RX_NAME[RX.indexOf(e)] : e;
        b.setAttribute('aria-label', 'React ' + nm + (n ? ' (' + n + ')' : ''));
        b.addEventListener('click', function () {
          if (!ctx.reader) { sayIn(msg, 'Sign in below to react.', 'error'); return; }
          if (ctx.state !== 'open') { sayIn(msg, 'This conversation is closed.', 'error'); return; }
          busy(b, true); sayIn(msg, '');
          post('react', { thread: thread, id: c.id, emoji: e }).then(function (r) {
            if (!r.ok) { busy(b, false); sayIn(msg, r.error || 'It could not be saved.', 'error'); return; }
            counts = r.rx || {}; mine = r.myrx || ''; paint();
            var nb = bar.querySelectorAll('button')[i]; if (nb) nb.focus();
          });
        });
        bar.append(b);
      });
    }
    paint();
    var wrap = el('div'); wrap.append(bar, msg);
    return wrap;
  }
  /* threads hold replies. A comment row is an <article> with its replies in a <div class="bmr-replies"> under it;
     a removed comment that still has replies shows as "Comment removed" so the conversation keeps its place. */
  function commentEl(c, thread, onGone, ctx, depth) {
    depth = depth || 0;
    var d = el('article', 'bmr-c' + (c.removed ? ' bmr-c--gone' : '')); d.id = 'c-' + c.id; d.setAttribute('data-depth', String(depth));
    if (c.removed) {
      d.append(el('p', 'bmr-note bmr-c-gone', 'Comment removed.'));
    } else {
      var h = el('div', 'bmr-c-head'); h.append(el('b', '', c.name || 'Member'));
      var t = el('time', '', when(c.at)); t.dateTime = new Date(c.at * 1000).toISOString(); h.append(t);
      if (c.re && c.parent && ctx && ctx.names && ctx.names[c.parent] !== c.re) h.append(el('span', 'bmr-c-re', 'replying to ' + c.re));
      if (c.held) h.append(el('span', 'bmr-c-held', 'Waiting for approval: only you can see it'));
      var body = el('div', 'bmr-c-body');
      String(c.body || '').split(/\n{2,}/).forEach(function (para) { if (!para.trim()) return; var p = el('p'); linkify(p, para); body.append(p); });
      d.append(h, body);
      if (!c.held && ctx) d.append(reactions(c, thread, ctx));
      var row = el('div', 'bmr-row bmr-c-tools');
      if (!c.held && ctx && ctx.state === 'open' && ctx.depth > 1) {
        var rb = btn('Reply', 'bmr-btn--quiet bmr-reply'); rb.setAttribute('aria-expanded', 'false');
        rb.addEventListener('click', function () { if (ctx.reply) ctx.reply(c, d, rb); });
        row.append(rb);
      }
      if (c.mine) deleteRow(thread, c.id, function () { if (onGone) onGone(d, c); }, null, row);
      if (row.childNodes.length) d.append(row);
    }
    var kids = el('div', 'bmr-replies'); kids.hidden = true; d.append(kids);
    return d;
  }
  /* Delete: the button row asks in place ("Delete this comment?" + Yes / Keep) */
  function deleteRow(thread, id, gone, existing, into) {
    var row = existing || into || el('div', 'bmr-row'), del = existing ? existing.querySelector('[data-f=del]') : btn('Delete', 'bmr-btn--quiet');
    if (!existing) row.append(del);
    del.addEventListener('click', function () {
      var before = Array.prototype.slice.call(row.childNodes);       // put back exactly what was there on "Keep"
      row.textContent = ''; var yes = btn('Yes, delete', 'bmr-btn--quiet'), no = btn('Keep', 'bmr-btn--quiet');
      row.append(el('span', '', 'Delete this comment?'), yes, no); yes.focus();
      no.addEventListener('click', function () { row.textContent = ''; before.forEach(function (n) { row.append(n); }); del.focus(); });
      yes.addEventListener('click', function () {
        busy(yes, true);
        post('delete', { thread: thread, id: id }).then(function (r) { if (r.ok) gone(); else { busy(yes, false); row.append(el('span', 'bmr-msg', r.error || 'It could not be deleted.')); } });
      });
    });
    return row;
  }

  /* ── a thread: the tree + the composer (or the sign-in box) ── */
  function thread(sec) {
    if (sec.__bmr) return; sec.__bmr = 1;
    var k = sec.getAttribute('data-thread'), list = sec.querySelector('.bmr-list'), comp = sec.querySelector('.bmr-compose');
    if (!list) { list = el('div', 'bmr-list'); sec.append(list); }
    if (!comp) { comp = el('div', 'bmr-compose'); sec.append(comp); }
    list.textContent = ''; list.append(el('p', 'bmr-note', 'Loading comments…'));
    Promise.all([get('comments&thread=' + encodeURIComponent(k)), state()]).then(function (res) {
      var r = res[0], s = res[1] || {};
      list.textContent = '';
      if (!r.ok) { list.append(el('p', 'bmr-note', r.error || 'Comments could not be loaded.')); return; }
      var ctx = { reader: r.reader, state: r.state, lists: s.lists || '', rx: r.reactions || s.reactions || null, ft: r.ft || s.ft || '',
                  depth: +s.depth || 4, names: {}, claim: { tsig: sec.getAttribute('data-tsig') || '', tpath: sec.getAttribute('data-tpath') || '', ttitle: sec.getAttribute('data-ttitle') || '' } };
      var nodes = {};
      function empty() { if (!list.querySelector('.bmr-c')) { if (!list.querySelector('.bmr-empty')) list.append(el('p', 'bmr-note bmr-empty', 'No comments yet.')); } }
      function gone(node) {
        var kids = node.querySelector(':scope > .bmr-replies');
        if (kids && kids.querySelector('.bmr-c')) {                 // it has replies: it stays as "Comment removed"
          Array.prototype.slice.call(node.childNodes).forEach(function (n) { if (n !== kids) n.remove(); });
          node.classList.add('bmr-c--gone'); node.insertBefore(el('p', 'bmr-note bmr-c-gone', 'Comment removed.'), kids);
        } else node.remove();
        empty();
      }
      ctx.add = function (c, focus) {                                 // place one comment in the tree
        ctx.names[c.id] = c.name || '';
        var depth = 0, parentNode = c.parent && nodes[c.parent] ? nodes[c.parent] : null;
        if (parentNode) depth = (+parentNode.getAttribute('data-depth') || 0) + 1;
        var node = commentEl(c, k, gone, ctx, depth);
        nodes[c.id] = node;
        var into = parentNode ? parentNode.querySelector(':scope > .bmr-replies') : list;
        into.hidden = false; into.append(node);
        var em = list.querySelector('.bmr-empty'); if (em) em.remove();
        if (focus) { node.setAttribute('tabindex', '-1'); try { node.focus({ preventScroll: false }); } catch (e) {} }
        return node;
      };
      ctx.reply = function (c, node, rb) { replyBox(sec, k, ctx, c, node, rb); };
      r.comments.forEach(function (c) { ctx.add(c); });
      empty();
      composer(sec, comp, list, k, ctx, empty);
      var m = /^#c-([a-f0-9]{16})$/.exec(location.hash || '');
      if (m && nodes[m[1]]) { try { nodes[m[1]].scrollIntoView({ block: 'center' }); nodes[m[1]].classList.add('bmr-c--hit'); } catch (e) {} }
    });
  }
  function reloadThread(sec) { stP = null; sec.__bmr = 0; thread(sec); }

  /* One comment POST (top level or a reply). A stale form-time token gets one fresh try. */
  function sendComment(k, ctx, body, retried) {
    var b = { thread: k, body: body.text, name: body.name || '', page: location.pathname, parent: body.parent || '', website: body.hp || '', ft: ctx.ft };
    if (ctx.claim.tsig) { b.tsig = ctx.claim.tsig; b.tpath = ctx.claim.tpath; b.ttitle = ctx.claim.ttitle; }
    return post('comment', b).then(function (r) {
      if (r.ft) ctx.ft = r.ft;
      if (!r.ok && r.ft_stale && !retried) {
        return get('comments&thread=' + encodeURIComponent(k)).then(function (g) { if (g.ft) ctx.ft = g.ft; return sendComment(k, ctx, body, true); });
      }
      return r;
    });
  }
  function hpField() { var hp = el('input', 'bmr-hp'); hp.type = 'text'; hp.name = 'website'; hp.tabIndex = -1; hp.autocomplete = 'off'; hp.setAttribute('aria-hidden', 'true'); return hp; }

  /* The inline reply box, opened under the comment being answered (in place; one at a time per thread). */
  function replyBox(sec, k, ctx, c, node, rb) {
    var open = sec.querySelector('.bmr-replyform');
    if (open) { var was = open.__for; open.__close(); if (was === c.id) return; }
    if (!ctx.reader) {
      var si = sec.querySelector('.bmr-signin');
      var m = el('p', 'bmr-msg', 'Sign in below to reply (an emailed 6-digit code, no password).'); m.setAttribute('role', 'status');
      rb.parentNode.append(m); setTimeout(function () { m.remove(); }, 6000);
      if (si) { si.scrollIntoView({ block: 'center' }); var i = si.querySelector('input[type=email]'); if (i) i.focus({ preventScroll: true }); }
      return;
    }
    var f = el('form', 'bmr-form bmr-replyform'); f.noValidate = true; f.__for = c.id;
    var name = null;
    if (!ctx.reader.name) {                                         // a new member names themself once, here or in the main box
      var nw = el('div'); nw.style.flex = '1 1 100%';
      var nid = 'bmr-rn-' + Math.random().toString(36).slice(2, 9), nl = el('label', '', 'Your name (shown with your comment)');
      name = el('input'); name.type = 'text'; name.maxLength = 40; name.autocomplete = 'nickname'; name.id = nid; nl.htmlFor = nid; nl.style.display = 'block';
      nw.append(nl, name); f.append(nw);
    }
    var id = 'bmr-r-' + Math.random().toString(36).slice(2, 9);
    var lab = el('label', 'bmr-sr', 'Your reply to ' + (c.name || 'this comment')); lab.htmlFor = id;
    var ta = el('textarea'); ta.id = id; ta.maxLength = 2000; ta.placeholder = 'Reply to ' + (c.name || 'this comment');
    var send = el('button', 'bmr-btn', 'Post reply'); send.type = 'submit';
    var cancel = btn('Cancel', 'bmr-btn--quiet');
    var msg = el('p', 'bmr-msg'); msg.setAttribute('role', 'status'); msg.setAttribute('aria-live', 'polite'); msg.style.flexBasis = '100%';
    f.append(lab, ta, hpField(), send, cancel, msg);
    var kids = node.querySelector(':scope > .bmr-replies');
    node.insertBefore(f, kids);
    rb.setAttribute('aria-expanded', 'true');
    f.__close = function () { f.remove(); rb.setAttribute('aria-expanded', 'false'); };
    cancel.addEventListener('click', function () { f.__close(); rb.focus(); });
    ta.focus();
    f.addEventListener('submit', function (e) {
      e.preventDefault();
      var text = (ta.value || '').trim();
      if (!text) { sayIn(msg, 'Write something first.', 'error'); ta.focus(); return; }
      busy(send, true); sayIn(msg, '');
      sendComment(k, ctx, { text: text, parent: c.id, name: name ? name.value : '', hp: f.querySelector('input[name=website]').value }).then(function (r) {
        busy(send, false);
        if (r.signin) { reloadThread(sec); return; }
        if (r.needs_name && name) { sayIn(msg, r.error, 'error'); name.focus(); return; }
        if (!r.ok) { sayIn(msg, r.error || 'It could not be posted.', 'error'); return; }
        if (name && name.value) { ctx.reader.name = name.value.trim(); var mainName = sec.querySelector('.bmr-compose input[type=text]:not(.bmr-hp)'); if (mainName && mainName.parentNode) mainName.parentNode.remove(); }
        f.__close();
        if (r.comment) { var n = ctx.add(r.comment, true); var note = el('p', 'bmr-msg', r.held ? 'Thanks! Your reply is waiting for approval.' : 'Posted.'); n.append(note); }
      });
    });
  }
  function composer(sec, comp, list, k, ctx, empty) {
    var reader = ctx.reader;
    comp.textContent = '';
    if (ctx.state !== 'open') { comp.append(el('p', 'bmr-note', 'Comments are closed.')); return; }
    if (!reader) {
      var box = el('div', 'bmr-signin');
      box.append(el('p', '', 'Members comment here. Enter your email and we send you a 6-digit code (no password). New here? Joining is free.'));
      box.append(emailForm(box, 'signin', location.pathname + '#' + (sec.id || 'comments'), 'Send my code', function () { reloadThread(sec); }));
      if (ctx.lists) box.append(el('p', 'bmr-lists', ctx.lists));
      comp.append(box);
      return;
    }
    var f = el('form', 'bmr-form'); f.noValidate = true;
    var nameWrap = null, name = null;
    if (!reader.name) {
      nameWrap = el('div'); nameWrap.style.flex = '1 1 100%';
      var nl = el('label', '', 'Your name (shown with your comment)'); name = el('input'); name.type = 'text'; name.maxLength = 40; name.autocomplete = 'nickname';
      var nid = 'bmr-n-' + Math.random().toString(36).slice(2, 9); nl.htmlFor = nid; name.id = nid; nl.style.display = 'block';
      nameWrap.append(nl, name); f.append(nameWrap);
    }
    var tid = 'bmr-t-' + Math.random().toString(36).slice(2, 9);
    var tl = el('label', 'bmr-sr', 'Your comment'); tl.htmlFor = tid;
    var ta = el('textarea'); ta.id = tid; ta.maxLength = 2000; ta.placeholder = 'Add a comment (plain text, emoji welcome)';
    var b = el('button', 'bmr-btn', 'Post comment'); b.type = 'submit';
    var hp = hpField();
    f.append(tl, ta, hp, b);
    comp.append(f);
    var who = el('p', 'bmr-note', reader.name ? 'Commenting as ' + reader.name + '. ' : '');
    who.append(dashLink('Your dashboard'));
    var out = btn('Sign out', 'bmr-btn--quiet'); out.style.marginLeft = '10px';
    who.append(out); comp.append(who);
    out.addEventListener('click', function () { busy(out, true); post('signout', {}).then(function () { reloadThread(sec); }); });
    f.addEventListener('submit', function (e) {
      e.preventDefault();
      var text = (ta.value || '').trim();
      if (!text) { say(comp, 'Write something first.', 'error'); ta.focus(); return; }
      busy(b, true); say(comp, '');
      sendComment(k, ctx, { text: text, name: name ? name.value : '', hp: hp.value }).then(function (r) {
        busy(b, false);
        if (r.signin) { reloadThread(sec); return; }
        if (r.needs_name && name) { say(comp, r.error, 'error'); name.focus(); return; }
        if (!r.ok) { say(comp, r.error || 'It could not be posted.', 'error'); return; }
        ta.value = '';
        if (r.comment) ctx.add(r.comment);
        if (name && name.value) { reader.name = name.value.trim(); if (nameWrap) nameWrap.remove(); name = null; }
        say(comp, r.held ? 'Thanks! Your comment is waiting for approval and will appear when the site approves it.' : 'Posted.');
      });
    });
  }

  /* ── podcast episodes: a Comments button on each episode card; the thread opens as a full-width block below the card ── */
  var epSeq = 0;
  function episodes(root) {
    root.querySelectorAll('script.bmr-eps').forEach(function (s) {
      if (s.__bmr) return; s.__bmr = 1; var rows;
      try { rows = JSON.parse(s.textContent); } catch (e) { return; }
      var map = {}; rows.forEach(function (x) { map[abs(x[0])] = { key: x[1], title: x[2], n: x[3] }; });
      root.querySelectorAll('.pf-episode[data-pf-src]').forEach(function (ep) {
        if (ep.__bmr || !(ep.compareDocumentPosition(s) & Node.DOCUMENT_POSITION_FOLLOWING)) return; ep.__bmr = 1;
        var wrap = el('div', 'bmr-ep'), b = btn('Comments', 'bmr-btn--quiet'), panel = null;
        b.setAttribute('aria-expanded', 'false');
        function cur() { return map[abs(ep.getAttribute('data-pf-src') || '')] || null; }
        function paint() { var d = cur(); wrap.hidden = !d; if (d) b.textContent = d.n ? 'Comments (' + d.n + ')' : 'Comments'; }
        wrap.append(b);
        wrap.addEventListener('click', function (e) { e.stopPropagation(); });   // a click here is not "play this card"
        b.addEventListener('click', function () {
          var d = cur(); if (!d) return;
          if (panel && panel.getAttribute('data-thread') === d.key) { panel.remove(); panel = null; b.setAttribute('aria-expanded', 'false'); b.removeAttribute('aria-controls'); return; }
          if (panel) panel.remove();
          panel = el('section', 'bmr-box bmr-comments bmr-ep-thread'); panel.setAttribute('data-thread', d.key);
          panel.id = 'bmr-ept-' + (++epSeq); b.setAttribute('aria-controls', panel.id);
          panel.append(el('h3', '', 'Comments: ' + d.title));
          /* the thread is a full-width block directly BELOW the episode card, not inside its info column
             (in the hero that column is an absolute panel beside the art; in a featured row the art takes most of the width).
             A sibling of the card: in the grid layouts it spans every column; in the rows layout the cards sit in a horizontal
             track, so it goes under the whole row. Placed before thread() runs, so it is never inside .pf-episode. */
          panel.style.gridColumn = '1 / -1';
          var row = ep.closest('.pcr-row'), at = row || ep;
          if (row) { var last = at; while (last.nextElementSibling && last.nextElementSibling.classList.contains('bmr-ep-thread')) last = last.nextElementSibling; at = last; }
          at.parentNode.insertBefore(panel, at.nextSibling);
          b.setAttribute('aria-expanded', 'true'); thread(panel);
          try { panel.scrollIntoView({ block: 'nearest', behavior: window.matchMedia && matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth' }); } catch (e) {}
        });
        (ep.querySelector('.pf-hero-in') || ep.querySelector('.pcr-panel') || ep.querySelector('.pf-info') || ep).append(wrap);
        if (ep.classList.contains('pf-hero')) new MutationObserver(function () { paint(); if (panel && (!cur() || cur().key !== panel.getAttribute('data-thread'))) { panel.remove(); panel = null; b.setAttribute('aria-expanded', 'false'); b.removeAttribute('aria-controls'); } }).observe(ep, { attributes: true, attributeFilter: ['data-pf-src'] });
        paint();
      });
    });
  }

  /* ── /blog/account: the member dashboard ── */
  function account(box) {
    if (box.__bmr) return; box.__bmr = 1;
    var nf = box.querySelector('[data-f=name-form]'), out = box.querySelector('[data-f=signout]');
    var mProfile = box.querySelector('[data-f=msg-profile]'), mSubs = box.querySelector('[data-f=msg-subs]');
    if (nf) nf.addEventListener('submit', function (e) {
      e.preventDefault(); var b = nf.querySelector('button'); busy(b, true);
      post('profile', { name: nf.querySelector('input[name=name]').value }).then(function (r) { busy(b, false); sayIn(mProfile, r.ok ? 'Saved.' : (r.error || 'It could not be saved.'), r.ok ? '' : 'error'); });
    });
    function paintSwitch(b, on) { b.setAttribute('aria-pressed', on ? 'true' : 'false'); b.textContent = on ? 'Subscribed' : 'Not subscribed'; }
    box.querySelectorAll('.bmr-tg[data-list]').forEach(function (row) {
      var list = row.getAttribute('data-list'), b = row.querySelector('.bmr-switch');
      if (!b) return;
      b.addEventListener('click', function () {
        var on = b.getAttribute('aria-pressed') !== 'true';
        busy(b, true); sayIn(mSubs, '');
        post('subs', { list: list, on: on }).then(function (r) {
          busy(b, false);
          var now = r.subs ? r.subs[list] : null;                    // blog | newsletter | replies
          if (now !== null && now !== undefined) paintSwitch(b, !!now); else paintSwitch(b, b.getAttribute('aria-pressed') === 'true');
          if (!r.ok) { sayIn(mSubs, r.error || 'It could not be saved.', 'error'); return; }
          if (list === 'replies') { sayIn(mSubs, now ? 'You will get an email when someone replies to you.' : 'Reply emails are off. Nothing else changed.'); return; }
          var name = list === 'blog' ? 'the blog' : 'the newsletter';
          sayIn(mSubs, now ? 'You are on ' + name + '.' : 'You are off ' + name + '. Nothing else changed.');
        });
      });
    });
    box.querySelectorAll('.bmr-mine li[data-thread]').forEach(function (li) {
      var row = li.querySelector('.bmr-row'); if (!row || !row.querySelector('[data-f=del]')) return;
      deleteRow(li.getAttribute('data-thread'), li.getAttribute('data-id'), function () {
        var ul = li.parentNode; li.remove();
        if (ul && !ul.querySelector('li')) { var p = el('p', 'bmr-note', 'You have no comments now.'); ul.replaceWith(p); }
      }, row);
    });
    if (out) out.addEventListener('click', function () {
      busy(out, true);
      post('signout', {}).then(function () {
        box.textContent = ''; var sec = el('section', 'bmr-box'); sec.append(el('p', '', 'You are signed out.'));
        var a = el('a', '', 'Back to the blog'); a.href = '/blog'; sec.append(a); box.append(sec);
      });
    });
    if (joined()) dropParam('joined');
  }

  /* ── the email-link and unsubscribe pages: plain forms; take the token out of the address bar ── */
  function linkPage(f) {
    if (f.__bmr) return; f.__bmr = 1;
    dropParam('t');
    f.addEventListener('submit', function () { var b = f.querySelector('button[type=submit]'); if (b) { b.textContent = 'Processing…'; setTimeout(function () { b.disabled = true; }, 0); } });
  }

  function init(root) {
    root.querySelectorAll('[data-bmr=signup]').forEach(signupBox);
    root.querySelectorAll('section[data-bmr=comments]').forEach(thread);
    root.querySelectorAll('[data-bmr=account]').forEach(account);
    root.querySelectorAll('form[data-bmr=link]').forEach(linkPage);
    episodes(root);
    if (joined()) { var c = document.getElementById('comments'); if (c && location.hash === '#comments') c.scrollIntoView(); dropParam('joined'); }
  }
  /* A fixed audio bar (or any fixed footer bar) must never hide the control being typed in.
     When a field or button in a comment or sign-up box takes focus (a tap, Tab, or the page's own focus()), and the bar is showing,
     nudge the page up just enough to put it, and the rest of its form as far as the control itself stays in view, clear above the bar. Runs again when the
     on-screen keyboard changes the window height. Does nothing without the bar, and never scrolls a control off the top. */
  function barClear(e) {
    var bar = document.querySelector('.lum-pbp.ready');
    if (!bar || bar.hidden || !e || !e.getBoundingClientRect) return;
    var bt = bar.getBoundingClientRect().top, vv = window.visualViewport, vh = vv ? vv.height : window.innerHeight;
    if (bt > vh) bt = vh;                                           // a bar still sliding in is below the window: nothing to clear
    var r = e.getBoundingClientRect(), f = e.closest('form'), hb = 0;
    var top = document.elementFromPoint(Math.round(window.innerWidth / 2), 2);
    for (var n = top; n && n !== document.body; n = n.parentElement) { var cs = getComputedStyle(n); if ((cs.position === 'fixed' || cs.position === 'sticky') && n.getBoundingClientRect().height < 220) { hb = n.getBoundingClientRect().bottom; break; } }
    var want = r.bottom;
    if (f) { var fb = f.getBoundingClientRect().bottom; if (fb > want) want = fb; }       // the form's own button too; the cap below keeps the focused control itself in view
    var over = want + 12 - bt;
    if (over <= 0) return;
    var room = r.top - (hb + 8);                                    // how far it can go up before its top meets the header
    var by = Math.min(over, Math.max(room, 0));
    if (by > 0) window.scrollBy({ top: by, left: 0, behavior: 'instant' });
  }
  if (!window.__bmrBarGuard) {
    window.__bmrBarGuard = 1;
    var last = null;
    document.addEventListener('focusin', function (ev) {
      var t = ev.target;
      if (!t || !t.closest || !t.closest('.bmr-box, [data-bmr]') || !/^(INPUT|TEXTAREA|BUTTON|SELECT)$/.test(t.tagName)) return;
      last = t; [30, 150, 400, 800].forEach(function (ms) { setTimeout(function () { if (last === t) barClear(t); }, ms); });   // after the browser's own scroll to the field, and again as the keyboard settles
    });
    document.addEventListener('focusout', function () { last = null; });
    if (window.visualViewport) window.visualViewport.addEventListener('resize', function () { if (last && document.activeElement === last) setTimeout(function () { barClear(last); }, 120); });
  }
  window.BMR = { init: init };
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', function () { init(document); }); else init(document);
})();
