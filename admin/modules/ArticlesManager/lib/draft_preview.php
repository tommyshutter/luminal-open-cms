<?php
/**
 * Draft preview: lets someone who may open the Articles Manager see an unpublished article
 * exactly as its public page will look, at /articles/{slug}?preview=1.
 *
 * Used only by /article.php, and only for an article that exists, has a body and is NOT published.
 * Everybody else gets the same 404 as without the parameter. Published articles and unknown slugs
 * never reach the session code below.
 *
 * Nothing is written: the session is opened without a cookie, read, and dropped (session_abort).
 *
 * @module  ArticlesManager
 */
declare(strict_types=1);

if (!defined('SITE_ROOT')) { http_response_code(404); exit; }   // not a page of its own

/** Is this request exactly "this article, as a preview"? No other parameter may ride along (?logout, ?trace ...). */
function am_preview_requested(): bool {
    if (($_GET['preview'] ?? null) !== '1') return false;
    if (array_diff(array_keys($_GET), ['slug', 'preview'])) return false;
    return in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD'], true);
}

/** Forget the parameter, so the page (og:url, sign-in links) prints the same bytes as without it. */
function am_preview_forget_param(): void {
    unset($_GET['preview'], $_REQUEST['preview']);
    foreach (['REQUEST_URI', 'QUERY_STRING'] as $k) {
        if (!isset($_SERVER[$k])) continue;
        $s = (string)$_SERVER[$k];
        $s = ($k === 'REQUEST_URI')
            ? (string)preg_replace(['/([?&])preview=1(?=&|$)/', '/\?&/', '/&&/', '/[?&]$/'], ['$1', '?', '&', ''], $s)
            : (string)preg_replace(['/(^|&)preview=1(?=&|$)/', '/^&/'], ['', ''], $s);
        $_SERVER[$k] = $s;
    }
}

/**
 * May this visitor open the Articles Manager? The same two tests that page runs: the module guard
 * (guard_is_authenticated) and admin_header's requireAuth (the account still exists and is active);
 * clients, guests and accounts with no CMS access are refused. Never redirects, never exits.
 */
function am_preview_allowed(): bool {
    $name = session_name();
    $sid  = $_COOKIE[$name] ?? null;
    if (!is_string($sid) || !preg_match('/\A[A-Za-z0-9,-]{16,256}\z/', $sid)) return false;
    if (session_status() !== PHP_SESSION_NONE || headers_sent()) return false;

    // Only a session file that already exists: opening an unknown id would create one.
    if (ini_get('session.save_handler') !== 'files') return false;
    $parts = explode(';', (string)session_save_path());
    $dir   = (string)end($parts);
    if ($dir === '') $dir = sys_get_temp_dir();
    $depth = count($parts) > 1 ? (int)$parts[0] : 0;
    for ($i = 0; $i < $depth; $i++) $dir .= '/' . $sid[$i];
    $file = $dir . '/sess_' . $sid;
    if (!@is_file($file) || @filesize($file) === 0) return false;

    $keep = [];
    foreach (['use_cookies', 'use_strict_mode', 'cache_limiter', 'gc_probability', 'use_trans_sid'] as $k) $keep[$k] = (string)ini_get('session.' . $k);
    $ok = false;
    try {
        session_id($sid);
        // No cookie, no cache headers, no clean-up run.
        if (@session_start(['use_cookies' => 0, 'use_strict_mode' => 1, 'cache_limiter' => '', 'gc_probability' => 0, 'use_trans_sid' => 0])) {
            // A plain visitor's session (cart, member, portal) never loads the admin code.
            if (session_id() === $sid && (!empty($_SESSION['user_id']) || !empty($_SESSION['admin_logged_in']))) {
                $ok = am_preview_guard();
            }
        }
    } catch (\Throwable $e) {
        error_log('article draft preview: ' . $e->getMessage());
        $ok = false;
    }
    if (session_status() === PHP_SESSION_ACTIVE) session_abort();   // read only: nothing is saved
    $_SESSION = [];
    foreach ($keep as $k => $v) @ini_set('session.' . $k, $v);
    // A module that opens the session later in the page gets the visitor's own one. PHP would
    // send the cookie again because the id is now set by hand; the visitor already has it.
    @ini_set('session.use_cookies', '0');
    @session_id($sid);
    unset($GLOBALS['GUARD_USER']);
    return $ok;
}

