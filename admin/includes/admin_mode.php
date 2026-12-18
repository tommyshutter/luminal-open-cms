<?php
/**
 * @file admin/includes/admin_mode.php
 * the ADMIN PANEL's own Dark / Light, one choice per person.
 *
 *  - Store: admin/data/AdminThemes/mode.json  {"v":1,"users":{"<user_id>":"light"}}  (module DATA dir, never a module dir).
 *    Its own file, not AdminThemes/prefs.json: that file's loader drops unknown keys and set_display rewrites a whole user entry.
 *  - 'dark' is the default and is what the admin always was: a person who never chose gets the page exactly as before (no
 *    attribute, no CSS). The admin never followed prefers-color-scheme, so there is no "Match device" here.
 *  - Light is DRAWN NATIVELY: admin/css/admin-light.css, every rule scoped to html[data-admin-mode="light"], a Light token set
 *    (--al-*) plus per-module overrides generated from the dark stylesheets (tools/mk_light.py in the build dir). The old page-wide filter
 *    (invert + hue-rotate, ) is gone: it could not draw a primary red or yellow. The sheet is inert without the attribute.
 *  - Applied server-side: admin_header.php prints <html data-admin-mode="light">; pages with their own <head> that include the
 *    AdminThemes hook (Dashboard) get the same attribute from a pre-paint script in <head>. No flash either way.
 *  - Saved from My Account (admin/modules/UserManager/my-account.php): POST only, a session CSRF token, own user only.
 */
if (!defined('SITE_ROOT')) {
    define('SITE_ROOT', realpath(__DIR__ . '/../..') ?: dirname(__DIR__, 2));
}

