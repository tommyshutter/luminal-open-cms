<?php
/**
 * @file admin/includes/admin_zoom.php
 * the Admin Panel's Zoom slider. One choice per admin person.
 *  - Store: admin/data/AdminThemes/zoom.json  {"v":1,"users":{"<user_id>":85}}  (module DATA dir, never a module dir; its own file like mode.json).
 *    100 = the default = the entry is removed. Allowed: 50..120 in steps of 5.
 *  - Applied only on touch or narrow screens: body{zoom:N; --cpz:N} inside @media (pointer:coarse),(max-width:1024px). Page lengths in vh/vw
 *    are written calc(Nvh / var(--cpz, 1)) so full-height panels still fill the screen.
 *  - Saved by admin/ajax/admin-zoom.php (POST, the session token am_mode_token(), own user only; /admin/ajax/ is also covered by csrf_gate.php).
 */
if (!defined('SITE_ROOT')) {
    define('SITE_ROOT', realpath(__DIR__ . '/../..') ?: dirname(__DIR__, 2));
}
if (!function_exists('am_zoom_get')) {

function am_zoom_file(): string { return SITE_ROOT . '/admin/data/AdminThemes/zoom.json'; }

function am_zoom_uid(): string {
    $id = (string)($_SESSION['user_id'] ?? '');
    return preg_match('/^[A-Za-z0-9_.:@-]{1,128}$/', $id) ? $id : '';
}

function am_zoom_valid($n): bool { return is_numeric($n) && (int)$n == $n && $n >= 50 && $n <= 120 && $n % 5 === 0; }

/** This person's zoom percent (100 when unset or unreadable). Never writes. */
function am_zoom_get(?string $uid = null): int {
    $uid = $uid ?? am_zoom_uid();
    if ($uid === '') return 100;
    $j = json_decode((string)@file_get_contents(am_zoom_file()), true);
    $v = is_array($j) && is_array($j['users'] ?? null) ? ($j['users'][$uid] ?? null) : null;
    return am_zoom_valid($v) ? (int)$v : 100;
}

/** Save the signed-in person's zoom (atomic, under a lock). 100 removes the entry. */
function am_zoom_set($n): array {
    $uid = am_zoom_uid();
    if ($uid === '') return ['ok' => false, 'error' => 'You are not signed in.'];
    if (!am_zoom_valid($n)) return ['ok' => false, 'error' => 'Could not save that.'];
    $n = (int)$n;
    $f = am_zoom_file(); $d = dirname($f);
    if (!is_dir($d) && !@mkdir($d, 0775, true) && !is_dir($d)) return ['ok' => false, 'error' => 'The server could not save that.'];
    $lock = @fopen($d . '/.zoom.lock', 'c');
    if ($lock) flock($lock, LOCK_EX);
    $j = json_decode((string)@file_get_contents($f), true);
    $users = is_array($j) && is_array($j['users'] ?? null) ? $j['users'] : [];
    if ($n === 100) unset($users[$uid]); else $users[$uid] = $n;
    $tmp = $d . '/.zoom.json.tmp';
    $ok = @file_put_contents($tmp, json_encode(['v' => 1, 'users' => (object)$users, 'updated_at' => date('c')], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)) !== false
          && @rename($tmp, $f);
    if ($lock) { flock($lock, LOCK_UN); fclose($lock); }
    return $ok ? ['ok' => true, 'zoom' => $n] : ['ok' => false, 'error' => 'The server could not save that.'];
}

/** The <style id="cp-zoom-css"> for this person (empty rule at 100). Printed once per page. */
function am_zoom_css(?int $n = null): string {
    $n = $n ?? am_zoom_get();
    $r = '';
    if ($n >= 50 && $n <= 120 && $n !== 100) {
        $z = rtrim(rtrim(number_format($n / 100, 2, '.', ''), '0'), '.');
        // Zoom MULTIPLIES the person's text size (--admin-fscale, the A-/A+ widget); before, it replaced it on iPads.
        $r = '@media (pointer:coarse),(max-width:1024px){body{zoom:' . $z . ';zoom:calc(' . $z . ' * var(--admin-fscale, 1));--cpz:' . $z . '}}';
    }
    return '<style id="cp-zoom-css">' . $r . '</style>';
}

/** Print the zoom style once per page (admin_menu.php calls it; admin_header.php may also call it from <head> to avoid a flash). */
function am_zoom_head(): void {
    if (!empty($GLOBALS['__am_zoom_done'])) return;
    if (am_zoom_uid() === '') return;   /* no session yet: leave it for admin_menu.php to print */
    $GLOBALS['__am_zoom_done'] = true;
    echo am_zoom_css(), "\n";
}

}