function am_preview_guard(): bool {
    $guard = SITE_ROOT . '/admin/modules/UserManager/guard.php';
    if (!is_file($guard)) return false;
    require_once $guard;                                  // auth.php also enforces the two-step sign-in
    if (!function_exists('guard_is_authenticated') || !guard_is_authenticated()) return false;
    $g = guard_user() ?? [];
    if (in_array((string)($g['luminal_role'] ?? ''), ['', 'guest', 'client', 'member'], true)) return false;
    if (isset($_SESSION['user_id']) && isset($_SESSION['user_role'])) {
        $u = findUserById((string)$_SESSION['user_id']);
        if (!$u || ($u['status'] ?? '') !== 'active') return false;
        if (function_exists('has_cms_access') && !has_cms_access($u)) return false;
        return true;
    }
    return !empty($_SESSION['admin_logged_in']) && $_SESSION['admin_logged_in'] === true;   // legacy single-user sign-in
}

/** Headers, switches and the output filter for a page that may be shown. */
function am_preview_begin(): void {
    header('Cache-Control: private, no-store, max-age=0');
    header('Vary: Cookie', false);
    header('X-Robots-Tag: noindex, nofollow, noarchive');
    header('X-Frame-Options: SAMEORIGIN');
    // Counters that run at shutdown skip robots. Registered first, so it runs before
    // that; the page itself is drawn with the real browser name.
    register_shutdown_function(static function () {
        $_SERVER['HTTP_USER_AGENT'] = 'bot (draft preview)';
        if (session_status() === PHP_SESSION_ACTIVE) session_abort();
    });
    // Some modules open the session while the header is drawn: let them read the viewer's own,
    // without a cookie or cache headers; it is dropped above instead of being saved.
    @ini_set('session.use_cookies', '0');
    @ini_set('session.cache_limiter', '');
    @ini_set('session.gc_probability', '0');
    @session_id((string)$_COOKIE[session_name()]);
    ob_start('am_preview_filter', 0, PHP_OUTPUT_HANDLER_CLEANABLE | PHP_OUTPUT_HANDLER_REMOVABLE);
}

/** Take out what a draft must not carry: share tags, structured data, counters. Fails closed. */
function am_preview_filter(string $html): string {
    $out = preg_replace([
        '~<meta\b[^>]*\b(?:property|name)="(?:og:|twitter:|article:|linkedin:)[^>]*>\s*~i',
        '~<meta\b[^>]*\bitemprop="image"[^>]*>\s*~i',
        '~<link\b[^>]*\brel="(?:canonical|image_src)"[^>]*>\s*~i',
        '~<script\b[^>]*application/ld\+json[^>]*>.*?</script>\s*~is',
        '~<img\b[^>]*/panels/stat-pixel\.php[^>]*>~i',
    ], '', $html);
    return $out ?? '<!DOCTYPE html><title>Preview unavailable</title><p>The draft preview could not be drawn.</p>';
}

/** First thing in <head>: noindex, and scripts on the page (share buttons, sliders) cannot count anything. */
function am_preview_head(): string {
    return '<meta name="robots" content="noindex, nofollow, noarchive">'
         . '<script>(function(){try{navigator.sendBeacon=function(){return true};'
         . 'var p=HTMLImageElement.prototype,d=Object.getOwnPropertyDescriptor(p,"src");'
         . 'Object.defineProperty(p,"src",{configurable:true,enumerable:true,get:d.get,set:function(v){'
         . 'if(/\/panels\/stat-pixel\.php/.test(String(v)))return;d.set.call(this,v)}})}catch(e){}})();</script>' . "\n  ";
}

function am_preview_bar(): string {
    return '<div id="lum-draft-preview-bar" role="note" style="position:relative;z-index:2147483000;display:block;margin:0;'
         . 'padding:7px 16px;background:#8a3b00;color:#fff;font:600 14px/1.4 system-ui,-apple-system,Segoe UI,sans-serif;'
         . 'text-align:center;letter-spacing:.01em">Draft preview: not public</div>';
}
