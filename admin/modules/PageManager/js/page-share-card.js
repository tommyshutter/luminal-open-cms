/* "Generate share card" for one page, in Page Manager > Base Settings.
   Adds a collapsed section under the excerpt box. The button posts to api/share-card.php and shows progress and the
   result in place (no browser popups). Pages only (not articles or blocks); the home page uses the site image. */
(function () {
  'use strict';
  var API = '/admin/modules/PageManager/api/share-card.php';
  var overlay = document.getElementById('pm-edit-overlay');
  var excerpt = document.getElementById('edit-page-excerpt');
  if (!overlay || !excerpt || document.getElementById('pm-sharecard')) return;
  var anchor = excerpt.closest('label') || excerpt.parentNode;
  if (!anchor || !anchor.parentNode) return;

  var st = document.createElement('style');
  st.textContent =
    '.pm-base-cols > .pm-sharecard{order:98;flex:1 1 100%;box-sizing:border-box;border:1px solid #2b3340;border-radius:8px;padding:6px 10px;font:600 .74rem system-ui;color:#9aa4b2}' +
    '.pm-sharecard>summary{cursor:pointer;color:#c7ced9;padding:2px 0}' +
    '.pm-sc-body{display:flex;gap:12px;align-items:flex-start;flex-wrap:wrap;margin-top:8px}' +
    '.pm-sc-pic{width:min(100%,300px);aspect-ratio:1200/630;background:#11151b;border:1px solid #2b3340;border-radius:6px;object-fit:cover;display:none}' +
    '.pm-sc-side{flex:1 1 220px;min-width:0;display:flex;flex-direction:column;gap:8px}' +
    '.pm-sc-msg{font-weight:500;line-height:1.35;overflow-wrap:anywhere}.pm-sc-msg.err{color:#ff8b8b}.pm-sc-msg.ok{color:#7fd69a}' +
    '.pm-sc-row{display:flex;gap:8px;flex-wrap:wrap}' +
    '.pm-sc-row button{font:600 .74rem system-ui;padding:6px 12px;border-radius:6px;border:1px solid #3a4352;background:#1b2230;color:#e6ebf2;cursor:pointer}' +
    '.pm-sc-row button.go{background:#ffc30a;border-color:#ffc30a;color:#1a1400}.pm-sc-row button[disabled]{opacity:.6;cursor:progress}';
  document.head.appendChild(st);

  var box = document.createElement('details');
  box.id = 'pm-sharecard';
  box.className = 'pm-sharecard';
  box.innerHTML =
    '<summary>Share card (1200 x 630 picture for links shared on Facebook, X, LinkedIn)</summary>' +
    '<div class="pm-sc-body">' +
      '<img class="pm-sc-pic" alt="Share card preview">' +
      '<div class="pm-sc-side">' +
        '<div class="pm-sc-msg" role="status">Loading…</div>' +
        '<div class="pm-sc-row"><button type="button" class="go" data-a="generate">Generate share card</button>' +
        '<button type="button" data-a="remove" hidden>Remove card</button></div>' +
        '<div class="pm-sc-msg">Drawn from this page\'s title and description in the site\'s look. A share picture set by hand on the page always wins.</div>' +
      '</div></div>';
  anchor.insertAdjacentElement('afterend', box);

  var pic = box.querySelector('.pm-sc-pic');
  var msg = box.querySelector('.pm-sc-side .pm-sc-msg');
  var bGo = box.querySelector('[data-a="generate"]');
  var bRm = box.querySelector('[data-a="remove"]');
  var shownFor = null;

  function slug() { return String(window.pmCurrentPageSlug || ''); }
  function isPage() { return overlay.getAttribute('data-edit-type') === 'page' && overlay.classList.contains('open') && slug() !== ''; }
  function say(t, cls) { msg.textContent = t; msg.className = 'pm-sc-msg' + (cls ? ' ' + cls : ''); }
  function paint(j) {
    if (j && j.exists && j.url) { pic.src = j.url; pic.style.display = 'block'; } else { pic.removeAttribute('src'); pic.style.display = 'none'; }
    bRm.hidden = !(j && j.exists);
    bGo.textContent = (j && j.exists) ? 'Regenerate share card' : 'Generate share card';
  }
  function describe(j) {
    if (!j) return '';
    if (j.is_home) return "The home page uses the site's share image (Site Settings).";
    var t = j.exists ? 'A share card exists (made ' + (j.made ? new Date(j.made).toLocaleString() : 'earlier') + ').' : 'No share card yet.';
    if (j.hand_set) t += ' This page has its own share picture set by hand, so that picture is shown; the card is used if you clear it.';
    else if (j.exists) t += ' Shares of this page show it.';
    if (j.exists && j.public === false) t += ' (This site hides the site-assets folder from the public, so crawlers cannot fetch the card.)';
    return t;
  }
  function call(fd, getQuery) {
    var opt = getQuery ? { credentials: 'same-origin', cache: 'no-store' } : { method: 'POST', body: fd, credentials: 'same-origin' };
    return fetch(API + (getQuery || ''), opt).then(function (r) { return r.json().catch(function () { return { ok: false, error: 'The server sent an unexpected answer.' }; }); });
  }
  function refresh() {
    if (!isPage()) { box.hidden = true; shownFor = null; return; }
    box.hidden = false;
    if (shownFor === slug() && box.dataset.loaded === '1') return;
    shownFor = slug(); box.dataset.loaded = '0'; paint(null); say('Loading…');
    var want = shownFor;
    call(null, '?action=status&slug=' + encodeURIComponent(want)).then(function (j) {
      if (want !== slug()) return;
      box.dataset.loaded = '1'; paint(j);
      if (j && j.ok) say(describe(j)); else say((j && j.error) || 'Could not read the share card.', 'err');
      bGo.disabled = !!(j && (j.is_home || !j.ok));
    }).catch(function () { say('Could not reach the server.', 'err'); });
  }

  box.addEventListener('click', function (e) {
    var b = e.target.closest('button[data-a]');
    if (!b || b.disabled || !isPage()) return;
    var a = b.getAttribute('data-a'), orig = b.textContent;
    var fd = new FormData();
    fd.append('action', a); fd.append('slug', slug());
    if (a === 'generate') {   // the fields as they are now, so an unsaved title or excerpt is used too
      var t = document.getElementById('edit-page-title'); if (t && t.value.trim()) fd.append('title', t.value.trim());
      if (excerpt.value.trim()) fd.append('description', excerpt.value.trim());
    }
    bGo.disabled = bRm.disabled = true;
    b.textContent = a === 'generate' ? 'Making the card…' : 'Removing…';
    say(a === 'generate' ? 'Drawing the picture…' : 'Removing…');
    var want = slug();
    call(fd).then(function (j) {
      if (want !== slug()) return;
      paint(j);
      if (j && j.ok) say((j.message || 'Done.'), 'ok'); else say((j && j.error) || 'It did not work.', 'err');
    }).catch(function () { say('Could not reach the server.', 'err'); })
      .then(function () { b.textContent = orig; bGo.disabled = false; bRm.disabled = false; paintLabel(); });
  });
  function paintLabel() { bGo.textContent = bRm.hidden ? 'Generate share card' : 'Regenerate share card'; }

  box.addEventListener('toggle', function () { if (box.open) { box.dataset.loaded = '0'; refresh(); } });
  if (window.MutationObserver) new MutationObserver(function () { if (!isPage()) { box.hidden = true; shownFor = null; } else if (box.open) refresh(); else box.hidden = false; })
    .observe(overlay, { attributes: true, attributeFilter: ['class', 'data-edit-type'] });
  box.hidden = true;
})();