if (!function_exists('am_mode_get')) {

if (!defined('AM_MODES')) define('AM_MODES', ['dark', 'light']);   // the FIRST is the default

function am_mode_file(): string { return SITE_ROOT . '/admin/data/AdminThemes/mode.json'; }

/** The signed-in admin user's id ('' when nobody is signed in). */
function am_mode_uid(): string {
    $id = (string)($_SESSION['user_id'] ?? '');
    return preg_match('/^[A-Za-z0-9_.:@-]{1,128}$/', $id) ? $id : '';
}

/** This person's admin mode ('dark' when unset, unknown or unreadable). Never writes. */
function am_mode_get(?string $uid = null): string {
    $uid = $uid ?? am_mode_uid();
    if ($uid === '') return AM_MODES[0];
    $j = json_decode((string)@file_get_contents(am_mode_file()), true);
    $v = is_array($j) && is_array($j['users'] ?? null) ? ($j['users'][$uid] ?? null) : null;
    return is_string($v) && in_array($v, AM_MODES, true) ? $v : AM_MODES[0];
}

/** Save the signed-in person's admin mode (atomic, under a lock). Dark = the entry is removed (back to the default). */
function am_mode_set(string $mode): array {
    $uid = am_mode_uid();
    if ($uid === '') return ['ok' => false, 'error' => 'You are not signed in.'];
    if (!in_array($mode, AM_MODES, true)) return ['ok' => false, 'error' => 'Could not save that.'];
    $f = am_mode_file(); $d = dirname($f);
    if (!is_dir($d) && !@mkdir($d, 0775, true) && !is_dir($d)) return ['ok' => false, 'error' => 'The server could not save that.'];
    $lock = @fopen($d . '/.mode.lock', 'c');
    if ($lock) flock($lock, LOCK_EX);
    $j = json_decode((string)@file_get_contents($f), true);
    $users = is_array($j) && is_array($j['users'] ?? null) ? $j['users'] : [];
    if ($mode === AM_MODES[0]) unset($users[$uid]); else $users[$uid] = $mode;
    $tmp = $d . '/.mode.json.tmp';
    $ok = @file_put_contents($tmp, json_encode(['v' => 1, 'users' => (object)$users, 'updated_at' => date('c')], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)) !== false
          && @rename($tmp, $f);
    if ($lock) { flock($lock, LOCK_UN); fclose($lock); }
    return $ok ? ['ok' => true, 'mode' => $mode] : ['ok' => false, 'error' => 'The server could not save that.'];
}

/** The CSRF token for the My Account form. */
function am_mode_token(): string {
    if (empty($_SESSION['admin_mode_csrf'])) $_SESSION['admin_mode_csrf'] = bin2hex(random_bytes(16));
    return (string)$_SESSION['admin_mode_csrf'];
}

/** The attribute for <html> (nothing for the default). */
function am_mode_html_attr(): string {
    return am_mode_get() === 'light' ? ' data-admin-mode="light"' : '';
}

/** the Light stylesheet's address, cache-busted by its own mtime. */
function am_mode_css_href(): string {
    $f = SITE_ROOT . '/admin/css/admin-light.css';
    return '/admin/css/admin-light.css?v=' . ((int)@filemtime($f) ?: 1);
}

/** The light look: ONE <link> to admin-light.css (native Light; every rule is keyed on the attribute). Light pages print it in <head>
 *  (am_mode_head). A DARK page prints nothing at all: the Dark / Light switches add the link themselves the moment someone goes Light
 *  (am_mode_media_js()), so a dark page is byte-for-byte what it was. Printed once per page. */
function am_mode_css(): string {
    if (!empty($GLOBALS['__am_css_done'])) return '';   // once per page
    $GLOBALS['__am_css_done'] = true;
    return am_mode_get() === 'light' ? '<link rel="stylesheet" id="admin-light-css" href="' . htmlspecialchars(am_mode_css_href(), ENT_QUOTES) . '">' : '';
}

/** JS (statements) every switch runs after it flips the attribute, live and with no reload: Light = the sheet is there and on; Dark = off. */
function am_mode_media_js(): string {
    return "var __l=document.getElementById('admin-light-css'),__on=document.documentElement.getAttribute('data-admin-mode')==='light';"
        . "if(__on&&!__l){__l=document.createElement('link');__l.rel='stylesheet';__l.id='admin-light-css';__l.href=" . json_encode(am_mode_css_href(), JSON_UNESCAPED_SLASHES) . ";document.head.appendChild(__l);}"
        . "if(__l)__l.media=__on?'all':'not all';";
}

/** For a page that lives INSIDE an admin page's <iframe> (Insert Explorer, ...): same attribute, same sheet, and it follows the parent's switch
 *  live (same origin). Call it in <head>. Dark: nothing is printed but the small script that waits for the parent to switch. */
function am_mode_frame_head(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    $on = am_mode_get() === 'light';
    $GLOBALS['__am_css_done'] = true;
    if ($on) echo '<script>document.documentElement.setAttribute("data-admin-mode","light");</script>', "\n", '<link rel="stylesheet" id="admin-light-css" href="', htmlspecialchars(am_mode_css_href(), ENT_QUOTES), '">', "\n";
    echo '<script>(function(){try{var P=window.parent;if(!P||P===window)return;var a=P.document.documentElement,r=document.documentElement;'
       . 'function s(){if(a.getAttribute("data-admin-mode")==="light")r.setAttribute("data-admin-mode","light");else r.removeAttribute("data-admin-mode");' . am_mode_media_js() . '}'
       . 'if((a.getAttribute("data-admin-mode")==="light")!==(r.getAttribute("data-admin-mode")==="light"))s();'
       . 'new P.MutationObserver(s).observe(a,{attributes:true,attributeFilter:["data-admin-mode"]});}catch(e){}})();</script>', "\n";
}

/** Everything the <head> needs, printed once per page (admin_header.php and the AdminThemes hook both call it). */
function am_mode_head(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    if (am_mode_get() !== 'light') return;   // the default: nothing at all, the page as before
    echo '<script>document.documentElement.setAttribute("data-admin-mode","light");</script>', am_mode_css(), "\n";
}

/** The save, for a page that shows am_mode_card(): call it BEFORE the page prints anything. POST act=admin_mode only.
 *  With ajax=1 it answers JSON; without JavaScript it saves and goes back to the same page (303), where the card says the result. */
function am_mode_post(): void {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || ($_POST['act'] ?? '') !== 'admin_mode') return;
    $res = hash_equals(am_mode_token(), (string)($_POST['token'] ?? ''))
        ? am_mode_set((string)($_POST['mode'] ?? ''))
        : ['ok' => false, 'error' => 'This page had gone stale. Please reload it and try again.'];
    if (!empty($_POST['ajax'])) {
        http_response_code($res['ok'] ? 200 : 400);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode($res, JSON_UNESCAPED_SLASHES);
        exit;
    }
    $_SESSION['admin_mode_msg'] = $res['ok'] ? ['good', 'Saved.'] : ['bad', (string)$res['error']];
    $self = (string)parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
    header('Location: ' . (preg_match('#^/admin/[A-Za-z0-9_./-]+\.php$#', $self) ? $self : '/admin/modules/UserManager/my-account.php') . '#admin-mode', true, 303);
    exit;
}

