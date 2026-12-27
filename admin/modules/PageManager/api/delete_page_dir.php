<?php
/**
 * AJAX: Delete a page directory
 * @path   /admin/ajax/delete_page_dir.php
 * @return JSON { ok: bool, slug?: string, removed?: int, path?: string, error?: string }
 */

declare(strict_types=1);

// Hard guard: JSON output only
header('Content-Type: application/json; charset=UTF-8');

// Optional: suppress notices to avoid "headers already sent"
@ini_set('display_errors', '0');

// SITE_ROOT resolution (adjust if your admin lives elsewhere)
if (!defined('SITE_ROOT')) {
  define('SITE_ROOT', realpath(dirname(__DIR__, 4)) ?: dirname(__DIR__, 4));
}

// Where pages live
define('PAGES_ROOT', SITE_ROOT . '/admin/data/pages');

// Basic helper: JSON out + exit
function jexit(array $o){ echo json_encode($o, JSON_UNESCAPED_SLASHES); exit; }

// Signed-in admin users only (loading the guard also runs the shared cross-site gate).
require_once SITE_ROOT . '/admin/modules/_runtime/guard.php';
if (!guard_is_authenticated()) {
  http_response_code(401);
  jexit(['ok'=>false, 'error'=>'Sign in first.']);
}

// Require POST
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
  jexit(['ok'=>false, 'error'=>'Invalid method']);
}

// Pull slug
$slug = isset($_POST['slug']) ? (string)$_POST['slug'] : '';

// Validate slug: only a-z 0-9 _ - (mirrors your slug sanitizer)
if ($slug === '' || !preg_match('/^[a-z0-9_\-]+$/i', $slug)) {
  jexit(['ok'=>false, 'error'=>'Bad slug']);
}

// For safety: do not allow deletion of certain “core” slugs
$PROTECT = ['home', 'index', 'default'];
if (in_array(strtolower($slug), $PROTECT, true)) {
  jexit(['ok'=>false, 'error'=>'Protected page']);
}

$dir = PAGES_ROOT . '/' . $slug;

// Must exist and be a directory
clearstatcache(true, $dir);
if (!is_dir($dir)) {
  jexit(['ok'=>false, 'error'=>'Page folder not found', 'slug'=>$slug, 'path'=>$dir]);
}

// Pre-flight: check if we can actually write to the parent directory
if (!is_writable(dirname($dir)) || !is_writable($dir)) {
  jexit(['ok'=>false, 'error'=>'Permission denied — page directory is not writable', 'slug'=>$slug]);
}

// Move to trash instead of hard-deleting (shared with PageManager.php: includes/page_trash.php). This endpoint has never
// touched the menu, so it keeps that; the record still notes the menu item so Trash > Restore can offer it back.
require_once dirname(__DIR__) . '/includes/page_trash.php';
$r = pmt_trash_page($slug, ['unlink_menu' => false]);
if ($r['ok']) {
  jexit(['ok'=>true, 'slug'=>$slug, 'moved_to'=>$r['moved_to']]);
} else {
  jexit(['ok'=>false, 'error'=>'Delete failed: ' . $r['error'], 'slug'=>$slug]);
}
