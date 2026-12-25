<?php
/**
 * Document Header + Body Shell (Clean - No Inline CSS)
 * @file    /header/document_header_body.php
 * @version 2025.10.13.18.15.00
 *
 * CHANGELOG:
 * - Removed inline CSS (moved to /css/header.css for proper separation of concerns)
 * - Added .menu-toggle hamburger button for mobile navigation
 * - Added mobile-specific classes to enable responsive menu
 * - Cleaner separation: PHP handles structure, CSS handles presentation
 * 
 * Requires: header_core.php (already included by page.php)
 * Uses: $artistName, $homeSlug, $MENU_ITEMS
 * Styles: /css/header.css (imported via styles.css)
 */

declare(strict_types=1);

if (!defined('SITE_ROOT')) {
  define('SITE_ROOT', realpath(__DIR__ . '/..') ?: dirname(__DIR__));
}

$h = fn($s)=>htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');

// ---------- Brand ----------
$artistName = isset($GLOBALS['artistName']) && trim((string)$GLOBALS['artistName']) !== ''
  ? trim((string)$GLOBALS['artistName'])
  : ($_SERVER['HTTP_HOST'] ?? 'Site');

$homeSlug = isset($GLOBALS['homeSlug']) && trim((string)$GLOBALS['homeSlug']) !== ''
  ? trim((string)$GLOBALS['homeSlug'])
  : 'home';

// ---------- Logo & Title Settings ----------
$ss = $GLOBALS['SITE_SETTINGS'] ?? [];
$enableLogo   = !empty($ss['enable_logo']);
$logoPath     = trim((string)($ss['logo_path'] ?? ''));
$logoMaxWidth = isset($ss['logo_max_width']) ? (int)$ss['logo_max_width'] : 0;
$logoMb       = isset($ss['logo_margin_bottom']) ? (float)$ss['logo_margin_bottom'] : 0;
// Show title only if site_name is non-empty AND show_site_title is enabled.
// show_site_title defaults to true when key is absent (backward compat).
$rawSiteName  = trim((string)($ss['site_name'] ?? ''));
$showTitleOpt = !array_key_exists('show_site_title', $ss) || !empty($ss['show_site_title']);
$showTitle    = ($rawSiteName !== '' && $showTitleOpt);

$requested = isset($_GET['p']) ? preg_replace('/[^a-z0-9_\-]/i','',(string)$_GET['p']) : $homeSlug;

// ---------- Menu (no candidates, single known path) ----------
$menuItems = [];
if (isset($GLOBALS['MENU_ITEMS']) && is_array($GLOBALS['MENU_ITEMS'])) {
  $menuItems = $GLOBALS['MENU_ITEMS'];
}
if (empty($menuItems)) {
  $menuPath = SITE_ROOT . '/admin/data/menu/menu_items.json';
  $raw = @file_get_contents($menuPath);
  if ($raw !== false) {
    $j = json_decode($raw, true);
    if (json_last_error() === JSON_ERROR_NONE && is_array($j)) {
      $source = isset($j['items']) && is_array($j['items']) ? $j['items']
              : (isset($j['menu']) && is_array($j['menu']) ? $j['menu']
              : (array_is_list($j) ? $j : []));
      $menuItems = $source;
    }
  }
}
// ---------- Login / Logout item (menu type "account", added in Menu Manager) ----------
// The page prints the signed-OUT face; a small script asks
// admin/modules/MenuManager/api/account_state.php and flips it to the signed-IN face,
// so cached or shared pages stay correct. The title may carry both faces: "Login / Logout".
// Door: a site with a member portal signs MEMBERS in; any other site, its CMS users.
$accountDoor = is_file(SITE_ROOT . '/member/auth.php') ? 'member' : 'admin';
$accountHere = (string)($_SERVER['REQUEST_URI'] ?? '/');   // come back to this page afterwards
if ($accountHere === '' || $accountHere[0] !== '/' || str_starts_with($accountHere, '//')) $accountHere = '/';
$accountFaces = function (string $title) use ($accountDoor, $accountHere): array {
  $parts = preg_split('~\s*[/|]\s*~', $title, 2);
  $in  = trim((string)($parts[0] ?? '')) ?: 'Login';
  $out = trim((string)($parts[1] ?? '')) ?: 'Logout';
  $next = rawurlencode($accountHere);
  return $accountDoor === 'member'
    ? ['in_title'=>$in,'in_url'=>'/member/login?next='.$next,'out_title'=>$out,'out_url'=>'/member/logout?next='.$next]
    : ['in_title'=>$in,'in_url'=>'/admin/login.php','out_title'=>$out,'out_url'=>'/admin/logout.php?next='.$next];
};
$hasAccountItem = false;

// normalize strictly
$normalized = [];
foreach ($menuItems as $it) {
  if (!is_array($it)) continue;
  $title = trim((string)($it['title'] ?? $it['label'] ?? $it['text'] ?? ''));
  $slug  = trim((string)($it['slug']  ?? ''));
  $url   = trim((string)($it['url']   ?? $it['href'] ?? ''));
  if (($it['type'] ?? '') === 'account') {
    $f = $accountFaces($title);
    $hasAccountItem = true;
    $normalized[] = ['title'=>$f['in_title'],'slug'=>'','url'=>$f['in_url'],'active'=>false,'account'=>$f];
    continue;
  }
  if ($url === '' && $slug !== '') $url = '/page.php?p=' . rawurlencode($slug);
  if ($title === '' && $url  !== '') $title = $url;
  if ($title === '' || $url === '') continue;
  $normalized[] = [
    'title'=>$title,
    'slug'=>$slug,
    'url'=>$url,
    'active'=>($slug !== '' && $slug === $requested),
  ];
}
$menuItems = $normalized;

// ---------- SHF (CardManager) — inject My Profile link for logged-in members ----------
// Hoisted from the user-menu block below so the main menu can react to login state.
$shfViewer = [];
$_shfAuthPath = SITE_ROOT . '/admin/modules/CardManager/lib/auth.php';
if (is_file($_shfAuthPath)) {
  require_once $_shfAuthPath;
  $shfViewer = shf_logged_in() ? shf_member() : [];
  if (!empty($shfViewer['username'])) {
    // Drop guest-only entries (case-insensitive) and inject a Dashboard pointing at the user's profile
    $hideGuestTitles = ['sign in','log in','login','join','join the crew','register','sign up'];
    $menuItems = array_values(array_filter($menuItems, fn($mi) => !in_array(mb_strtolower(trim((string)$mi['title'])), $hideGuestTitles, true)));
    $menuItems[] = [
      'title'  => 'Dashboard',
      'slug'   => '',
      'url'    => '/trader/' . rawurlencode((string)$shfViewer['username']),
      'active' => false,
    ];
  }
}

// ---------- Menu Disabled Check ----------
$menuDisabled = isset($GLOBALS['MENU_DISABLED']) ? (bool)$GLOBALS['MENU_DISABLED'] : false;
if (!$menuDisabled && isset($GLOBALS['MENU_SETTINGS']['menu_disabled'])) {
  $menuDisabled = (bool)$GLOBALS['MENU_SETTINGS']['menu_disabled'];
}