/** The "Admin Panel theme" card: Dark / Light. A tick saves at once ("Saving…", then the answer, on the option ticked);
 *  without JavaScript the Save button posts the form. The light CSS is printed with it, so the page switches without a reload. */
function am_mode_card(): void {
    if (am_mode_uid() === '') return;
    $cur = am_mode_get();
    $msg = $_SESSION['admin_mode_msg'] ?? null; unset($_SESSION['admin_mode_msg']);
    $h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    $opts = ['dark' => ['Dark', 'The Admin Panel as it has always looked'], 'light' => ['Light', 'Light pages, dark text']];
    ?>
<?= am_mode_css() ?>
<style>
  #admin-mode{ background:rgba(255,255,255,.06); border:1px solid rgba(255,255,255,.12); border-radius:14px; padding:20px 22px; margin:0 auto 20px; max-width:640px; box-sizing:border-box; color:#e0e0e0; }
  #admin-mode fieldset{ border:0; margin:0; padding:0; min-width:0; }
  #admin-mode legend{ font-size:1.1rem; font-weight:600; color:#fff; padding:0; margin:0 0 4px; }
  #admin-mode .am-sub{ margin:0 0 14px; color:rgba(255,255,255,.65); font-size:.85rem; line-height:1.5; }
  #admin-mode .am-opts{ display:flex; flex-wrap:wrap; gap:10px; }
  #admin-mode .am-o{ position:relative; flex:1 1 200px; min-width:0; display:flex; align-items:center; gap:12px; padding:12px 14px; border:1px solid rgba(255,255,255,.18); border-radius:10px; cursor:pointer; }
  #admin-mode .am-o:hover{ border-color:rgba(120,170,255,.7); }
  #admin-mode .am-o:has(input:checked){ border-color:#78aaff; box-shadow:0 0 0 1px #78aaff; background:rgba(120,170,255,.10); }
  #admin-mode .am-o:has(input:focus-visible){ outline:2px solid #78aaff; outline-offset:2px; }
  #admin-mode .am-o input{ margin:0; accent-color:#78aaff; width:18px; height:18px; flex:none; }
  #admin-mode .am-t{ display:flex; flex-direction:column; min-width:0; } #admin-mode .am-t b{ color:#fff; font-weight:600; } #admin-mode .am-t small{ color:rgba(255,255,255,.6); font-size:.78rem; }
  #admin-mode .am-sw{ flex:none; width:40px; height:28px; border-radius:6px; overflow:hidden; display:grid; grid-template-columns:9px 1fr; border:1px solid rgba(255,255,255,.3); }
  #admin-mode .am-sw::before{ content:""; } #admin-mode .am-sw.d{ background:#121218; } #admin-mode .am-sw.d::before{ background:#2e4fd6; }
  #admin-mode .am-sw.l{ background:#ededf0; } #admin-mode .am-sw.l::before{ background:#c3cff7; }
  #admin-mode .am-st{ margin-left:auto; font-size:.8rem; font-weight:600; white-space:nowrap; }
  #admin-mode .am-st.busy{ color:rgba(255,255,255,.7); } #admin-mode .am-st.good{ color:#5ee39a; } #admin-mode .am-st.bad{ color:#ff9d94; white-space:normal; }
  #admin-mode .am-row{ display:flex; flex-wrap:wrap; align-items:center; gap:10px; margin-top:12px; }
  #admin-mode .am-save[hidden], #admin-mode .am-row[hidden]{ display:none; }
  #admin-mode .am-save{ background:rgba(120,170,255,.22); border:1px solid rgba(120,170,255,.5); color:#eaf1ff; padding:8px 18px; border-radius:8px; font:inherit; font-size:.9rem; cursor:pointer; }
  #admin-mode .am-msg.good{ color:#5ee39a; font-weight:600; } #admin-mode .am-msg.bad{ color:#ff9d94; font-weight:600; }
</style>
<form id="admin-mode" method="post" action="#admin-mode">
  <input type="hidden" name="token" value="<?= $h(am_mode_token()) ?>">
  <input type="hidden" name="act" value="admin_mode">
  <fieldset>
    <legend>Admin Panel theme</legend>
    <p class="am-sub">Saved to your account, for every device.</p>
    <div class="am-opts">
      <?php foreach ($opts as $v => [$label, $sub]): ?>
      <label class="am-o"><input type="radio" name="mode" value="<?= $v ?>"<?= $cur === $v ? ' checked' : '' ?>><span class="am-sw <?= $v[0] ?>" aria-hidden="true"></span><span class="am-t"><b><?= $h($label) ?></b><small><?= $h($sub) ?></small></span><span class="am-st" aria-live="polite"></span></label>
      <?php endforeach; ?>
    </div>
  </fieldset>
  <div class="am-row"><button type="submit" class="am-save">Save</button><?php if (is_array($msg)): ?><span class="am-msg <?= $h($msg[0]) ?>" role="status"><?= $h($msg[1]) ?></span><?php endif; ?></div>
</form>
<script>(function () {   /* a tick saves at once — no pop-ups; the answer shows on the option ticked */
  var f = document.getElementById('admin-mode'); if (!f || !window.fetch) return;
  var sv = f.querySelector('.am-save'); if (sv) { sv.hidden = true; if (!f.querySelector('.am-msg')) sv.parentNode.hidden = true; }
  var root = document.documentElement, cur = (f.querySelector('input[name="mode"]:checked') || {}).value || 'dark', busy = false;
  function radios(off) { f.querySelectorAll('input[name="mode"]').forEach(function (x) { x.disabled = off; }); }
  function st(inp, cls, txt) { f.querySelectorAll('.am-st').forEach(function (x) { x.className = 'am-st'; x.textContent = ''; }); var x = inp.parentNode.querySelector('.am-st'); if (x) { x.className = 'am-st ' + cls; x.textContent = txt; } }
  f.addEventListener('submit', function (e) { e.preventDefault(); });
  f.addEventListener('change', function (e) {
    var inp = e.target; if (!inp || inp.name !== 'mode' || busy) return;
    var was = cur, m = inp.value, fd = new FormData(f); busy = true; fd.set('mode', m); fd.set('ajax', '1');
    radios(true); st(inp, 'busy', 'Saving…');
    fetch(location.pathname, { method: 'POST', body: fd, credentials: 'same-origin' })
      .then(function (r) { return r.json().catch(function () { return { ok: false }; }); })
      .then(function (j) { return j && j.ok ? '' : (j && j.error) || 'The server could not save that.'; })
      .catch(function () { return 'Could not reach the server. Check the connection and try again.'; })
      .then(function (err) {
        busy = false; radios(false);
        if (err) { var r = f.querySelector('input[name="mode"][value="' + was + '"]'); if (r) r.checked = true; st(inp, 'bad', 'Not saved: ' + err); return; }
        cur = m; if (m === 'light') root.setAttribute('data-admin-mode', 'light'); else root.removeAttribute('data-admin-mode');
        <?= am_mode_media_js() ?>
        st(inp, 'good', 'Saved');
      });
  });
})();</script>
<?php
}

}
