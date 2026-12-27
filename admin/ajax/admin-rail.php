<?php
/**
 * My Admin Rail — each admin arranges the rail their way (order + hidden), per site.
 *   GET            → {"ok":true,"layout":{…}|null}
 *   POST {action:"save", layout:{…}}   (X-CSRF-Token = the rail's session token)
 *   POST {action:"reset"}              → back to the standard rail
 * Stored at admin/data/admin_rail/<user id>.json. It only ever HIDES or REORDERS what the person can already see;
 * permissions are decided server-side when the rail is built, never here.
 */
declare(strict_types=1);
require_once __DIR__ . '/../config/site_config.php';
require_once SITE_ROOT . '/admin/modules/UserManager/guard.php';
header('Content-Type: application/json');
header('Cache-Control: no-store');
function ar_out(array $a, int $code = 200): void { http_response_code($code); echo json_encode($a, JSON_UNESCAPED_SLASHES); exit; }

if (session_status() !== PHP_SESSION_ACTIVE) @session_start();
if (!guard_is_authenticated()) ar_out(['ok' => false, 'error' => 'Sign in first.'], 401);
$u = guard_user() ?? [];
$uid = preg_replace('/[^A-Za-z0-9_\-]/', '', (string) ($u['uid'] ?? ''));
if ($uid === '') ar_out(['ok' => false, 'error' => 'No user.'], 401);
$file = SITE_ROOT . '/admin/data/admin_rail/' . $uid . '.json';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
    $j = json_decode((string) @file_get_contents($file), true);
    ar_out(['ok' => true, 'layout' => is_array($j) ? $j : null]);
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') ar_out(['ok' => false, 'error' => 'Use POST.'], 405);
$tok = (string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
if ($tok === '' || !hash_equals((string) ($_SESSION['am_rail_csrf'] ?? ''), $tok)) ar_out(['ok' => false, 'error' => 'This page expired. Reload it.'], 403);
$in = json_decode((string) file_get_contents('php://input'), true) ?: [];

if (($in['action'] ?? '') === 'reset') {
    if (is_file($file)) @rename($file, $file . '.prev');
    ar_out(['ok' => true]);
}
if (($in['action'] ?? '') !== 'save' || !is_array($in['layout'] ?? null)) ar_out(['ok' => false, 'error' => 'Nothing to save.'], 400);

$keys = function ($v, int $max = 300): array {   // a list of short, plain identifiers (row keys / section ids)
    $out = [];
    foreach (is_array($v) ? $v : [] as $x) {
        $x = (string) $x;
        if ($x === '' || strlen($x) > 160 || preg_match('/[\x00-\x1f<>"]/', $x)) continue;
        $out[] = $x;
        if (count($out) >= $max) break;
    }
    return array_values(array_unique($out));
};
$L = $in['layout'];
$items = [];
foreach (array_slice(is_array($L['items'] ?? null) ? $L['items'] : [], 0, 60, true) as $sec => $list) {
    $sec = (string) $sec;
    if ($sec === '' || strlen($sec) > 80 || preg_match('/[^A-Za-z0-9_\-]/', $sec)) continue;
    $items[$sec] = $keys($list);
}
$clean = ['v' => 1, 'top' => $keys($L['top'] ?? []), 'sections' => $keys($L['sections'] ?? [], 80), 'items' => $items,
          'hidden' => ['rows' => $keys($L['hidden']['rows'] ?? []), 'sections' => $keys($L['hidden']['sections'] ?? [], 80)],
          'saved' => gmdate('c')];
@mkdir(dirname($file), 0775, true);
$tmp = $file . '.tmp-' . getmypid();
if (@file_put_contents($tmp, json_encode($clean, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n", LOCK_EX) === false || !@rename($tmp, $file)) {
    @unlink($tmp); ar_out(['ok' => false, 'error' => 'Could not save.'], 500);
}
@chmod($file, 0664);
ar_out(['ok' => true, 'saved' => $clean['saved']]);