// ---------- sticky menu (Menu Manager → "Sticky Menu"). The menu only, not the header/logo: once the menu bar (phones: the hamburger) scrolls up to the top it is pinned there, in place.
// On by default. The menu gets a backing colour once it is stuck (the menu bar
// colour, at least 88% opaque, so text never shows through), and anchors land below it
// (scroll-padding-top = the header's measured height). --lum-sticky-top lets a site or a future
// top bar push it down; no top bar is printed on public pages today.
$menuSticky = !$menuDisabled && (!isset($GLOBALS['MENU_SETTINGS']['menu_sticky'])   // ON by default
  || filter_var($GLOBALS['MENU_SETTINGS']['menu_sticky'], FILTER_VALIDATE_BOOLEAN));
// phones and tablets have their own switch, ON unless saved off; "Sticky Menu" is the desktop one.
$phoneSticky = !$menuDisabled && (!isset($GLOBALS['MENU_SETTINGS']['menu_sticky_mobile'])
  || filter_var($GLOBALS['MENU_SETTINGS']['menu_sticky_mobile'], FILTER_VALIDATE_BOOLEAN));
$stickyBg = 'rgba(10,10,10,.88)';
if ($menuSticky || $phoneSticky) {
  $__mbc = (string)($GLOBALS['MENU_SETTINGS']['menu_bg_color'] ?? '');
  $__mbo = (float)($GLOBALS['MENU_SETTINGS']['menu_bg_opacity'] ?? 1);
  if (preg_match('/^#(?:[0-9a-f]{3}|[0-9a-f]{6})$/i', $__mbc) && function_exists('hc_rgba')) {
    $stickyBg = hc_rgba($__mbc, max(0.88, min(1.0, $__mbo)));
  }
  unset($__mbc, $__mbo);
}

// ---------- Styles for alignment ----------
$__ss = SITE_ROOT . '/admin/site-settings/site-style.php';
if (is_file($__ss)) { include $__ss; }

?>
<!-- DHB:BEGIN -->
<!-- Background scaffolding -->
<div id="background-container" aria-hidden="true"><video id="background-video" autoplay muted loop playsinline></video></div>
<div id="background-overlay" aria-hidden="true"></div>

