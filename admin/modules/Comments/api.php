<?php
/**
 * Luminal CMS — Comments: admin API
 * @file /admin/modules/Comments/api.php
 *
 * Signed-in staff and admins. A thin wrapper (auth, role, same-origin + CSRF, JSON out); the work is cmt_api() below,
 * which the tests call directly. The comment queue itself (list / approve / delete / ban) is BlogManager's blog_api.php
 * (one queue for the whole site); this API holds what is the module's own:
 *   GET  get                                     settings + moderation mode + mail readiness + registered threads
 *   POST save_config   {…}                       admin only: the module's switches (+ comment_moderation, kept by the blog)
 *   POST thread_state  {key, state}              staff + admin: open | closed | off for one [[comments]] thread
 * POSTs: JSON body, Origin = this host, X-CSRF-Token = $_SESSION['bm2_csrf'] (the token the Comments page prints).
 *
 * Developed for & licensed to Brightborn Group for Luminal CMS by Tim Morgan & Morphient AI
 */
declare(strict_types=1);

if (!defined('SITE_ROOT')) define('SITE_ROOT', realpath(__DIR__ . '/../../..') ?: dirname(__DIR__, 3));

if (!function_exists('cmt_api')) {
    /** [http code, body]. $role: admin | staff. $csrfOk: the caller checked Origin + token. */
    function cmt_api(string $method, string $action, array $in, string $role, bool $csrfOk): array
    {
        require_once __DIR__ . '/lib/comments_lib.php';
        $engine = cmt_engine();
        if ($method === 'GET') {
            if ($action !== 'get') return [400, ['ok' => false, 'error' => 'Unknown request.']];
            $bm = $engine && function_exists('bmr_config') ? bmr_config() : [];
            $mail = 'none';
            if ($engine && function_exists('bmr_nl_ready') && bmr_nl_ready()) $mail = 'newsletter';
            elseif (is_file(SITE_ROOT . '/admin/includes/mail.php')) $mail = 'site';
            return [200, ['ok' => true, 'config' => cmt_config(), 'engine' => $engine, 'moderation' => (string) ($bm['comment_moderation'] ?? 'first'),
                          'owner_fallback' => cmt_owner_address(), 'mail' => $mail, 'threads' => $engine ? cmt_threads() : [],
                          'pending' => $engine && function_exists('bmc_pending_count') ? bmc_pending_count() : 0, 'role' => $role]];
        }
        if ($method !== 'POST') return [405, ['ok' => false, 'error' => 'Method not allowed.']];
        if (!$csrfOk) return [403, ['ok' => false, 'error' => 'Your session expired. Reload the page.']];
        if ($action === 'save_config') {
            if ($role !== 'admin') return [403, ['ok' => false, 'error' => 'Only an admin can change the settings.']];
            if (array_key_exists('owner_email', $in)) {
                $e = strtolower(trim((string) $in['owner_email']));
                if ($e !== '' && (!filter_var($e, FILTER_VALIDATE_EMAIL) || preg_match('/[\r\n<>"]/', $e))) return [400, ['ok' => false, 'error' => 'The owner address does not look right.']];
            }
            if (array_key_exists('comment_moderation', $in)) {
                $m = (string) $in['comment_moderation'];
                if (!in_array($m, ['first', 'all', 'none'], true)) return [400, ['ok' => false, 'error' => 'Pick one of the listed moderation choices.']];
                if (!$engine || !function_exists('sb_get_config') || !sb_save_config(array_merge(sb_get_config(), ['comment_moderation' => $m]))) return [500, ['ok' => false, 'error' => 'The moderation choice could not be saved.']];
            }
            $c = cmt_save_config($in);
            if ($c === null) return [500, ['ok' => false, 'error' => 'It could not be saved. Nothing changed.']];
            return [200, ['ok' => true, 'config' => $c, 'owner_fallback' => cmt_owner_address()]];
        }
        if ($action === 'thread_state') {
            $k = (string) ($in['key'] ?? '');
            if (!str_starts_with($k, 'cm--') || !cmt_set_thread_state($k, (string) ($in['state'] ?? ''))) return [404, ['ok' => false, 'error' => 'That thread is not there any more.']];
            return [200, ['ok' => true, 'threads' => cmt_threads()]];
        }
        return [400, ['ok' => false, 'error' => 'Unknown request.']];
    }
}

if (PHP_SAPI === 'cli' && !empty($GLOBALS['CMT_API_TEST'])) return;   // the tests use cmt_api() only

require_once SITE_ROOT . '/admin/config/site_config.php';
require_once SITE_ROOT . '/admin/modules/UserManager/guard.php';
guard_require_auth();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
if (session_status() !== PHP_SESSION_ACTIVE) @session_start();

$role = (function_exists('hasRole') && hasRole('admin')) ? 'admin' : ((function_exists('hasRole') && hasRole('staff')) ? 'staff' : '');
$method = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');
$in = $_GET;
$csrfOk = false;
if ($method === 'POST') {
    $origin = (string) ($_SERVER['HTTP_ORIGIN'] ?? $_SERVER['HTTP_REFERER'] ?? '');
    $me = strtolower((string) preg_replace('/:\d+$/', '', (string) ($_SERVER['HTTP_HOST'] ?? '')));
    $tok = (string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    $csrfOk = $origin !== '' && strtolower((string) parse_url($origin, PHP_URL_HOST)) === $me
        && $tok !== '' && hash_equals((string) ($_SESSION['bm2_csrf'] ?? ''), $tok);
    $in = json_decode((string) file_get_contents('php://input', false, null, 0, 65536), true);
    if (!is_array($in)) $in = [];
}
session_write_close();
if ($role === '') { http_response_code(403); echo '{"ok":false,"error":"forbidden"}'; exit; }
try {
    [$code, $body] = cmt_api($method, (string) ($in['action'] ?? $_GET['action'] ?? ''), $in, $role, $csrfOk);
} catch (\Throwable $e) {
    error_log('[Comments api] ' . $e->getMessage());
    [$code, $body] = [500, ['ok' => false, 'error' => 'Something went wrong. Nothing was changed by the failed step.']];
}
http_response_code($code);
echo json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
