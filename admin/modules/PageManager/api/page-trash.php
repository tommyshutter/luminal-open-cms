<?php
/**
 * Page Manager: Trash API (list, preview, check an address, restore, undo, delete for good)
 *
 * @path   /admin/modules/PageManager/api/page-trash.php
 * @return JSON { ok: bool, ... }
 *
 * Sign-in:  same as api/delete_page_dir.php (the shared guard; a client account never passes).
 * Cross-site: this file sits in an /api/ folder, so the shared gate in admin/includes/csrf_gate.php already refuses a
 *           cross-site or origin-less request made with an admin session, before any line below runs.
 * Writes:   POST only.
 * Roles:    list, preview, check, restore, delete for good: admin and above (module.json: only admins hold "delete").
 *           undo: an admin, or the very person whose delete put the page in the Trash (nobody gains a power they did not have).
 */
declare(strict_types=1);

header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
@ini_set('display_errors', '0');

if (!defined('SITE_ROOT')) {
    define('SITE_ROOT', realpath(dirname(__DIR__, 4)) ?: dirname(__DIR__, 4));
}
require_once SITE_ROOT . '/admin/modules/_runtime/guard.php';
function pmta_out(array $o, int $code = 200): void { http_response_code($code); echo json_encode($o, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE); exit; }

if (!guard_is_authenticated()) pmta_out(['ok' => false, 'error' => 'Sign in first.'], 401);
if (function_exists('hasPermission') && !hasPermission('PageManager')) pmta_out(['ok' => false, 'error' => 'Your account does not have Page Manager.'], 403);
require_once dirname(__DIR__) . '/includes/page_trash.php';

$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$action = (string)($_POST['action'] ?? $_GET['action'] ?? '');
$READ  = ['list', 'preview', 'check'];
$WRITE = ['restore', 'undo', 'purge'];
if (!in_array($action, array_merge($READ, $WRITE), true)) pmta_out(['ok' => false, 'error' => 'Unknown action.'], 400);
if (in_array($action, $WRITE, true) && $method !== 'POST') { header('Allow: POST'); pmta_out(['ok' => false, 'error' => 'This must be sent as a POST.'], 405); }

$isAdmin = pmt_is_admin();
$folder = (string)($_POST['folder'] ?? $_GET['folder'] ?? '');

if ($action === 'undo') {
    $dir = pmt_folder_path($folder);
    if ($dir === null) pmta_out(['ok' => false, 'error' => 'That page is not in the Trash any more (it may already be back).'], 404);
    $meta = pmt_read_meta($dir);
    $me = (string)($_SESSION['user_id'] ?? '');
    if (!$isAdmin && !($meta && $me !== '' && (string)($meta['by']['uid'] ?? '') === $me)) pmta_out(['ok' => false, 'error' => 'Only an admin, or the person who deleted this page, can undo it.'], 403);
    $r = pmt_restore($folder, ['slug' => null, 'menu' => true]);   // exactly the old address, and the menu as it was
    pmta_out($r, $r['ok'] ? 200 : (($r['code'] ?? '') === 'taken' ? 409 : 400));
}

// Everything else is for admins.
if (!$isAdmin) pmta_out(['ok' => false, 'error' => 'Only an admin can use the Trash.'], 403);

switch ($action) {
    case 'list':
        $rows = pmt_list();
        pmta_out(['ok' => true, 'items' => $rows, 'count' => count($rows), 'can_purge' => true, 'home' => pmt_home_slug(), 'zone' => pmt_site_tz()->getName()]);

    case 'check':
        $s = (string)($_POST['slug'] ?? $_GET['slug'] ?? '');
        if (!pmt_slug_ok($s)) pmta_out(['ok' => true, 'valid' => false, 'taken' => false, 'message' => 'Use letters, numbers, hyphens and underscores only (not "pages_trash").']);
        $t = pmt_taken($s);
        pmta_out(['ok' => true, 'valid' => true, 'taken' => $t, 'message' => $t ? 'A page already uses /' . $s . '.' : '/' . $s . ' is free.']);

    case 'preview':
        $p = pmt_preview_doc($folder);
        if ($p === null) pmta_out(['ok' => false, 'error' => 'That page is not in the Trash.'], 404);
        pmta_out(['ok' => true] + $p);

    case 'restore':
        $slug = isset($_POST['slug']) && (string)$_POST['slug'] !== '' ? (string)$_POST['slug'] : null;
        $menu = in_array((string)($_POST['menu'] ?? ''), ['1', 'true', 'on', 'yes'], true);
        $r = pmt_restore($folder, ['slug' => $slug, 'menu' => $menu]);
        pmta_out($r, $r['ok'] ? 200 : (($r['code'] ?? '') === 'taken' ? 409 : 400));

    case 'purge':
        if ((string)($_POST['confirm'] ?? '') !== '1') pmta_out(['ok' => false, 'error' => 'Deleting for good needs the second press to confirm.'], 400);
        $r = pmt_purge($folder);
        pmta_out($r, $r['ok'] ? 200 : 404);
}
