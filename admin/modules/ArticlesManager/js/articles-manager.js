(function () {
  function IP() { return window.InPlace || { ask: function () { return Promise.resolve(false); }, input: function () { return Promise.resolve(null); },
  say: function (a, m) { try { console.error(m); } catch (x) {} }, busy: function () { return function () {}; } }; }
// the control the user pressed (for in-place UI); never <body>
function IPB(b) { if (b && b.nodeType === 1) return b; var e = window.event, t = e && e.target && e.target.closest ? e.target.closest('button,a,input,[role=button]') : null; t = t || document.activeElement; return (t && t !== document.body && t !== document.documentElement) ? t : null; }
  const API = '/admin/modules/ArticlesManager/api.php';
  const WRITE_ACTIONS = new Set(['save', 'delete', 'delete_bulk', 'publish', 'pin', 'migrate', 'set_item_injection',
    'article_injection_save', 'listing_settings_save', 'hero_generate', 'hero_restore', 'hero_upload', 'hero_unlock', 'social_post', 'social_mark']);
  const $ = (id) => document.getElementById(id);
  let allArticles = [];

  async function call(action, params = {}, opts = {}) {
    const qs = new URLSearchParams({ action, ...params });
    // every action that changes data goes as a POST with the page's CSRF token (api.php refuses anything else).
    const init = { method: opts.method || (WRITE_ACTIONS.has(action) ? 'POST' : 'GET'), headers: {} };
    if (opts.body) {
      init.method = 'POST';
      init.headers['Content-Type'] = 'application/json';
      init.body = JSON.stringify(opts.body);
    }
    // every POST carries the page's CSRF token (required by every action that changes data).
    const wrap = document.getElementById('amWrap');
    if (init.method === 'POST' && wrap && wrap.dataset.csrf) init.headers['X-CSRF-Token'] = wrap.dataset.csrf;
    const r = await fetch(API + '?' + qs.toString(), init);
    const j = await r.json();
    if (!j.ok) throw new Error(j.error || 'Request failed');
    return j.data;
  }

  /* multipart upload of the owner's own hero picture (call() only sends JSON). Same POST + X-CSRF-Token as every write. */
  async function uploadHero(slug, file) {
    const fd = new FormData(); fd.append('hero_file', file, file.name);
    const wrap = document.getElementById('amWrap');
    const r = await fetch(API + '?' + new URLSearchParams({ action: 'hero_upload', slug }).toString(),
      { method: 'POST', body: fd, headers: { 'X-CSRF-Token': (wrap && wrap.dataset.csrf) || '' } });
    let j = null; try { j = await r.json(); } catch (e) { /* not JSON: the server refused it before PHP (size limit) */ }
    if (!j) throw new Error(r.status === 413 ? 'That file is larger than this server accepts (limit 20 MB).' : 'The upload failed (HTTP ' + r.status + ').');
    if (!j.ok) throw new Error(j.error || 'Upload failed');
    return j.data;
  }

  function escapeHtml(s) {
    return String(s ?? '').replace(/[&<>"']/g, c => ({ '&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;' }[c]));
  }

  function fmtDate(s) {
    if (!s) return '';
    const d = new Date(s);
    return d.toLocaleDateString(undefined, { year: 'numeric', month: 'short', day: 'numeric' });
  }

  /* Preview and Edit on every card and row. Real links, so keyboard, middle click and "open in
     new tab" work by themselves. A published article previews on its public page; a draft on
     ?preview=1, which article.php draws only for someone who may open this screen. */
  function openTools(a) {
    const t = escapeHtml(a.title || a.slug || '');
    const live = a.published || a.is_published;
    const slug = encodeURIComponent(a.slug || '');
    const prev = String(a.body_html || '').trim()
      ? `<a class="am-open-btn am-open-btn--preview" href="/articles/${slug}${live ? '' : '?preview=1'}" target="_blank" rel="noopener"
           title="${live ? 'See the public page (new tab)' : 'See this draft as it will appear (new tab, not public)'}" aria-label="Preview: ${t} (opens in a new tab)">Preview</a>`
      : `<span class="am-open-btn am-open-btn--preview is-off" role="link" aria-disabled="true" title="Nothing to preview yet: this article has no text" aria-label="Preview: ${t} (no text yet)">Preview</span>`;
    return `<div class="am-open-tools">${prev}<a class="am-open-btn am-open-btn--edit" href="${PM_URL}?edit_article=${slug}" aria-label="Edit: ${t}">Edit</a></div>`;
  }
  function wireOpenTools(root) {   // must not also open the card
    Array.from(root.querySelectorAll('.am-open-tools')).forEach(el => {
      ['click', 'auxclick', 'keydown'].forEach(ev => el.addEventListener(ev, e => e.stopPropagation()));
    });
  }

  function renderGrid(items) {
    const grid = $('amGrid');
    if (!items.length) {
      grid.innerHTML = '<div class="am-loading">No articles match the current filter.</div>';
      return;
    }
    grid.innerHTML = items.map(a => {
      const hero = a.hero_image ? `background-image:url('${escapeHtml(a.hero_image)}')` : '';
      const badges = [];
      if (a.published) badges.push('<span class="am-badge am-badge--pub">live</span>');
      else badges.push('<span class="am-badge am-badge--draft">draft</span>');
      // Pin badge is a live toggle: always rendered, click flips the flag
      // right here (no PageManager round-trip). Unpinned = ghost style.
      badges.push('<button type="button" class="am-badge am-badge--pin am-pin-toggle' + (a.pinned ? ' is-pinned' : '')
        + '" data-slug="' + escapeHtml(a.slug) + '" data-pinned="' + (a.pinned ? '1' : '0')
        + '" title="' + (a.pinned ? 'Click to unpin' : 'Click to pin') + '">\u{1F4CC} ' + (a.pinned ? 'pinned' : 'pin') + '</button>');
      const sb = socialBadge(a); if (sb) badges.push(sb);
      return `
        <div class="am-acard" data-slug="${escapeHtml(a.slug)}">
          <div class="am-acard-hero" style="${hero}">
            <div class="am-acard-badges">${badges.join('')}</div>
          </div>
          <div class="am-acard-body">
            ${a.eyebrow ? `<div class="am-acard-eyebrow">${escapeHtml(a.eyebrow)}</div>` : ''}
            <h3 class="am-acard-title">${escapeHtml(a.title || '(untitled)')}</h3>
            <div class="am-acard-slug" title="${escapeHtml(a.slug)}">/${escapeHtml(a.slug)}</div>
            ${a.excerpt ? `<p class="am-acard-excerpt">${escapeHtml(a.excerpt).slice(0, 180)}</p>` : ''}
          </div>
          ${openTools(a)}
          <div class="am-hero-tools" data-slug="${escapeHtml(a.slug)}">
            <button type="button" class="am-hero-gen" title="Paint a new hero picture for this article with AI (the old one is kept)">🎨 Generate image</button>
            <button type="button" class="am-hero-dirbtn" title="Give the picture a direction first">✎</button>
            <button type="button" class="am-hero-undo"${a._hero_prev ? '' : ' hidden'} title="Put the previous picture back">↩ Previous</button>
            <!-- the owner's own picture. Locked = nothing automatic repaints it. -->
            <button type="button" class="am-hero-up" title="Use your own picture (JPEG, PNG or WebP, up to 20 MB). It is fitted to 1600x900 and locked, so no tool repaints it.">📤 Upload my own image</button>
            <input type="file" class="am-hero-file" accept="image/jpeg,image/png,image/webp" hidden>
            <button type="button" class="am-hero-unlock"${a.hero_locked ? '' : ' hidden'} title="This picture is one you supplied and is locked. Unlock to let Generate image or the article tools replace it.">🔒 Locked · Unlock</button>
            <input type="text" class="am-hero-dir" maxlength="300" placeholder="Optional direction, e.g. golden hour on Ocean Drive, no people" hidden>
            <div class="am-hero-msg" aria-live="polite"></div>
          </div>
          <div class="am-social-tools">
            <button type="button" class="am-social-btn" data-slug="${escapeHtml(a.slug)}"${a.published ? '' : ' title="Publish the article first"'}>📣 Publish to social</button>
          </div>
          <div class="am-acard-footer">
            <span>${fmtDate(a.date)}</span>
            <span class="am-inject-chips">
              <button type="button" class="am-inject-chip am-inject-toggle${a._inject && a._inject.affiliate ? ' is-on' : ''}" data-slug="${escapeHtml(a.slug)}" data-field="affiliate" title="Affiliate right column — toggle for this article">🛒</button>
              <button type="button" class="am-inject-chip am-inject-toggle${a._inject && a._inject.ucs ? ' is-on' : ''}" data-slug="${escapeHtml(a.slug)}" data-field="ucs" title="Universal Content Stack right column — toggle for this article">🧩</button>
            </span>
          </div>
        </div>
      `;
    }).join('');
    Array.from(grid.querySelectorAll('.am-acard')).forEach(el => {
      el.addEventListener('click', () => openEdit(el.dataset.slug));
    });
    // Pin toggle — must not bubble into the card's open-edit click.
    Array.from(grid.querySelectorAll('.am-pin-toggle')).forEach(btn => {
      btn.addEventListener('click', async (e) => {
        e.preventDefault();
        e.stopPropagation();
        const slug = btn.dataset.slug;
        const next = btn.dataset.pinned !== '1';
        btn.disabled = true;
        try {
          await call('pin', { slug, pinned: next ? '1' : 'false' });
          const art = allArticles.find(x => x.slug === slug);
          if (art) art.pinned = next;
          applyFilter();                      // re-render grid with new state
          const stats = await call('stats');  // keep the Pinned counter honest
          $('amStatPinned').textContent = stats.pinned;
        } catch (err) {
          btn.disabled = false;
          IP().say(btn, 'Pin toggle failed: ' + err.message, { kind: 'error' });
        }
      });
    });
    // Per-card injection quick-toggles (🛒 affiliate / 🧩 UCS) — must not open the editor.
    Array.from(grid.querySelectorAll('.am-inject-toggle')).forEach(btn => {
      btn.addEventListener('click', async (e) => {
        e.preventDefault(); e.stopPropagation();
        const next = btn.classList.contains('is-on') ? 'off' : 'on';
        btn.disabled = true;
        try {
          await call('set_item_injection', { slug: btn.dataset.slug, field: btn.dataset.field, value: next });
          btn.classList.toggle('is-on', next === 'on');
        } catch (err) { IP().say(btn, 'Toggle failed: ' + err.message, { kind: 'error' }); }
        btn.disabled = false;
      });
    });
    wireOpenTools(grid);
    wireHeroTools(grid);
    wireSocial(grid);
  }

  /* Generate image / Previous on each card. The work happens on the server (30-90 s);
     the card shows progress and Gemini's own reason when it fails. Nothing here opens the editor. */
  function wireHeroTools(grid) {
    Array.from(grid.querySelectorAll('.am-hero-tools')).forEach(box => {
      const slug = box.dataset.slug;
      const card = box.closest('.am-acard');
      const gen = box.querySelector('.am-hero-gen'), undo = box.querySelector('.am-hero-undo');
      const dirBtn = box.querySelector('.am-hero-dirbtn'), dir = box.querySelector('.am-hero-dir');
      const msg = box.querySelector('.am-hero-msg');
      const up = box.querySelector('.am-hero-up'), file = box.querySelector('.am-hero-file'), unlock = box.querySelector('.am-hero-unlock');   //
      box.addEventListener('click', e => e.stopPropagation());
      box.addEventListener('keydown', e => e.stopPropagation());
      const say = (t, cls) => { msg.textContent = t; msg.className = 'am-hero-msg' + (cls ? ' ' + cls : ''); };
      const busy = on => { gen.disabled = undo.disabled = dirBtn.disabled = up.disabled = unlock.disabled = on; card.classList.toggle('am-hero-busy', on); };
      const show = d => {
        const art = allArticles.find(x => x.slug === slug);
        if (art) { art.hero_image = d.hero_image; art._hero_prev = !!d.has_prev; art.hero_locked = !!d.hero_locked; }
        card.querySelector('.am-acard-hero').style.backgroundImage = d.hero_image ? "url('" + d.hero_image + "?v=" + Date.now() + "')" : '';
        undo.hidden = !d.has_prev;
        unlock.hidden = !d.hero_locked; gen.classList.toggle('is-locked', !!d.hero_locked);   //
      };
      gen.classList.toggle('is-locked', !unlock.hidden);
      dirBtn.addEventListener('click', () => { dir.hidden = !dir.hidden; if (!dir.hidden) dir.focus(); });
      dir.addEventListener('keydown', e => { if (e.key === 'Enter') { e.preventDefault(); gen.click(); } });
      gen.addEventListener('click', async () => {
        // a locked picture needs an explicit Unlock first — said here, in place, no popup.
        if (!unlock.hidden) { say('This picture is one you supplied, so it is locked. Press “🔒 Locked · Unlock” first if you want a new one painted.', 'is-err'); return; }
        busy(true); say('Painting a new picture… about 30–60 seconds.', 'is-busy');
        const t0 = Date.now();
        const tick = setInterval(() => say('Painting a new picture… ' + Math.round((Date.now() - t0) / 1000) + ' s', 'is-busy'), 1000);
        try {
          const d = await call('hero_generate', { slug, direction: dir.value.trim() }, { method: 'POST' });
          show(d); say('New picture in place — live on the site now.' + (d.has_prev ? ' “↩ Previous” puts the old one back.' : ''), 'is-ok');
        } catch (err) { say(err.message, 'is-err'); }
        clearInterval(tick); busy(false);
      });
      // Upload my own image. The pressed button says Uploading… in place; the result shows beside it.
      up.addEventListener('click', () => { file.value = ''; file.click(); });
      file.addEventListener('change', async () => {
        const f = file.files && file.files[0]; if (!f) return;
        if (f.size > 20 * 1024 * 1024) { say('That file is ' + (f.size / 1048576).toFixed(1) + ' MB. The limit is 20 MB.', 'is-err'); return; }
        const label = up.textContent; busy(true); up.textContent = 'Uploading…'; say('Uploading and fitting to 1600×900…', 'is-busy');
        try {
          const d = await uploadHero(slug, f); show(d);
          say('Your picture is in place and locked — live on the site now.' + (d.has_prev ? ' “↩ Previous” puts the old one back.' : ''), 'is-ok');
        } catch (err) { say(err.message, 'is-err'); }
        up.textContent = label; busy(false);
      });
      unlock.addEventListener('click', async () => {
        busy(true); unlock.textContent = 'Processing…';
        try { const d = await call('hero_unlock', { slug }, { method: 'POST' }); show(d); say('Unlocked. “🎨 Generate image” and the article tools may replace this picture now.', 'is-ok'); }
        catch (err) { say(err.message, 'is-err'); }
        unlock.textContent = '🔒 Locked · Unlock'; busy(false);
      });
      undo.addEventListener('click', async () => {
        busy(true); say('Putting the previous picture back…', 'is-busy');
        try { const d = await call('hero_restore', { slug }, { method: 'POST' }); show(d); say('Previous picture is back.', 'is-ok'); }
        catch (err) { say(err.message, 'is-err'); }
        busy(false);
      });
    });
  }


  /* 📣 Publish to social, on every card. One dialog (#amSocialModal), filled per article.
     Connected accounts (Social Publisher: Facebook Page, Bluesky, X) post from the server; every
     other network — and Facebook / Bluesky / X until an account is connected — is copy-ready:
     copy the text, open the network's own share window (Facebook "Share to Feed" and X use the
     public share rack's URLs), then "Mark as shared" so the history knows. Anyone who may edit
     articles may post (owner, 2026-11-11). The server refuses a second post to the same account
     unless "Post again" is ticked — the browser cannot be trusted with that rule. */
  const SOC_ORDER = ['facebook', 'bluesky', 'x', 'linkedin', 'threads', 'reddit', 'pinterest', 'instagram'];
  let soc = null;   // the open dialog's data from social_compose
  /* Own element getter: the code never relies on `$` (the file's trailing list-mode
     block throws "$ is not defined" at load; this dialog must not care). */
  const socEl = id => document.getElementById(id);

  function socialBadge(a) {
    const s = a._social;
    if (!s || (!s.posted.length && !s.shared.length)) return '';
    const n = new Set([...s.posted, ...s.shared]).size;
    const tip = (s.posted.length ? 'Posted: ' + s.posted.join(', ') : '')
      + (s.shared.length ? (s.posted.length ? ' · ' : '') + 'Shared by hand: ' + s.shared.join(', ') : '')
      + (s.last ? ' · last ' + fmtDate(s.last) : '');
    return '<span class="am-badge am-badge--social" title="' + escapeHtml(tip) + '">📣 ' + n + '</span>';
  }

  function wireSocial(grid) {
    Array.from(grid.querySelectorAll('.am-social-btn')).forEach(btn => {
      btn.addEventListener('click', e => { e.preventDefault(); e.stopPropagation(); openSocial(btn.dataset.slug); });
    });
  }

  /* A connected Bluesky account carries the link in its card, not the text; by hand it is in the text. */
  function socLinkInText(net) {
    const n = soc.networks[net];
    if (!n.url_in_text) return false;
    return !(net === 'bluesky' && soc.can_post && (soc.providers || []).some(p => p.network === 'bluesky'));
  }
  function socLen(net, text) {
    const n = soc.networks[net];
    return Array.from(text).length + (socLinkInText(net) ? 1 + (n.url_cost || Array.from(soc.url).length) : 0);
  }

  function socShareUrl(net, text) {
    const tpl = soc.networks[net].share || '';
    if (!tpl) return '';
    const e = encodeURIComponent;
    return tpl.replace('{u}', e(soc.url)).replace('{t}', e(text)).replace('{h}', e(soc.title)).replace('{i}', e(soc.image || ''));
  }

  function socCopyText(net, text) {
    if (net === 'instagram' || net === 'reddit') return text;
    return text + '\n\n' + soc.url;
  }

  async function copyToClipboard(t) {
    try { await navigator.clipboard.writeText(t); return true; } catch (e) {
      const ta = document.createElement('textarea'); ta.value = t; ta.style.position = 'fixed'; ta.style.opacity = '0';
      document.body.appendChild(ta); ta.select();
      let ok = false; try { ok = document.execCommand('copy'); } catch (e2) {}
      ta.remove(); return ok;
    }
  }

  function socHistoryFor(net) {
    return (soc.history || []).filter(h => h.network === net && (h.status === 'posted' || h.status === 'shared'));
  }

  function renderSocial() {
    const d = soc, body = socEl('amSocialBody');
    const provBy = {};
    (d.providers || []).forEach(p => { (provBy[p.network] = provBy[p.network] || []).push(p); });
    const nets = SOC_ORDER.filter(k => d.networks[k]);
    const draft = !d.published;
    const anyPosted = (d.history || []).some(h => h.mode === 'api' && h.status === 'posted');

    const preview = `
      <div class="am-soc-preview">
        ${d.image ? `<div class="am-soc-preview-img" style="background-image:url('${escapeHtml(d.image)}')"></div>` : ''}
        <div class="am-soc-preview-txt">
          <div class="am-soc-preview-domain">${escapeHtml(d.domain)}</div>
          <div class="am-soc-preview-title">${escapeHtml(d.title)}</div>
          ${d.excerpt ? `<div class="am-soc-preview-ex">${escapeHtml(d.excerpt).slice(0, 160)}</div>` : ''}
          <a class="am-soc-preview-url" href="${escapeHtml(d.url)}" target="_blank" rel="noopener">${escapeHtml(d.url)}</a>
        </div>
      </div>`;

    const blocks = nets.map(k => {
      const n = d.networks[k], provs = provBy[k] || [], past = socHistoryFor(k);
      const connected = provs.length > 0 && d.can_post;
      const chips = connected
        ? provs.map(p => {
            const done = (d.history || []).some(h => h.provider_id === p.id && h.status === 'posted');
            return `<label class="am-soc-acct"><input type="checkbox" class="am-soc-pick" data-pid="${escapeHtml(p.id)}" data-net="${k}"${done || draft ? '' : ' checked'}${draft ? ' disabled' : ''}>
                    ${escapeHtml(p.name)}${done ? ' <span class="am-soc-posted">posted</span>' : ''}</label>`;
          }).join('')
        : '<span class="am-soc-mode">Copy &amp; open</span>';
      const shareBtn = n.share ? `<button type="button" class="am-soc-open" data-net="${k}"${draft ? ' disabled' : ''}>${escapeHtml(n.share_label || ('Open ' + n.label))} ↗</button>` : '';
      return `
        <section class="am-soc-net${connected ? ' is-connected' : ''}" data-net="${k}">
          <header class="am-soc-net-head">
            <strong>${escapeHtml(n.label)}</strong>
            ${connected ? '<span class="am-soc-mode am-soc-mode--api">Connected</span>' : ''}
            ${past.length ? `<span class="am-soc-posted" title="${escapeHtml(past.map(h => h.status + ' ' + fmtDate(h.at)).join(', '))}">✓ ${past.length}×</span>` : ''}
            <span class="am-soc-accts">${chips}</span>
          </header>
          <textarea class="am-soc-text" data-net="${k}" rows="${k === 'reddit' ? 2 : 4}">${escapeHtml(d.defaults[k] || '')}</textarea>
          <div class="am-soc-net-foot">
            <span class="am-soc-count" data-net="${k}"></span>
            ${n.note ? `<span class="am-soc-note">${escapeHtml(n.note)}</span>` : ''}
            <span class="am-soc-actions">
              <button type="button" class="am-soc-copy" data-net="${k}">Copy text</button>
              ${shareBtn}
              <button type="button" class="am-soc-mark" data-net="${k}" hidden>✓ Mark as shared</button>
            </span>
          </div>
        </section>`;
    }).join('');

    const hist = (d.history || []).slice().reverse().slice(0, 12).map(h => `
      <li class="am-soc-h am-soc-h--${escapeHtml(h.status)}" title="${escapeHtml(h.message || '')}">
        <span>${escapeHtml(fmtDate(h.at))}</span>
        <span>${escapeHtml((d.networks[h.network] || {}).label || h.network)}${h.provider_name ? ' · ' + escapeHtml(h.provider_name) : ''}</span>
        <span>${escapeHtml(h.status === 'shared' ? 'shared by hand' : (h.status === 'unknown' ? 'unclear — check' : h.status))}</span>
        ${h.post_url ? `<a href="${escapeHtml(h.post_url)}" target="_blank" rel="noopener">view ↗</a>` : '<span></span>'}
      </li>`).join('');

    const hasApi = d.can_post && (d.providers || []).length > 0;
    body.innerHTML = `
      ${draft ? '<div class="am-soc-warn">This article is a draft. Publish it first: the link would lead nowhere.</div>' : ''}
      ${preview}
      ${!(d.providers || []).length ? '<p class="am-soc-help">No accounts are connected on this site yet, so every network is copy-ready: copy the text, open the share window, then mark it as shared. Connect a Facebook Page, Bluesky or X account in Social Publisher to post straight from here.</p>' : ''}
      <div class="am-soc-nets">${blocks}</div>
      ${hasApi ? `
      <div class="am-soc-post">
        ${anyPosted ? '<label class="am-checkbox"><input type="checkbox" id="amSocRepost"> Post again where it was already posted</label>' : ''}
        <label class="am-checkbox"><input type="checkbox" id="amSocWithImage"> Facebook: post the picture instead of a link card</label>
        <div class="am-form-actions-right">
          <button type="button" class="am-btn am-btn--ghost" id="amSocPreview"${draft ? ' disabled' : ''}>Check first</button>
          <button type="button" class="am-btn am-btn--accent" id="amSocPost"${draft ? ' disabled' : ''}>Post now</button>
        </div>
      </div>` : ''}
      <div class="am-soc-results" id="amSocResults" aria-live="polite"></div>
      ${hist ? `<details class="am-soc-history"${anyPosted ? ' open' : ''}><summary>History</summary><ul>${hist}</ul></details>` : ''}`;

    body.querySelectorAll('.am-soc-text').forEach(ta => {
      const upd = () => {
        const k = ta.dataset.net, lim = d.networks[k].limit, n = socLen(k, ta.value);
        const c = body.querySelector('.am-soc-count[data-net="' + k + '"]');
        c.textContent = n + ' / ' + lim + (socLinkInText(k) ? ' (link included)' : (d.networks[k].url_in_text ? ' (link goes in the card)' : ''));
        c.classList.toggle('is-over', n > lim);
      };
      // Keep edits: the dialog re-renders after a post or a "Mark as shared".
      ta.addEventListener('input', () => { soc.defaults[ta.dataset.net] = ta.value; upd(); }); upd();
    });
    const textOf = k => body.querySelector('.am-soc-text[data-net="' + k + '"]').value.trim();
    const showMark = k => { const m = body.querySelector('.am-soc-mark[data-net="' + k + '"]'); if (m) m.hidden = false; };
    body.querySelectorAll('.am-soc-copy').forEach(b => b.addEventListener('click', async () => {
      const ok = await copyToClipboard(socCopyText(b.dataset.net, textOf(b.dataset.net)));
      b.textContent = ok ? 'Copied ✓' : 'Copy failed';
      setTimeout(() => { b.textContent = 'Copy text'; }, 1600);
      showMark(b.dataset.net);   // pasted by hand (Instagram has no share window) — it can be logged too
    }));
    body.querySelectorAll('.am-soc-open').forEach(b => b.addEventListener('click', async () => {
      const k = b.dataset.net;
      // Start the copy while the page still has focus, then open the window SYNCHRONOUSLY inside the
      // click (as the public share rack does) so no popup blocker sees it as unprompted.
      const copied = copyToClipboard(socCopyText(k, textOf(k)));   // the text is on the clipboard for networks that ignore it
      window.open(socShareUrl(k, textOf(k)), '_blank', 'noopener,width=680,height=720');
      showMark(k);
      await copied;
    }));
    body.querySelectorAll('.am-soc-mark').forEach(b => b.addEventListener('click', async () => {
      b.disabled = true;
      try {
        const r = await call('social_mark', {}, { body: { slug: d.slug, network: b.dataset.net } });
        soc.history = r.history; socialChanged(); renderSocial();
      } catch (e) { b.disabled = false; IP().say(b, 'Could not log it: ' + e.message, { kind: 'error' }); }
    }));
    const pv = socEl('amSocPreview'), po = socEl('amSocPost');
    if (pv) pv.addEventListener('click', () => sendSocial(true, pv));
    if (po) po.addEventListener('click', () => sendSocial(false, po));
  }

  function socPicked() {
    const body = socEl('amSocialBody');
    return Array.from(body.querySelectorAll('.am-soc-pick:checked')).map(cb => ({
      provider_id: cb.dataset.pid,
      text: body.querySelector('.am-soc-text[data-net="' + cb.dataset.net + '"]').value.trim(),
    }));
  }

  async function sendSocial(dry, srcBtn) {
    const posts = socPicked(), out = socEl('amSocResults');
    if (!posts.length) { out.innerHTML = '<div class="am-soc-r is-err">Tick at least one connected account.</div>'; return; }
    const repost = !!(socEl('amSocRepost') && socEl('amSocRepost').checked);
    if (!dry && !(await IP().ask(srcBtn || socEl('amSocPost'), 'Post this article to ' + posts.length + ' account' + (posts.length === 1 ? '' : 's') + ' now? It goes out publicly straight away.', { yes: 'Post now', danger: true }))) return;
    const btns = [socEl('amSocPreview'), socEl('amSocPost')].filter(Boolean);
    btns.forEach(b => { b.disabled = true; });
    out.innerHTML = '<div class="am-soc-r is-busy">' + (dry ? 'Checking…' : 'Posting…') + '</div>';
    try {
      const r = await call('social_post', {}, { body: { slug: soc.slug, posts, dry_run: dry, repost,
        with_image: !!(socEl('amSocWithImage') && socEl('amSocWithImage').checked) } });
      const lines = (r.results || []).map(x => `<div class="am-soc-r ${x.ok ? 'is-ok' : (['duplicate', 'unknown'].includes(x.status) ? 'is-warn' : 'is-err')}">
          <strong>${escapeHtml(x.provider_name || x.provider_id)}</strong> — ${escapeHtml(x.message || x.status)}
          ${x.post_url ? ` <a href="${escapeHtml(x.post_url)}" target="_blank" rel="noopener">view ↗</a>` : ''}</div>`).join('');
      if (!dry) { soc.history = r.history; socialChanged(); renderSocial(); }
      socEl('amSocResults').innerHTML = lines;
    } catch (e) {
      out.innerHTML = '<div class="am-soc-r is-err">' + escapeHtml(e.message) + '</div>';
    }
    btns.forEach(b => { if (b.isConnected) b.disabled = false; });
  }

  /* Recompute this article's card badge from the dialog's history (the grid re-renders from allArticles). */
  function socialChanged() {
    const art = allArticles.find(x => x.slug === soc.slug);
    if (!art) return;
    const posted = new Set(), shared = new Set(); let last = '';
    (soc.history || []).forEach(h => {
      if (h.status === 'posted') posted.add(h.network);
      if (h.status === 'shared') shared.add(h.network);
      if ((h.status === 'posted' || h.status === 'shared') && h.at > last) last = h.at;
    });
    art._social = { posted: [...posted], shared: [...shared], last };
  }

  async function openSocial(slug) {
    if (!socEl('amSocialModal') || !socEl('amSocialBody')) return;
    socEl('amSocialBody').innerHTML = '<div class="am-loading">Loading…</div>';
    socEl('amSocialModal').classList.add('open');
    try { soc = await call('social_compose', { slug }); renderSocial(); }
    catch (e) { socEl('amSocialBody').innerHTML = '<div class="am-loading">Error: ' + escapeHtml(e.message) + '</div>'; }
  }
  function closeSocial() { socEl('amSocialModal').classList.remove('open'); if (soc) applyFilter(); soc = null; }
  function wireSocialModal() {
    const m = socEl('amSocialModal'), x = socEl('amSocialClose');
    if (!m) return;
    if (x) x.addEventListener('click', closeSocial);
    m.addEventListener('click', e => { if (e.target === m) closeSocial(); });
    document.addEventListener('keydown', e => { if (e.key === 'Escape' && m.classList.contains('open')) closeSocial(); });
  }

  /* ---- List mode + bulk selection -------------------------------------
     Sites are heading past 30 articles; a grid of cards cannot be scanned or
     acted on in bulk. List mode is the same data as a table, with selection.
     Selection survives filtering (it is keyed by slug), so you can search,
     tick, search again, and delete the union. */
  let viewMode  = (function () { try { return localStorage.getItem('amViewMode') || 'grid'; } catch (e) { return 'grid'; } })();
  let lastItems = [];
  const selected = new Set();

  function renderList(items) {
    const grid = $('amGrid');
    if (!items.length) {
      grid.innerHTML = '<div class="am-loading">No articles match the current filter.</div>';
      return;
    }
    const rows = items.map(a => {
      const sl = escapeHtml(a.slug);
      const on = selected.has(a.slug);
      return `
        <tr data-slug="${sl}"${on ? ' class="is-selected"' : ''}>
          <td class="am-l-check"><input type="checkbox" class="am-l-cb" data-slug="${sl}"${on ? ' checked' : ''}></td>
          <td><span class="am-l-title" data-slug="${sl}">${escapeHtml(a.title || '(untitled)')}</span>
              <div class="am-l-slug">/${sl}</div>
              ${openTools(a)}</td>
          <td class="am-l-status">${a.published
              ? '<span class="am-badge am-badge--pub">live</span>'
              : '<span class="am-badge am-badge--draft">draft</span>'}${a.pinned ? ' \u{1F4CC}' : ''}${socialBadge(a)}</td>
          <td class="am-l-date">${fmtDate(a.date)}</td>
        </tr>`;
    }).join('');
    grid.innerHTML = `<table class="am-list">
        <thead><tr><th class="am-l-check"></th><th>Title</th><th>Status</th><th>Date</th></tr></thead>
        <tbody>${rows}</tbody></table>`;
    wireOpenTools(grid);
  }

  function syncBulkBar() {
    const bar = $('amBulkBar');
    if (!bar) return;
    bar.hidden = (viewMode !== 'list');
    const n = selected.size;
    const c = $('amBulkCount'); if (c) c.textContent = n + ' selected';
    const b = $('amBulkDelete'); if (b) b.disabled = (n === 0);
    const all = $('amSelectAll');
    if (all) all.checked = lastItems.length > 0 && lastItems.every(a => selected.has(a.slug));
  }

  function setViewMode(mode, noRender) {
    viewMode = mode;
    try { localStorage.setItem('amViewMode', mode); } catch (e) {}
    const g = $('amViewGrid'), l = $('amViewList');
    if (g && l) {
      g.classList.toggle('is-active', mode === 'grid');
      l.classList.toggle('is-active', mode === 'list');
      g.setAttribute('aria-pressed', mode === 'grid');
      l.setAttribute('aria-pressed', mode === 'list');
    }
    if (noRender) syncBulkBar(); else applyFilter();
  }

  async function bulkDelete() {
    const slugs = [...selected];
    if (!slugs.length) return;
    const ipBtn = IPB();
    if (!(await IP().ask(ipBtn, `Delete ${slugs.length} article${slugs.length === 1 ? '' : 's'}?\n\n`
               + `They are archived, not permanently removed.`, { yes: 'Delete', danger: true }))) return;
    const done = IP().busy(ipBtn, 'Processing…');   // the pressed button says so, in place
    try {
      const r = await call('delete_bulk', { slugs: slugs.join(',') });
      selected.clear();
      if (r && r.not_found && r.not_found.length) {
        IP().say(ipBtn, `Deleted ${r.count}. Not found: ${r.not_found.join(', ')}`, { kind: 'info', timeout: 0 });
      }
      await loadAll();
    } catch (e) {
      IP().say(ipBtn, 'Bulk delete failed: ' + e.message, { kind: 'error' });
    } finally {
      done(); syncBulkBar();
    }
  }

  function applyFilter() {
    const q = $('amSearch').value.toLowerCase();
    const status = $('amFilterStatus').value;
    let items = allArticles;
    if (status === 'published') items = items.filter(a => a.published);
    else if (status === 'draft') items = items.filter(a => !a.published);
    if (q) {
      items = items.filter(a =>
        (a.title || '').toLowerCase().includes(q) ||
        (a.eyebrow || '').toLowerCase().includes(q) ||
        (a.excerpt || '').toLowerCase().includes(q) ||
        (a.tags || []).some(t => (t || '').toLowerCase().includes(q))
      );
    }
    lastItems = items;
    if (viewMode === 'list') renderList(items); else renderGrid(items);
    syncBulkBar();
  }

  async function loadAll() {
    try {
      allArticles = await call('list');
      applyFilter();
      const stats = await call('stats');
      $('amStatTotal').textContent = stats.total;
      $('amStatPublished').textContent = stats.published;
      $('amStatDraft').textContent = stats.draft;
      $('amStatPinned').textContent = stats.pinned;
    } catch (e) {
      $('amGrid').innerHTML = `<div class="am-loading">Error: ${escapeHtml(e.message)}</div>`;
    }
  }

  // Editing lives in Page Manager now — redirect there with ?edit_article=slug
  // so PM's modal auto-opens via its normal flow. Keeps a single editor
  // surface for pages + articles and retains all PM features (iframe preview,
  // WYSIWYG, shortcode picker, autosave) for articles too.
  const PM_URL = '/admin/modules/PageManager/PageManager.php';
  function openEdit(slug) {
    window.location.href = PM_URL + '?edit_article=' + encodeURIComponent(slug);
  }

  function openNew() {
    window.location.href = PM_URL + '?new_article=1';
  }

  function closeModal() { $('amModal').classList.remove('open'); }

  /* the editor's hero row — a thumbnail that follows the URL box, Upload my own image, Unlock. */
  function wireEditorHero() {
    const url = $('amHero'), thumb = $('amHeroThumb'), up = $('amHeroUpBtn'), file = $('amHeroFile'), unlock = $('amHeroUnlockBtn'), msg = $('amHeroMsg');
    if (!url || !thumb || !up || !file || !unlock) return;
    const say = (t, cls) => { msg.textContent = t; msg.className = 'am-hero-msg' + (cls ? ' ' + cls : ''); };
    const paint = () => { const v = url.value.trim(); thumb.hidden = !v; if (v) thumb.src = v; };
    thumb.addEventListener('error', () => { thumb.hidden = true; say('That picture address does not load — check it before publishing.', 'is-err'); });
    thumb.addEventListener('load', () => { thumb.hidden = false; if (msg.classList.contains('is-err')) say(''); });
    url.addEventListener('input', paint); url.addEventListener('change', paint);
    up.addEventListener('click', () => {
      if (!$('amOriginalSlug').value) { say('Save the article first, then upload its picture.', 'is-err'); return; }
      file.value = ''; file.click();
    });
    file.addEventListener('change', async () => {
      const f = file.files && file.files[0]; if (!f) return;
      if (f.size > 20 * 1024 * 1024) { say('That file is ' + (f.size / 1048576).toFixed(1) + ' MB. The limit is 20 MB.', 'is-err'); return; }
      const label = up.textContent; up.disabled = true; up.textContent = 'Uploading…'; say('Uploading and fitting to 1600×900…', 'is-busy');
      try {
        const d = await uploadHero($('amOriginalSlug').value, f);
        url.value = d.hero_image; paint(); unlock.hidden = !d.hero_locked;
        say('Your picture is in place and locked — live on the site now.', 'is-ok');
      } catch (err) { say(err.message, 'is-err'); }
      up.textContent = label; up.disabled = false;
    });
    unlock.addEventListener('click', async () => {
      unlock.disabled = true; unlock.textContent = 'Processing…';
      try { await call('hero_unlock', { slug: $('amOriginalSlug').value }, { method: 'POST' }); unlock.hidden = true; say('Unlocked. Generate image and the article tools may replace this picture now.', 'is-ok'); }
      catch (err) { say(err.message, 'is-err'); }
      unlock.textContent = '🔒 Locked · Unlock'; unlock.disabled = false;
    });
    paint();
  }

  async function saveArticle() {
    const body = {
      slug: $('amSlug').value.trim(),
      title: $('amTitle').value.trim(),
      eyebrow: $('amEyebrow').value.trim(),
      excerpt: $('amExcerpt').value.trim(),
      body_html: $('amBody').value,
      hero_image: $('amHero').value.trim(),
      category: $('amCategory').value.trim(),
      tags: $('amTags').value.split(',').map(t => t.trim()).filter(Boolean),
      author: $('amAuthor').value.trim(),
      published: $('amPublished').checked,
      pinned: $('amPinned').checked,
      source: 'manual',
    };
    const ipBtn = IPB();
    if (!body.slug || !body.title) { IP().say(ipBtn, 'Slug and title are required.', { kind: 'error' }); return; }

    // If the slug was renamed, delete the old record first (rare case)
    const orig = $('amOriginalSlug').value;
    if (orig && orig !== body.slug) {
      if (!(await IP().ask(ipBtn, 'You changed the slug. This will DELETE the old record and create a new one. Continue?', { yes: 'Continue', danger: true }))) return;
      try { await call('delete', { slug: orig }); } catch (e) { /* ignore */ }
    }

    try {
      await call('save', {}, { body });
      closeModal();
      await loadAll();
    } catch (e) {
      IP().say(ipBtn, 'Save failed: ' + e.message, { kind: 'error' });
    }
  }

  async function deleteArticle() {
    const slug = $('amOriginalSlug').value;
    if (!slug) return;
    const ipBtn = IPB();
    if (!(await IP().ask(ipBtn, `Delete article "${slug}"? It will be archived, not permanently removed.`, { yes: 'Delete', danger: true }))) return;
    try {
      await call('delete', { slug });
      closeModal();
      await loadAll();
    } catch (e) {
      IP().say(ipBtn, 'Delete failed: ' + e.message, { kind: 'error' });
    }
  }

  // ── Article Right-Column Defaults (global; writes content_injection.article) ──
  async function openInject() {
    const ipBtn = IPB();
    const st = $('amInjStatus'); if (st) { st.textContent = ''; st.className = 'am-universal-status'; }
    try {
      const d = await call('article_injection_get');
      const c = d.config || {};
      $('amInjAffiliate').checked = !!c.affiliate;
      $('amInjUcs').checked = !!c.ucs;
      $('amInjColumns').value = String(c.columns || 1);
      const sel = $('amInjUcsSlug');
      sel.innerHTML = (d.stacks || []).map(s => `<option value="${escapeHtml(s.slug)}">${escapeHtml(s.label)} (${escapeHtml(s.slug)})</option>`).join('') || '<option value="">— no content stacks yet —</option>';
      sel.value = d.ucs_slug || '';
      $('amInjectModal').classList.add('open');
    } catch (e) { IP().say(ipBtn, 'Could not load article defaults: ' + e.message, { kind: 'error' }); }
  }
  function closeInject() { $('amInjectModal').classList.remove('open'); }
  async function saveInject() {
    const st = $('amInjStatus');
    try {
      const body = { affiliate: $('amInjAffiliate').checked, ucs: $('amInjUcs').checked, columns: $('amInjColumns').value, ucs_slug: $('amInjUcsSlug').value };
      await call('article_injection_save', {}, { body });
      st.textContent = 'Saved — applies to all articles.'; st.className = 'am-universal-status is-ok';
      setTimeout(closeInject, 1000);
      loadAll();   // refresh cards so the chips reflect the new default
    } catch (e) { st.textContent = 'Save failed: ' + e.message; st.className = 'am-universal-status is-error'; }
  }

  // ── listing settings (cards per page) ──
  async function openListing() {
    const ipBtn = IPB();
    const st = $('amListingStatus'); if (st) { st.textContent = ''; st.className = 'am-universal-status'; }
    try {
      const d = await call('listing_settings_get');
      $('amListingPerPage').value = String(d.cards_per_page || 0);
      $('amListingPerPage').max = String(d.max || 100);
      // card date options
      if ($('amDateSize'))   $('amDateSize').value   = String(d.date_size || '');
      if ($('amDateSize') && $('amDateSize').value !== String(d.date_size || '')) {   // a custom length set by hand: keep it
        const o = document.createElement('option'); o.value = String(d.date_size); o.textContent = 'Custom: ' + d.date_size;
        $('amDateSize').appendChild(o); $('amDateSize').value = o.value;
      }
      if ($('amDateFormat')) $('amDateFormat').value = String(d.date_format || '');
      if ($('amDateNewline'))    $('amDateNewline').checked    = !!d.date_newline;
      if ($('amDateBelowTitle')) $('amDateBelowTitle').checked = d.date_newline === 'title';
      if ($('amDateOnTop'))      $('amDateOnTop').checked      = !!d.date_on_top;
      $('amListingMeta').textContent = d.updated_at ? ('Last saved ' + fmtDate(d.updated_at) + (d.updated_by ? ' by ' + d.updated_by : '')) : 'Not set yet (off).';
      $('amListingModal').classList.add('open');
      $('amListingPerPage').focus();
    } catch (e) { IP().say(ipBtn, 'Could not load listing settings: ' + e.message, { kind: 'error' }); }
  }
  function closeListing() { $('amListingModal').classList.remove('open'); }
  async function saveListing() {
    const st = $('amListingStatus');
    const raw = String($('amListingPerPage').value || '0').trim();
    const n = /^\d+$/.test(raw) ? parseInt(raw, 10) : NaN;
    if (isNaN(n) || n < 0 || n > 100) { st.textContent = 'Enter a whole number from 0 to 100.'; st.className = 'am-universal-status is-error'; return; }
    try {
      const body = { cards_per_page: n };
      if ($('amDateSize')) {   //
        body.date_size    = $('amDateSize').value;
        body.date_format  = $('amDateFormat').value;
        body.date_newline = $('amDateBelowTitle').checked ? 'title' : ($('amDateNewline').checked ? '1' : '');
        body.date_on_top  = $('amDateOnTop').checked;
      }
      const d = await call('listing_settings_save', {}, { body });
      $('amListingPerPage').value = String(d.cards_per_page);
      st.textContent = d.cards_per_page > 0 ? ('Saved — listings show ' + d.cards_per_page + ' cards per page.') : 'Saved — pages are off; listings show as before.';
      st.className = 'am-universal-status is-ok';
      setTimeout(closeListing, 1200);
    } catch (e) { st.textContent = 'Save failed: ' + e.message; st.className = 'am-universal-status is-error'; }
  }

  async function migrateLegacy() {
    const ipBtn = IPB();
    if (!(await IP().ask(ipBtn, 'Migrate existing articles from Articles/index.json, page bodies, article-archive, and the hand-curated /articles page into ArticlesManager? Safe to re-run.', { yes: 'Migrate' }))) return;
    try {
      const r = await call('migrate');
      IP().say(ipBtn, `Migrated ${r.total_saved} articles.\npipeline_index=${r.pipeline_index}, page_bodies=${r.page_bodies}, article_archive=${r.article_archive}, hand_curated=${r.hand_curated}`, { kind: 'ok', timeout: 0 });
      await loadAll();
      const btn = $('amMigrateBtn');
      if (btn) btn.style.display = 'none';
    } catch (e) {
      IP().say(ipBtn, 'Migration failed: ' + e.message, { kind: 'error' });
    }
  }

  // "under the title" is a kind of "own line" — keep the two ticks consistent.
  document.addEventListener('change', (e) => {
    const t = e.target;
    if (t && t.id === 'amDateBelowTitle' && t.checked && $('amDateNewline')) $('amDateNewline').checked = true;
    if (t && t.id === 'amDateNewline' && !t.checked && $('amDateBelowTitle')) $('amDateBelowTitle').checked = false;
  });

  document.addEventListener('DOMContentLoaded', () => {
    wireEditorHero();   //
    $('amSearch').addEventListener('input', applyFilter);
    $('amFilterStatus').addEventListener('change', applyFilter);
    $('amNewBtn').addEventListener('click', openNew);
    $('amModalClose').addEventListener('click', closeModal);
    $('amCancelBtn').addEventListener('click', closeModal);
    $('amSaveBtn').addEventListener('click', saveArticle);
    $('amDeleteBtn').addEventListener('click', deleteArticle);
    const mig = $('amMigrateBtn');
    if (mig) mig.addEventListener('click', migrateLegacy);
    $('amInjectBtn').addEventListener('click', openInject);
    $('amInjectClose').addEventListener('click', closeInject);
    $('amInjCancel').addEventListener('click', closeInject);
    $('amInjSave').addEventListener('click', saveInject);
    const lb = $('amListingBtn');   // (null-safe)
    if (lb) {
      lb.addEventListener('click', openListing);
      $('amListingClose').addEventListener('click', closeListing);
      $('amListingCancel').addEventListener('click', closeListing);
      $('amListingSave').addEventListener('click', saveListing);
      $('amListingPerPage').addEventListener('keydown', (e) => { if (e.key === 'Enter') { e.preventDefault(); saveListing(); } });
    }
    wireSocialModal();   // (null-safe: a missing dialog shell must not stop loadAll)
    loadAll();
  });

  // list-mode wiring
  (function () {
    const g = $('amViewGrid'), l = $('amViewList');
    if (g) g.addEventListener('click', () => setViewMode('grid'));
    if (l) l.addEventListener('click', () => setViewMode('list'));
    const bd = $('amBulkDelete'); if (bd) bd.addEventListener('click', bulkDelete);
    const bc = $('amBulkClear');  if (bc) bc.addEventListener('click', () => { selected.clear(); applyFilter(); });
    const sa = $('amSelectAll');
    if (sa) sa.addEventListener('change', () => {
      if (sa.checked) lastItems.forEach(a => selected.add(a.slug));
      else lastItems.forEach(a => selected.delete(a.slug));
      applyFilter();
    });
    const grid = $('amGrid');
    if (grid) grid.addEventListener('click', (ev) => {
      const cb = ev.target.closest('.am-l-cb');
      if (cb) {
        if (cb.checked) selected.add(cb.dataset.slug); else selected.delete(cb.dataset.slug);
        const tr = cb.closest('tr'); if (tr) tr.classList.toggle('is-selected', cb.checked);
        syncBulkBar();
        return;
      }
      const t = ev.target.closest('.am-l-title');
      if (t) openEdit(t.dataset.slug);
    });
    setViewMode(viewMode, true);   // buttons + bulk bar only: loadAll() draws the first list
  })();
})();
