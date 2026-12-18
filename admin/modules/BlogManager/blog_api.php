<?php
/**
 * Luminal CMS — BlogManager 2.0 admin API
 * @file /admin/modules/BlogManager/blog_api.php
 *
 * Developed for & licensed to Brightborn Group for Luminal CMS by Tim Morgan & Morphient AI
 *
 * Signed-in staff and admins only. Every change is a POST from this site's own admin page (Origin/Referer is
 * this host) carrying the X-CSRF-Token printed into BlogManager.php; GET only reads. The actions live in
 * lib/api_actions.php. The 1.0 api.php (BlogManager 1.0 article files) stays beside this for one release.
 */
declare(strict_types=1);

if (!defined('SITE_ROOT')) define('SITE_ROOT', realpath(__DIR__ . '/../../..') ?: dirname(__DIR__, 3));

require_once SITE_ROOT . '/admin/config/site_config.php';
require_once SITE_ROOT . '/admin/modules/UserManager/guard.php';
guard_require_auth();
require_once __DIR__ . '/lib/api_actions.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
if (session_status() !== PHP_SESSION_ACTIVE) @session_start();

function bm_api_out(array $data, int $code = 200): never
{
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

$isPost = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
$action = (string) ($_GET['action'] ?? '');
$in = $_GET;
if ($isPost) {
    $origin = (string) ($_SERVER['HTTP_ORIGIN'] ?? $_SERVER['HTTP_REFERER'] ?? '');
    $oh = strtolower((string) parse_url($origin, PHP_URL_HOST));
    $me = strtolower((string) preg_replace('/:\d+$/', '', (string) ($_SERVER['HTTP_HOST'] ?? '')));
    if ($origin === '' || $oh !== $me) bm_api_out(['ok' => false, 'error' => 'Cross-site request refused.'], 403);
    $tok = (string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if ($tok === '' || !hash_equals((string) ($_SESSION['bm2_csrf'] ?? ''), $tok)) bm_api_out(['ok' => false, 'error' => 'Your session expired. Reload the page.'], 403);
    $ct = (string) ($_SERVER['CONTENT_TYPE'] ?? '');
    if (str_starts_with($ct, 'multipart/')) $in = $_POST;
    else { $in = json_decode((string) file_get_contents('php://input'), true); if (!is_array($in)) $in = []; }
    $action = (string) ($in['action'] ?? $action);
}
session_write_close();   // long imports must not hold the session lock

/* admin (and superadmin) = everything; staff = posts, series, authors, images. A role this site's
   auth-config does not know never passes (hasRole fails closed). */
$role = (function_exists('hasRole') && hasRole('admin')) ? 'admin' : ((function_exists('hasRole') && hasRole('staff')) ? 'staff' : '');
if ($role === '') bm_api_out(['ok' => false, 'error' => 'forbidden'], 403);

try {
    $res = bm_api_dispatch($action, $in, $isPost, $role, $_FILES);
    if (isset($res['__download'])) {   // export: a file, not JSON
        header('Content-Type: ' . $res['__download']['type']);
        header('Content-Disposition: attachment; filename="' . preg_replace('/[^A-Za-z0-9._-]/', '_', $res['__download']['name']) . '"');
        header('Content-Length: ' . filesize($res['__download']['path']));
        readfile($res['__download']['path']);
        @unlink($res['__download']['path']);
        exit;
    }
    bm_api_out($res);
} catch (BmApiError $e) {
    bm_api_out(['ok' => false, 'error' => $e->getMessage()], $e->getCode() >= 400 ? $e->getCode() : 400);
} catch (\Throwable $e) {
    error_log('[BlogManager api ' . $action . '] ' . $e->getMessage());
    bm_api_out(['ok' => false, 'error' => 'Something went wrong. Nothing was changed by the failed step.'], 500);
}