<header class="header-shell header-menu is-fullwidth" id="dhb-header" data-ri="header">
  <div class="header-inner" id="dhb-header-inner" data-ri="header-inner">

    <div class="brand-wrap" id="dhb-brand-wrap" data-ri="brand-wrap">
      <?php if ($enableLogo && $logoPath): ?>
      <a class="brand-logo" id="dhb-brand-logo" data-ri="brand-logo"
         href="/page.php?p=<?php echo $h($homeSlug); ?>" aria-label="Home">
        <img id="dhb-brand-img" data-ri="brand-img"
             src="/<?php echo $h(ltrim($logoPath, '/')); ?><?php $__lf = SITE_ROOT . '/' . ltrim(strtok($logoPath, '?'), '/'); if (strpos($logoPath, '?') === false && is_file($__lf)) echo '?v=' . filemtime($__lf); /* a replaced logo is fetched fresh */ ?>"
             alt="<?php echo $h($artistName); ?> logo"
             <?php if ($logoMaxWidth): ?>style="max-width:min(<?php echo $logoMaxWidth; ?>px,45vw);height:auto;<?php if ($logoMb): ?>margin-bottom:<?php echo $logoMb; ?>rem;<?php endif; ?>"<?php endif; ?>>
      </a>
      <?php endif; ?>
      <?php if ($showTitle): ?>
      <h1 class="brand-title" id="dhb-brand-title" data-ri="brand-title">
        <a class="brand-link" id="dhb-brand-link" data-ri="brand-link"
           href="/page.php?p=<?php echo $h($homeSlug); ?>">
          <?php echo $h($artistName); ?>
        </a>
      </h1>
      <?php endif; ?>
    </div>

    <?php if (!$menuDisabled): ?>
    <nav class="nav-main main-navigation" aria-label="Main Menu" id="dhb-nav-main" data-ri="nav-main">
      <ul class="site-menu" id="dhb-site-menu" data-ri="site-menu">
        <?php foreach ($menuItems as $mi): ?>
          <?php if (!empty($mi['account'])): $f = $mi['account']; ?>
          <li class="menu-account" data-ri="menu-li" data-slug="" data-account="out"
              data-out-title="<?php echo $h($f['out_title']); ?>" data-out-url="<?php echo $h($f['out_url']); ?>">
            <a href="<?php echo $h($f['in_url']); ?>" data-ri="menu-a" rel="nofollow">
              <span class="txt"><?php echo $h($f['in_title']); ?></span>
            </a>
          </li>
          <?php continue; endif; ?>
          <li class="<?php echo !empty($mi['active']) ? 'active' : ''; ?>" data-ri="menu-li" data-slug="<?php echo $h($mi['slug']); ?>">
            <a href="<?php echo $h($mi['url']); ?>" data-ri="menu-a">
              <span class="txt"><?php echo $h($mi['title']); ?></span>
            </a>
          </li>
        <?php endforeach; ?>
      </ul>
    </nav>
    <?php if ($hasAccountItem): ?>
    <script>
    // Login / Logout item: flip to the signed-in face when the site says so.
    (function(){
      fetch('/admin/modules/MenuManager/api/account_state.php', {credentials:'same-origin', cache:'no-store'})
        .then(function(r){ return r.ok ? r.json() : null; })
        .then(function(d){
          if (!d || !d.signed_in) return;
          document.querySelectorAll('li.menu-account[data-account="out"]').forEach(function(li){
            var a = li.querySelector('a'), t = li.querySelector('.txt');
            if (!a || !t) return;
            a.href = li.getAttribute('data-out-url');
            t.textContent = li.getAttribute('data-out-title');
            li.setAttribute('data-account', 'in');
          });
        }).catch(function(){});
      // Signing in or out changes who the arena "You" tags point at.
      document.addEventListener('click', function(e){
        if (e.target.closest && e.target.closest('li.menu-account')) { try { sessionStorage.removeItem('arena_me'); } catch(x){} }
      });
    })();
    </script>
    <?php endif; ?>

    <!-- HAMBURGER MENU BUTTON for mobile -->
    <button class="menu-toggle" type="button" aria-label="Toggle navigation menu" aria-expanded="false" aria-controls="dhb-nav-main">
      <span class="hamburger"></span>
    </button>
    <?php endif; ?>

    <?php
    // Cart icon — shown when the site has an active shop or the owner turned it on (
    // includes/cart_drawer.php). Badge count syncs from localStorage via global_cart.php (footer).
    require_once SITE_ROOT . '/includes/cart_drawer.php';
    if (lum_cart_drawer_enabled()):
    ?>
    <a href="#" class="pfs-cart-icon" id="dhb-cart-icon" aria-label="Shopping cart" onclick="event.preventDefault();var __ms=document.getElementById('cart-sidebar');if(__ms){__ms.classList.toggle('ms-open');return;}if(window.toggleCart){toggleCart();return;}if(window.pfsToggleCart){pfsToggleCart();}">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
        <circle cx="9" cy="21" r="1"></circle>
        <circle cx="20" cy="21" r="1"></circle>
        <path d="M1 1h4l2.68 13.39a2 2 0 0 0 2 1.61h9.72a2 2 0 0 0 2-1.61L23 6H6"></path>
      </svg>
      <span class="pfs-cart-badge empty" id="pfsCartCount">0</span>
    </a>
    <script>
    // Sync the header cart badge to MyStore's localStorage cart (mystore_cart)
    // since the icon now opens MyStore's drawer. Falls back to Printful's
    // (pfs_cart) only when MyStore isn't on the page.
    (function(){
      function readCount(){
        try {
          var ms = JSON.parse(localStorage.getItem('mystore_cart') || '[]');
          if (Array.isArray(ms) && ms.length) {
            return ms.reduce(function(s,i){ return s + (parseInt(i.quantity,10) || 1); }, 0);
          }
          var pf = JSON.parse(localStorage.getItem('pfs_cart') || '[]');
          if (Array.isArray(pf) && pf.length) {
            return pf.reduce(function(s,i){ return s + (parseInt(i.qty,10) || 0); }, 0);
          }
        } catch(e){}
        return 0;
      }
      function paint(){
        var el = document.getElementById('pfsCartCount');
        if (!el) return;
        var n = readCount();
        el.textContent = n;
        el.classList.toggle('empty', n === 0);
      }
      paint();
      // Cross-tab updates
      window.addEventListener('storage', function(e){
        if (!e.key || e.key === 'mystore_cart' || e.key === 'pfs_cart') paint();
      });
      // Same-tab updates — MyStore dispatches this after every cart mutation
      window.addEventListener('mystore:cart-changed', paint);
      // Repaint shortly after load in case MyStore writes the cart on init
      setTimeout(paint, 200);
    })();
    </script>
    <?php endif; ?>

    <?php
    // SHF (CardManager) — search + user account menu, right of cart.
    // $shfViewer is already populated above (where Dashboard menu injection happens).
    // Gated by site-settings#card_manager.public_header_widget so the dev copy on
    // a dev copy doesn't render the public widget.
    if (is_file(SITE_ROOT . '/admin/modules/CardManager/module.json')
        && !empty($ss['card_manager']['public_header_widget'])):
    ?>
    <style>
    .shf-search { position:relative; margin-left:10px; display:flex; align-items:center; }
    .shf-search-input { width:220px; padding:8px 36px 8px 14px; background:rgba(0,0,0,.35); border:1px solid rgba(243,156,18,.25); border-radius:18px; color:#e8dfc8; font:inherit; font-size:.84rem; transition:width .18s, border-color .12s, background .12s; }
    .shf-search-input::placeholder { color:#7a8696; }
    .shf-search-input:focus { outline:none; width:300px; border-color:rgba(243,156,18,.55); background:rgba(0,0,0,.5); }
    .shf-search-icon { position:absolute; right:10px; top:50%; transform:translateY(-50%); color:#a8b1bc; pointer-events:none; font-size:.95rem; }
    .shf-search-icon-btn { display:none; background:transparent; border:1px solid rgba(243,156,18,.25); color:#a8b1bc; border-radius:50%; width:34px; height:34px; cursor:pointer; }
    .shf-search-icon-btn:hover { background:rgba(243,156,18,.1); color:#f39c12; }

    .shf-search-results { position:absolute; top:calc(100% + 6px); right:0; width:380px; max-width:90vw; background:#0f1726; border:1px solid rgba(243,156,18,.25); border-radius:10px; padding:6px; box-shadow:0 8px 24px rgba(0,0,0,.55); z-index:1500; max-height:420px; overflow-y:auto; }
    .shf-search-results[hidden] { display:none; }
    .shf-search-group { padding:4px 0; }
    .shf-search-group + .shf-search-group { border-top:1px solid rgba(255,255,255,.05); margin-top:4px; padding-top:8px; }
    .shf-search-group h4 { margin:0 8px 4px; font-size:.66rem; text-transform:uppercase; letter-spacing:.5px; color:#7a8696; font-weight:700; }
    .shf-search-row { display:flex; gap:9px; padding:7px 9px; border-radius:6px; color:#e8dfc8; text-decoration:none; align-items:center; font-size:.86rem; cursor:pointer; }
    .shf-search-row:hover, .shf-search-row.active { background:rgba(243,156,18,.12); color:#f39c12; }
    .shf-search-row .av { width:30px; height:30px; flex-shrink:0; }
    .shf-search-row .thumb { width:24px; height:32px; border-radius:3px; object-fit:cover; flex-shrink:0; background:#112240; }
    .shf-search-row .info { flex:1; min-width:0; }
    .shf-search-row .name { font-weight:600; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
    .shf-search-row .sub { font-size:.72rem; color:#8899aa; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
    .shf-search-row .price { font-size:.74rem; color:#22c55e; font-weight:700; flex-shrink:0; }
    .shf-search-empty { padding:18px 12px; text-align:center; font-size:.82rem; color:#8899aa; }
    .shf-search-foot { padding:9px 12px; font-size:.74rem; color:#8899aa; border-top:1px solid rgba(255,255,255,.06); }
    .shf-search-foot kbd { background:rgba(255,255,255,.08); padding:1px 6px; border-radius:3px; font-family:inherit; font-size:.76em; }

    @media (max-width: 720px) {
      .shf-search { margin-left:6px; }
      .shf-search-input { display:none; width:160px; padding-right:30px; }
      .shf-search.open .shf-search-input { display:inline-block; width:200px; }
      .shf-search.open .shf-search-icon-btn { display:none; }
      .shf-search-icon-btn { display:inline-flex; align-items:center; justify-content:center; }
      .shf-search-icon { display:none; }
      .shf-search.open .shf-search-icon { display:block; }
      .shf-search-results { right:-8px; width:calc(100vw - 24px); }
    }
    </style>
    <div class="shf-search" id="shfSearch">
      <input class="shf-search-input" type="search" placeholder="Search cards, @traders, sets…" id="shfSearchInput" autocomplete="off" spellcheck="false">
      <span class="shf-search-icon">🔍</span>
      <button class="shf-search-icon-btn" type="button" id="shfSearchToggle" aria-label="Open search">🔍</button>
      <div class="shf-search-results" id="shfSearchResults" hidden></div>
    </div>
    <script>
    (function(){
      const root = document.getElementById('shfSearch');
      if (!root) return;
      const input = document.getElementById('shfSearchInput');
      const results = document.getElementById('shfSearchResults');
      const toggle = document.getElementById('shfSearchToggle');
      const API = '/admin/modules/CardManager/member_api.php';
      let debounceT, lastQ = '', activeIdx = -1;
      const flat = [];

      function escHtml(s){ return String(s == null ? '' : s).replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c])); }
      function avHtml(u, url){
        const init = String(u || '?').charAt(0).toUpperCase();
        if (url) return `<span class="shf-av shf-av-img av"><img src="${escHtml(url)}" alt=""></span>`;
        return `<span class="shf-av shf-av-initial av">${escHtml(init)}</span>`;
      }

      function paint(d){
        flat.length = 0; activeIdx = -1;
        const r = (d && d.results) || { cards:[], traders:[], sets:[] };
        if (!r.cards.length && !r.traders.length && !r.sets.length) {
          results.innerHTML = '<div class="shf-search-empty">No results for "' + escHtml(d.q) + '".</div>';
          results.hidden = false;
          return;
        }
        let html = '';
        if (r.traders.length) {
          html += '<div class="shf-search-group"><h4>Traders</h4>';
          r.traders.forEach(t => {
            const idx = flat.length; flat.push({ kind:'trader', href:'/trader/' + encodeURIComponent(t.username) });
            html += `<a class="shf-search-row" data-idx="${idx}" href="/trader/${encodeURIComponent(t.username)}">${avHtml(t.username, t.avatar_url)}<div class="info"><div class="name">${escHtml(t.display_name || t.username)}</div><div class="sub">@${escHtml(t.username)}</div></div></a>`;
          });
          html += '</div>';
        }
        if (r.cards.length) {
          html += '<div class="shf-search-group"><h4>Cards</h4>';
          r.cards.forEach(c => {
            const idx = flat.length; flat.push({ kind:'card', href:'/trades?card=' + encodeURIComponent(c.id) });
            const sub = [c.set, c.condition, '@' + c.owner_username].filter(Boolean).join(' · ');
            const price = (c.price && c.price > 0) ? `<span class="price">$${Number(c.price).toFixed(2)}</span>` : '';
            html += `<a class="shf-search-row" data-idx="${idx}" href="/trades?card=${encodeURIComponent(c.id)}"><img class="thumb" src="${escHtml(c.image)}" alt="" onerror="this.style.display='none'"><div class="info"><div class="name">${escHtml(c.name)}</div><div class="sub">${escHtml(sub)}</div></div>${price}</a>`;
          });
          html += '</div>';
        }
        if (r.sets.length) {
          html += '<div class="shf-search-group"><h4>Sets</h4>';
          r.sets.forEach(s => {
            const idx = flat.length; flat.push({ kind:'set', href:'/trades?q=' + encodeURIComponent(s) });
            html += `<a class="shf-search-row" data-idx="${idx}" href="/trades?q=${encodeURIComponent(s)}"><div class="av" style="width:30px;height:30px;display:flex;align-items:center;justify-content:center;color:#8899aa">📦</div><div class="info"><div class="name">${escHtml(s)}</div><div class="sub">All cards from this set</div></div></a>`;
          });
          html += '</div>';
        }
        html += `<div class="shf-search-foot">Press <kbd>Enter</kbd> for all results · <kbd>Esc</kbd> to close</div>`;
        results.innerHTML = html;
        results.hidden = false;
      }

      async function doSearch(q){
        if (q === lastQ) return;
        lastQ = q;
        if (q.length < 2) { results.hidden = true; results.innerHTML = ''; return; }
        try {
          const r = await fetch(API + '?action=search&q=' + encodeURIComponent(q));
          const d = await r.json();
          if (lastQ === q) paint(d);
        } catch(e){}
      }

      input.addEventListener('input', () => {
        clearTimeout(debounceT);
        const q = input.value.trim();
        debounceT = setTimeout(() => doSearch(q), 220);
      });
      input.addEventListener('focus', () => { if (input.value.trim().length >= 2) results.hidden = false; });
      input.addEventListener('keydown', e => {
        if (e.key === 'Escape') { input.blur(); results.hidden = true; root.classList.remove('open'); return; }
        if (e.key === 'Enter')  {
          if (activeIdx >= 0 && flat[activeIdx]) { location.href = flat[activeIdx].href; e.preventDefault(); return; }
          const q = input.value.trim();
          if (q) location.href = '/trades?q=' + encodeURIComponent(q);
          e.preventDefault(); return;
        }
        if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
          e.preventDefault();
          if (!flat.length) return;
          activeIdx = e.key === 'ArrowDown'
            ? Math.min(activeIdx + 1, flat.length - 1)
            : Math.max(activeIdx - 1, 0);
          results.querySelectorAll('.shf-search-row').forEach((el, i) => el.classList.toggle('active', i === activeIdx));
          const el = results.querySelector(`[data-idx="${activeIdx}"]`);
          if (el) el.scrollIntoView({ block:'nearest' });
        }
      });

      // Mobile: tap icon to expand
      if (toggle) toggle.addEventListener('click', e => {
        e.stopPropagation();
        root.classList.add('open');
        setTimeout(() => input.focus(), 30);
      });

      document.addEventListener('click', e => {
        if (!root.contains(e.target)) { results.hidden = true; root.classList.remove('open'); }
      });
    })();
    </script>
    <?php /* SHF user menu continues — same CardManager guard */ ?>
    <style>
    .shf-usermenu { position:relative; margin-left:10px; }
    .shf-usermenu-trigger { background:transparent; border:none; padding:0; cursor:pointer; display:flex; align-items:center; gap:6px; }
    .shf-usermenu .shf-av { width:34px; height:34px; font-size:15px; border:2px solid rgba(243,156,18,.4); }
    .shf-usermenu-trigger:hover .shf-av { border-color:#f39c12; }
    .shf-usermenu-avwrap { position:relative; display:inline-flex; }
    .shf-usermenu-msgbadge { position:absolute; top:-4px; right:-4px; min-width:18px; height:18px; padding:0 5px; box-sizing:border-box; background:#c0392b; color:#fff; border:2px solid #0f1726; border-radius:10px; font-size:.62rem; font-weight:800; display:none; align-items:center; justify-content:center; line-height:1; box-shadow:0 0 0 1px rgba(0,0,0,.4); animation:shfMsgPulse 2.4s ease-in-out infinite; }
    .shf-usermenu-msgbadge.show { display:inline-flex; }
    @keyframes shfMsgPulse { 0%,100% { transform:scale(1); } 50% { transform:scale(1.12); } }
    .shf-usermenu-panel a .msgct { margin-left:auto; background:#c0392b; color:#fff; border-radius:10px; padding:1px 8px; font-size:.7rem; font-weight:700; display:none; }
    .shf-usermenu-panel a .msgct.show { display:inline-block; }
    .shf-usermenu-caret { color:#a8b1bc; font-size:.7rem; transition:transform .15s; }
    .shf-usermenu.open .shf-usermenu-caret { transform:rotate(180deg); }
    .shf-usermenu-panel { position:absolute; top:calc(100% + 6px); right:0; min-width:200px; background:#0f1726; border:1px solid rgba(243,156,18,.25); border-radius:10px; padding:6px; box-shadow:0 8px 24px rgba(0,0,0,.5); z-index:1500; display:none; }
    .shf-usermenu.open .shf-usermenu-panel { display:block; }
    .shf-usermenu-panel a { display:flex; align-items:center; gap:9px; padding:9px 12px; color:#e8dfc8; text-decoration:none; border-radius:6px; font-size:.86rem; }
    .shf-usermenu-panel a:hover { background:rgba(243,156,18,.1); color:#f39c12; }
    .shf-usermenu-panel .ico { width:18px; text-align:center; opacity:.7; }
    .shf-usermenu-panel .divider { height:1px; background:rgba(255,255,255,.06); margin:4px 0; }
    .shf-usermenu-panel .header { padding:9px 12px 6px; font-size:.74rem; color:#8899aa; }
    .shf-usermenu-panel .header strong { color:#f39c12; font-size:.88rem; display:block; }
    .shf-signin-pill { margin-left:10px; padding:6px 14px; background:transparent; border:1px solid rgba(243,156,18,.35); color:#f39c12; border-radius:18px; text-decoration:none; font-size:.78rem; font-weight:700; }
    .shf-signin-pill:hover { background:rgba(243,156,18,.1); }
    </style>
    <?php if (!empty($shfViewer)): ?>
    <div class="shf-usermenu" id="shfUserMenu">
      <button class="shf-usermenu-trigger" type="button" aria-haspopup="true" aria-expanded="false" aria-label="Account menu">
        <span class="shf-usermenu-avwrap">
          <?php echo shf_avatar_html($shfViewer, 34); ?>
          <span class="shf-usermenu-msgbadge" id="shfMsgBadge" aria-label="Unread messages">0</span>
        </span>
        <span class="shf-usermenu-caret">▾</span>
      </button>
      <div class="shf-usermenu-panel" role="menu">
        <div class="header">
          Signed in as
          <strong>@<?php echo htmlspecialchars($shfViewer['username'] ?? '', ENT_QUOTES, 'UTF-8'); ?></strong>
        </div>
        <div class="divider"></div>
        <a href="/account" role="menuitem"><span class="ico">⚙️</span> Account</a>
        <a href="/trader/<?php echo htmlspecialchars($shfViewer['username'] ?? '', ENT_QUOTES, 'UTF-8'); ?>" role="menuitem"><span class="ico">🏴‍☠️</span> My Trader Profile</a>
        <a href="/binder" role="menuitem"><span class="ico">📚</span> My Binder</a>
        <a href="/messages" role="menuitem"><span class="ico">💬</span> Messages <span class="msgct" id="shfMsgMenuCount">0</span></a>
        <a href="#" id="shfBundleMenuLink" role="menuitem" style="display:none"><span class="ico">📦</span> My Bundle <span style="margin-left:auto;background:#c0392b;color:#fff;border-radius:10px;padding:1px 8px;font-size:.7rem;font-weight:700" id="shfBundleMenuCount">0</span></a>
        <div class="divider"></div>
        <a href="/logout" role="menuitem"><span class="ico">🚪</span> Sign Out</a>
      </div>
    </div>
    <script>
    (function(){
      const root = document.getElementById('shfUserMenu');
      if (!root) return;
      const trigger = root.querySelector('.shf-usermenu-trigger');
      function close(){ root.classList.remove('open'); trigger.setAttribute('aria-expanded','false'); }
      trigger.addEventListener('click', e => {
        e.stopPropagation();
        const open = root.classList.toggle('open');
        trigger.setAttribute('aria-expanded', open ? 'true' : 'false');
      });
      document.addEventListener('click', e => { if (!root.contains(e.target)) close(); });
      document.addEventListener('keydown', e => { if (e.key === 'Escape') close(); });

      // Bundle entry — lives in the user menu, surfaces sessionStorage bundle
      function paintBundleEntry(){
        const link  = document.getElementById('shfBundleMenuLink');
        const count = document.getElementById('shfBundleMenuCount');
        if (!link) return;
        let b = null;
        try { b = JSON.parse(sessionStorage.getItem('shf_bundle_v1') || 'null'); } catch(e){}
        if (b && Array.isArray(b.cards) && b.cards.length) {
          count.textContent = b.cards.length;
          link.style.display = 'flex';
        } else {
          link.style.display = 'none';
        }
      }
      const bundleLink = document.getElementById('shfBundleMenuLink');
      if (bundleLink) bundleLink.addEventListener('click', e => {
        e.preventDefault();
        close();
        if (window.shfCardUI && typeof window.shfCardUI.openBundle === 'function') {
          window.shfCardUI.openBundle();
        } else {
          location.href = '/trades';
        }
      });
      paintBundleEntry();
      window.addEventListener('storage', paintBundleEntry);
      // Also repaint when the dropdown opens (sessionStorage doesn't fire on same-tab writes)
      trigger.addEventListener('click', () => setTimeout(paintBundleEntry, 0));

      // Unread-message badge — polls /admin/modules/CardManager/member_api.php?action=unread_count.
      // Hidden when count is 0; pulses red when there's anything new.
      const badge    = document.getElementById('shfMsgBadge');
      const menuCt   = document.getElementById('shfMsgMenuCount');
      let lastCount  = -1;
      function paintMsgBadge(n){
        if (typeof n !== 'number' || n < 0) n = 0;
        const display = n > 99 ? '99+' : String(n);
        if (badge) {
          badge.textContent = display;
          badge.classList.toggle('show', n > 0);
        }
        if (menuCt) {
          menuCt.textContent = display;
          menuCt.classList.toggle('show', n > 0);
        }
      }
      async function refreshMsgBadge(){
        try {
          const r = await fetch('/admin/modules/CardManager/member_api.php?action=unread_count', { credentials:'same-origin' });
          if (!r.ok) return;
          const d = await r.json();
          if (d && d.ok && typeof d.count === 'number') {
            if (d.count !== lastCount) { lastCount = d.count; paintMsgBadge(d.count); }
          }
        } catch(e){}
      }
      refreshMsgBadge();
      setInterval(refreshMsgBadge, 60000);
      window.addEventListener('focus', refreshMsgBadge);
      // Allow other code (e.g. messages page after marking read) to force-refresh
      window.shfRefreshMsgBadge = refreshMsgBadge;
    })();
    </script>
    <?php endif; ?>
    <?php
    // Emit shf_card_ui_once() globally so the bundle chip + lightbox + modals
    // are available on every page (not just shf_* shortcodes). Site-gated:
    // CardManager (trading platform) is an optional add-on module.
    if (is_file(SITE_ROOT . '/admin/modules/CardManager/lib/auth.php')) {
      require_once SITE_ROOT . '/includes/module-renderers.php';
      if (function_exists('shf_card_ui_once')) echo shf_card_ui_once();
    }
    ?>
    <?php if (empty($shfViewer)): ?>
    <a href="/login" class="shf-signin-pill">Sign In</a>
    <?php endif; ?>
    <?php endif; ?>

  </div>
</header>
<?php if ($menuSticky || $phoneSticky): ?>
<style id="lum-sticky-menu">
/* only the MENU sticks. The header and logo scroll away as before; when the menu bar (on
   phones: the hamburger) reaches the top it is pinned there at the same left and width, a spacer holds its
   place so nothing jumps, and a full-width backing bar sits behind it. No transform/filter on the menu
   itself: the phone menu is position:fixed inside it. */
#lum-menu-bar{position:fixed;left:0;right:0;top:var(--lum-sticky-top,0px);z-index:999;pointer-events:none;
  background:<?php echo $h($stickyBg); ?>;box-shadow:0 6px 22px rgba(0,0,0,.35);opacity:0;transition:opacity .2s ease;height:0}
html.lum-menu-pinned #lum-menu-bar{opacity:1}
@supports ((-webkit-backdrop-filter:blur(1px)) or (backdrop-filter:blur(1px))){#lum-menu-bar{-webkit-backdrop-filter:blur(8px);backdrop-filter:blur(8px)}}
.lum-pinned{position:fixed!important;z-index:1000!important;margin:0!important}
.lum-pin-spacer{display:block;flex:0 0 auto;visibility:hidden;pointer-events:none}
html.lum-menu-pinned{scroll-padding-top:calc(var(--lum-menu-h,56px) + var(--lum-sticky-top,0px) + 12px)}
/* Desktop: the menu pins once the header is off screen, so the header can
   go above the bar and drop its blur unseen. A menu that still cannot show (trapped, wrapped, covered) is not pinned. */
@media screen and (min-width:1024px){
html.lum-menu-ready{scroll-padding-top:calc(var(--lum-menu-h,56px) + var(--lum-sticky-top,0px) + 12px)}
html.lum-menu-pinned #lum-menu-bar{z-index:998}
html.lum-menu-pinned #dhb-header{z-index:999!important}
html.lum-menu-pinned #dhb-header,html.lum-menu-pinned #dhb-header .header-inner{-webkit-backdrop-filter:none!important;backdrop-filter:none!important;
  filter:none!important;transform:none!important;perspective:none!important;contain:none!important;will-change:auto!important;
  animation:none!important;transition:none!important}
#dhb-header .lum-tight .site-menu{gap:3px!important;padding:0!important}
#dhb-header .lum-tight .site-menu>li{margin-left:0!important;margin-right:0!important}
#dhb-header .lum-tight .site-menu>li>a{padding-left:7px!important;padding-right:7px!important}
#dhb-header .lum-pinned{box-sizing:border-box!important;transition:none!important}
}
@media (prefers-reduced-motion:reduce){#lum-menu-bar{transition:none}}
@media print{#lum-menu-bar,.lum-pin-spacer{display:none!important}#dhb-header .lum-pinned{position:static!important;width:auto!important}}
/* phones and tablets: one slim row (logo or site name, hamburger) stays up once the header has
   scrolled away. The row lives in the header and covers what is left of it, so dropping the header's blur/transform
   shows nothing, and it lets the fixed row and menu hold to the screen instead of to the header. */
#lum-phone-row{display:none}
@media screen and (max-width:1023.98px){
html.lum-row-ready,html.lum-chip-on{scroll-padding-top:calc(68px + var(--lum-sticky-top,0px) + env(safe-area-inset-top,0px))}
html.lum-chip-on #dhb-header{z-index:999!important;overflow:visible!important;clip-path:none!important}
html.lum-chip-on #dhb-header,html.lum-chip-on #dhb-header .header-inner{-webkit-backdrop-filter:none!important;backdrop-filter:none!important;
  filter:none!important;transform:none!important;perspective:none!important;contain:none!important;will-change:auto!important;animation:none!important;transition:none!important}
html.lum-chip-on #lum-phone-row{display:flex;align-items:center;position:fixed;left:0;right:0;z-index:1000;box-sizing:border-box;margin:0;
  top:calc(var(--lum-sticky-top,0px) + var(--lum-chip-dodge,0px));height:calc(56px + env(safe-area-inset-top,0px));
  padding:env(safe-area-inset-top,0px) calc(64px + env(safe-area-inset-right,0px)) 0 calc(14px + env(safe-area-inset-left,0px));
  background:var(--lum-row-bg,<?php echo $h($stickyBg); ?>);box-shadow:0 2px 12px rgba(0,0,0,.28)}
@supports ((-webkit-backdrop-filter:blur(1px)) or (backdrop-filter:blur(1px))){html.lum-chip-on #lum-phone-row{-webkit-backdrop-filter:blur(10px);backdrop-filter:blur(10px)}}
#dhb-header #lum-phone-row a{display:flex;align-items:center;justify-content:flex-start;gap:10px;min-width:0;max-width:100%;height:56px;margin:0;padding:0;border:0;background:none;text-decoration:none}
#dhb-header #lum-phone-row img{display:block;width:auto;height:auto;max-height:40px;max-width:min(160px,48vw);margin:0;object-fit:contain;flex:0 0 auto}
#dhb-header #lum-phone-row span{overflow:hidden;text-overflow:ellipsis;white-space:nowrap;font-size:17px;line-height:1.2;letter-spacing:normal;text-shadow:none}
body.mobile-menu-active #lum-phone-row{visibility:hidden}
#dhb-header .menu-toggle.lum-chip{position:fixed!important;z-index:1001!important;margin:0!important;left:auto!important;bottom:auto!important;
  width:44px!important;height:44px!important;min-height:44px!important;display:flex!important;align-items:center!important;justify-content:center!important;
  top:calc(var(--lum-sticky-top,0px) + var(--lum-chip-dodge,0px) + 6px + env(safe-area-inset-top,0px))!important;
  right:calc(10px + env(safe-area-inset-right,0px))!important;transition:none!important}
#dhb-header .menu-toggle.lum-chip::before{content:'';position:absolute;inset:0;z-index:-1;border-radius:10px;background:var(--lum-chip-bg,transparent)}
body.mobile-menu-active #dhb-header .menu-toggle.lum-chip::before{background:var(--lum-chip-bg,var(--lum-row-bg,<?php echo $h($stickyBg); ?>))}
}
/* tablets (and phones) whose header shows the full menu: the row brings the hamburger and its panel with it */
@media screen and (max-width:1023.98px){
html.lum-row-full #dhb-header .menu-toggle.lum-chip{background:none;border:0;padding:10px;cursor:pointer}
html.lum-row-full .menu-toggle .hamburger,html.lum-row-full .menu-toggle .hamburger::before,html.lum-row-full .menu-toggle .hamburger::after{display:block;width:24px;height:2px;border-radius:2px;background-color:currentColor}
html.lum-row-full .menu-toggle .hamburger{position:relative}
html.lum-row-full .menu-toggle .hamburger::before,html.lum-row-full .menu-toggle .hamburger::after{content:'';position:absolute;left:0}
html.lum-row-full .menu-toggle .hamburger::before{top:-7px}html.lum-row-full .menu-toggle .hamburger::after{top:7px}
html.lum-row-full body.mobile-menu-active .menu-toggle.lum-chip .hamburger{background-color:transparent!important}
html.lum-row-full body.mobile-menu-active .menu-toggle.lum-chip .hamburger::before{top:0;transform:rotate(45deg)}
html.lum-row-full body.mobile-menu-active .menu-toggle.lum-chip .hamburger::after{top:0;transform:rotate(-45deg)}
html.lum-row-full #dhb-nav-main{transition:none!important}
html.lum-row-full body.mobile-menu-active{overflow:hidden;position:fixed;width:100%;height:100vh}
html.lum-row-full body.mobile-menu-active #dhb-nav-main{display:block!important;position:fixed!important;inset:0!important;width:100%!important;height:100%!important;max-width:none!important;
  margin:0!important;padding:64px 20px 24px!important;box-sizing:border-box;z-index:1000;overflow-y:auto;background:rgba(10,10,14,.96)!important}
html.lum-row-full body.mobile-menu-active #dhb-site-menu{display:flex!important;flex-flow:column nowrap!important;align-items:center!important;gap:8px;max-width:none!important;margin:0 auto!important}
}
@media print{#dhb-header .menu-toggle.lum-chip,html #lum-phone-row{display:none!important}}
</style>
<script id="lum-sticky-menu-js">
(function(){
  var nav=document.getElementById('dhb-nav-main'), hd=document.getElementById('dhb-header'); if(!nav||!hd) return;
  var tog=hd.querySelector('.menu-toggle'), de=document.documentElement, PAD=6;
  var bar=document.createElement('div'); bar.id='lum-menu-bar'; bar.setAttribute('aria-hidden','true'); document.body.appendChild(bar);
  var cur=null, spacer=null, able=false, seen=0, miss=0, tick=false;
  var small=window.matchMedia('(max-width:1023.98px)');
  var DESK=<?php echo $menuSticky ? 1 : 0; ?>, PHONE=<?php echo $phoneSticky ? 1 : 0; ?>, NAME=<?php echo json_encode((string)$artistName, JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?: '""'; ?>;
  function vis(el){ if(!el) return false; var cs=getComputedStyle(el); return cs.display!=='none' && cs.visibility!=='hidden' && el.offsetWidth>0; }
  function target(){ // desktop: the menu bar. Phones: nothing here, the hamburger is the chip
    if (small.matches || !DESK) return null; // small screens have the phone row (below)
    if ((tog && vis(tog)) || !vis(nav) || !nav.querySelector('a')) return null;
    return /fixed|sticky/.test(getComputedStyle(cur?spacer:nav).position+getComputedStyle(hd).position) ? null : nav; } // the site keeps it up itself
  function topOff(){ return parseFloat(getComputedStyle(de).getPropertyValue('--lum-sticky-top'))||0; }
  function unpin(){ if(!cur) return; cur.classList.remove('lum-pinned','lum-tight'); cur.style.top=cur.style.left=cur.style.width='';
    if(spacer&&spacer.parentNode) spacer.parentNode.removeChild(spacer); spacer=null; cur=null; de.classList.remove('lum-menu-pinned'); bar.style.height='0'; bar.style.background=''; }
  function items(){ return Array.prototype.filter.call(nav.querySelectorAll('.site-menu > li'), function(li){ return li.offsetWidth>0; }); }
  function oneRow(){ var l=items(), i; if(!l.length) return false; var h=Math.max.apply(null,l.map(function(x){ return x.offsetHeight; })), c=l.map(function(x){ var r=x.getBoundingClientRect(); return r.top+r.height/2; });
    for(i=1;i<c.length;i++) if(Math.abs(c[i]-c[0])>h/2) return false;
    return l[0].getBoundingClientRect().left>=0 && l[l.length-1].getBoundingClientRect().right<=de.clientWidth; }
  function above(){ // a full-width bar the page itself keeps at the top (ticker, announcement)
    var d=0, t=topOff()+2, y=t; [.25,.5,.75].forEach(function(f){ (document.elementsFromPoint(innerWidth*f,y)||[]).forEach(function(el){ if(hd.contains(el)) return;
      for(var e=el;e&&e!==document.body;e=e.parentElement){ if(!/fixed|sticky/.test(getComputedStyle(e).position)) continue; var r=e.getBoundingClientRect();
        if(r.top<=y&&r.height<160&&r.width>=innerWidth/2&&r.bottom-topOff()>d) d=r.bottom-topOff(); break; } }); }); return d; }
  function pin(t){ var r=t.getBoundingClientRect(), cs=getComputedStyle(t), W=de.clientWidth, up=above();
    spacer=document.createElement('div'); spacer.className='lum-pin-spacer';
    spacer.style.width=r.width+'px'; spacer.style.height=r.height+'px';
    spacer.style.marginLeft=cs.marginLeft; spacer.style.marginRight=cs.marginRight; spacer.style.marginTop=cs.marginTop; spacer.style.marginBottom=cs.marginBottom;
    t.parentNode.insertBefore(spacer,t);
    t.classList.add('lum-pinned'); cur=t; de.classList.add('lum-menu-pinned');
    t.style.top=(topOff()+up+PAD)+'px'; t.style.left=r.left+'px'; t.style.width=r.width+'px';
    if(!oneRow()){ t.style.left='16px'; t.style.width=(W-32)+'px'; } // it wraps beside the logo: give it the whole row
    if(!oneRow()) t.classList.add('lum-tight');
    var n=t.getBoundingClientRect(), h=n.height+PAD*2; bar.style.height=h+'px'; bar.style.top=(topOff()+up)+'px';
    de.style.setProperty('--lum-menu-h',(h+up)+'px');
    var link=items()[0], ink=link&&link.querySelector('a'), box=ink&&lum(getComputedStyle(ink).backgroundColor), a=ink&&lum(getComputedStyle(ink).color), b=lum(getComputedStyle(bar).backgroundColor);
    if(a!=null&&b!=null&&box==null&&(Math.max(a,b)+.05)/(Math.min(a,b)+.05)<3) bar.style.background=a<.18?'rgba(255,255,255,.96)':'rgba(10,10,10,.92)';
    return Math.abs(n.top-topOff()-up-PAD)<=2 && n.left>=-1 && n.right<=W+1 && n.height>8 && h<=Math.max(120,innerHeight*.15) && oneRow(); }
  function covered(){ var l=items(), k=0; l.forEach(function(li){ var r=li.getBoundingClientRect(), e=document.elementFromPoint(r.left+r.width/2,r.top+r.height/2);
      if(e&&!nav.contains(e)) k++; }); return k>l.length/2; }
  function measure(){ unpin(); var t=target(); able=false; de.classList.remove('lum-menu-ready'); if(!t) return;
    able=pin(t); unpin(); // tried out unseen, in one frame: a menu that cannot show is never pinned
    var sp=getComputedStyle(de).scrollPaddingTop; if(able&&(sp==='auto'||sp==='0px')) de.classList.add('lum-menu-ready'); }
  function check(){ tick=false; if (small.matches || document.body.classList.contains('mobile-menu-active')) return;
    var gone=hd.getBoundingClientRect().bottom<=0;
    if(cur&&!gone) unpin(); else if(cur){ if(Date.now()-seen>250){ seen=Date.now(); var d=topOff()+above(); bar.style.top=d+'px'; cur.style.top=(d+PAD)+'px'; } }
    else if(gone&&able&&Date.now()-miss>400){ var t=target(); if(!t) return; seen=Date.now();
      if(!pin(t)){ unpin(); able=false; de.classList.remove('lum-menu-ready'); } // held by the theme after all
      else if(covered()){ unpin(); miss=Date.now(); } } }
  function remeasure(){ measure(); check(); }
  measure(); check();
  window.addEventListener('scroll', function(){ if(!tick){ tick=true; requestAnimationFrame(check); } }, {passive:true});
  window.addEventListener('resize', remeasure, {passive:true}); window.addEventListener('load', remeasure);

  /* ---- phones and tablets, the row ---- */
  if(!tog) return;
  var on=false, hole=null, off=false, dodgeAt=0, ctick=false, openY=null, openUrl='', row=null;
  function Y(){ return window.pageYOffset||0; }
  function isOpen(){ return document.body.classList.contains('mobile-menu-active'); }
  function chipMode(){ return !!PHONE && small.matches && (on || vis(tog) || (vis(nav) && getComputedStyle(nav).position!=='fixed' && !!nav.querySelector('a'))); }
  function lum(c){ var m=String(c).match(/[\d.]+/g); if(!m||m.length<3||(m.length>3&&+m[3]<.1)) return null;
    var f=m.slice(0,3).map(function(v){ v=v/255; return v<=.03928?v/12.92:Math.pow((v+.055)/1.055,2.4); }); return .2126*f[0]+.7152*f[1]+.0722*f[2]; }
  function rgba(c){ var m=String(c).match(/[\d.]+/g); return m&&m.length>2?[+m[0],+m[1],+m[2],m.length>3?+m[3]:1]:null; }
  function clash(a,b){ return a!=null&&b!=null&&(Math.max(a,b)+.05)/(Math.min(a,b)+.05)<3; }
  function build(){ if(row) return; row=document.createElement('div'); row.id='lum-phone-row';
    var a=document.createElement('a'), l=hd.querySelector('.brand-logo'), t=hd.querySelector('.brand-link'), im=hd.querySelector('.brand-logo img'); a.href=((l||t)||{}).href||'/';
    var ok=im&&!(im.complete&&!im.naturalWidth), txt=((t&&t.textContent)||NAME||location.hostname).replace(/\s+/g,' ').trim();
    var sp=document.createElement('span'); sp.textContent=txt; if(t){ var c=getComputedStyle(t); sp.style.cssText='font-family:'+c.fontFamily.replace(/"/g,"'")+';font-weight:'+c.fontWeight; }
    if(ok){ var i=new Image(); i.alt=txt; i.src=im.currentSrc||im.src; i.onerror=function(){ if(i.parentNode) a.replaceChild(sp,i); }; a.appendChild(i); }
    if(!ok||(t&&vis(t))){ if(ok) i.alt=''; a.appendChild(sp); }
    row.appendChild(a); hd.insertBefore(row,hd.firstChild);
    // the header's own colour, made solid enough to read over the page; none set = the menu bar's
    var bg=rgba(getComputedStyle(hd).backgroundColor); if(!bg||bg[3]<.05) bg=rgba(getComputedStyle(hd.querySelector('.header-inner')||hd).backgroundColor);
    if(bg&&bg[3]>=.05) row.style.setProperty('--lum-row-bg','rgba('+bg[0]+','+bg[1]+','+bg[2]+','+Math.max(.92,bg[3])+')');
    tog.style.setProperty('--lum-row-bg',row.style.getPropertyValue('--lum-row-bg')); }
  function paint(){ // what is on the row must show on it
    var b=lum(getComputedStyle(row).backgroundColor), bars=tog.querySelector('.hamburger'), a=bars&&lum(getComputedStyle(bars).backgroundColor), t=hd.querySelector('.brand-link'), sp=row.querySelector('span');
    tog.style.removeProperty('--lum-chip-bg'); if(clash(a,b)) tog.style.setProperty('--lum-chip-bg', a<.18?'rgba(255,255,255,.94)':'rgba(10,10,10,.88)');
    if(sp){ var k=t?getComputedStyle(t).color:''; sp.style.color=(!k||lum(k)==null||clash(lum(k),b))?(b<.18?'#fff':'#111'):k; } }
  function dodge(){ // sit under a bar the page itself keeps at the top (ticker, announcement, its own toolbar)
    if (Date.now()-dodgeAt<250) return; dodgeAt=Date.now();
    var d=0, x=window.innerWidth/2, y=topOff()+2;
    (document.elementsFromPoint(x,y)||[]).forEach(function(el){ if(hd.contains(el)) return;
      for(var e=el;e&&e!==document.body;e=e.parentElement){ var p=getComputedStyle(e).position; if(p!=='fixed'&&p!=='sticky') continue;
        var r=e.getBoundingClientRect(); if(r.top<=y&&r.height<160&&r.width>=window.innerWidth/2&&r.bottom-topOff()>d) d=r.bottom-topOff(); break; } });
    de.style.setProperty('--lum-chip-dodge',Math.min(d,160)+'px'); }
  function chipOn(){ build(); if(vis(tog)){ var r=tog.getBoundingClientRect(), cs=getComputedStyle(tog);
      hole=document.createElement('span'); hole.className='lum-pin-spacer'; hole.setAttribute('aria-hidden','true');
      hole.style.cssText='width:'+r.width+'px;height:'+r.height+'px;margin:'+cs.margin; tog.parentNode.insertBefore(hole,tog); } else de.classList.add('lum-row-full');
    tog.classList.add('lum-chip'); de.classList.add('lum-chip-on'); on=true; dodgeAt=0; dodge(); paint();
    var w=row.getBoundingClientRect(), d=topOff()+(parseFloat(de.style.getPropertyValue('--lum-chip-dodge'))||0), b=tog.getBoundingClientRect();
    if (Math.abs(w.top-d)>2||Math.abs(w.left)>2||w.width<de.clientWidth-4||b.top<-2||b.bottom>w.bottom+2||b.width<30) { chipOff(); off=true; } } // the theme still holds it: no row at all
  function chipOff(){ if(!on) return; on=false; tog.classList.remove('lum-chip'); de.classList.remove('lum-chip-on','lum-row-full');
    if(hole&&hole.parentNode) hole.parentNode.removeChild(hole); hole=null; }
  function keeps(){ return /fixed|sticky/.test(getComputedStyle(hd).position); } // the site keeps its header up itself
  function ready(){ de.classList.remove('lum-row-ready'); if(isOpen()||!chipMode()||keeps()||off) return;
    var sp=getComputedStyle(de).scrollPaddingTop; if(on||sp==='auto'||sp==='0px') de.classList.add('lum-row-ready'); }
  function chip(){ ctick=false; if(isOpen()) return;
    if(!chipMode()||keeps()){ chipOff(); return; }
    var d=topOff()+(on?(parseFloat(de.style.getPropertyValue('--lum-chip-dodge'))||0):0), gone=hd.getBoundingClientRect().bottom<=d+56;
    if(gone&&!on&&!off) { chipOn(); if(off) ready(); } else if(!gone&&on) chipOff(); else if(on) dodge(); }
  function chipTick(){ if(!ctick){ ctick=true; requestAnimationFrame(chip); } }
  var seenW=window.innerWidth;
  function chipSize(){ if(window.innerWidth===seenW) { chipTick(); return; } // a phone's address bar only changes the height
    seenW=window.innerWidth; off=false;
    if(isOpen()&&(!small.matches||(nav.offsetWidth&&getComputedStyle(nav).position!=='fixed'))) document.body.classList.remove('mobile-menu-active'); // rotated to the full menu
    if(isOpen()) return; chipOff(); ready(); chip(); }
  // The open menu holds the page still (body fixed), which drops it to the top: put the reader back on closing.
  document.addEventListener('click',function(e){ if(small.matches&&!isOpen()&&tog.contains(e.target)){ openY=Y(); openUrl=location.href; } },true);
  new MutationObserver(function(){ var o=isOpen(); if(small.matches&&(tog.getAttribute('aria-expanded')==='true')!==o) tog.setAttribute('aria-expanded',o?'true':'false');
    if(o||openY===null) return; var y=openY, same=location.href===openUrl, base=location.href.split('#')[0]===openUrl.split('#')[0]; openY=null;
    if(same) window.scrollTo({top:y,behavior:'instant'});
    else if(base&&location.hash.length>1){ var t=null; try{ t=document.getElementById(decodeURIComponent(location.hash.slice(1))); }catch(x){} if(t) t.scrollIntoView(); }
    chip(); }).observe(document.body,{attributes:true,attributeFilter:['class']});
  window.addEventListener('scroll',chipTick,{passive:true}); window.addEventListener('resize',chipSize,{passive:true}); window.addEventListener('load',function(){ ready(); chip(); });
  ready(); chip();
})();
</script>
<?php endif; ?>
<!-- DHB:END -->
