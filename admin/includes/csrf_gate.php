<?php
/**
 * One cross-site request guard for every admin API.
 *
 * @file /admin/includes/csrf_gate.php
 *
 * Called once at the end of admin/includes/auth.php (which every guard, requireAuth()
 * and $_SESSION-checking admin API loads), and directly by admin APIs that do
 * not load auth.php (TechSupport/api.php).
 *
 * It acts only when ALL of these hold:
 *   1. a web request (never CLI: module test suites and crons include API files);
 *   2. the ENTRY script is an admin API (SCRIPT_NAME under /admin/ and named *api*.php,
 *      or inside an /api/ folder, or under /admin/ajax/), not a file it happens to include;
 *   3. the request carries a signed-in admin session (user_id + user_role, or the legacy
 *      admin_logged_in). Server-to-server callers (HMAC, Bearer, loopback cron)
 *      send no admin cookie, so they are never touched;
 *   4. the file + action is not on the exemption list below (flows that must arrive
 *      cross-site in an admin's own browser, e.g. the Google sign-in return).
 *
 * Then:
 *   - Sec-Fetch-Site same-origin / none (typed URL, bookmark) .......... allowed
 *   - Sec-Fetch-Site same-site: allowed only if Origin/Referer is this host
 *   - Sec-Fetch-Site cross-site (link, form, fetch, img) ............... 403, any method
 *   - no Sec-Fetch-Site (older browser, curl):
 *       GET/HEAD/OPTIONS: refused only when a Referer/Origin names another host
 *       anything else:    needs Origin (or, without Origin, Referer) == this host;
 *                         "Origin: null" and no Origin+Referer at all are refused.
 * Refusals: 403 JSON {"ok":false,"code":"cross_site_refused"}, header X-Luminal-Guard: csrf,
 * and ONE line in the PHP error log (entry script, method, action, reason, header values;
 * never the query string).
 *
 * Emergency switch (no code change): define('LUM_CSRF_GATE', 'report') in
 * admin/config/site_config.php logs what it WOULD refuse and lets it through;
 * 'off' disables it. Default is 'enforce'.
 */

if (!function_exists('lum_admin_csrf_gate')) {

/** Files + actions that must accept cross-site requests (public flows, webhooks, site_key/HMAC callers). */
function lum_csrf_exemptions(): array {
    return [
        // Whole files: public by design or machine-to-machine (listed so the intent is on record).
        'admin/modules/UserManager/password-reset_api.php'=> '*',   // locked-out users
        'admin/api/feed-push.php'                         => '*',
        'admin/modules/MyStore/api/paypal-ipn.php'        => '*',
        'admin/modules/MyStore/api/paypal-webhook.php'    => '*',
        'admin/modules/MyStore/api/store-api.php'         => '*',   // storefront + its own ms_csrf token on every POST
        // Actions: the public / server half of a mixed file.
        'admin/modules/GoogleAuth/api.php'        => ['oauth_init', 'oauth_callback'],
        'admin/modules/MembershipManager/api.php' => ['stripe_webhook', 'check_session', 'register_interest', 'request_invite', 'signup', 'redeem_invite'],
        'admin/modules/CommunityManager/api.php'  => ['register', 'login', 'logout', 'get_session', 'get_comments', 'post_comment', 'get_member_profile'],
        'admin/modules/HTMLBlocks/api.php'        => ['push'],
        'admin/modules/TechSupport/api.php'       => ['submit_ticket', 'check_status'],
    ];
}

/** "host[:port]" lowercased, default port dropped. '' when unusable. */
function lum_csrf_norm(string $host, string $scheme = ''): string {
    $host = strtolower(trim($host));
    if ($host === '') return '';
    $host = rtrim($host, '.');
    if (preg_match('/^(.*):(\d+)$/', $host, $m) && strpos($m[1], ']') === false && substr_count($host, ':') === 1) {
        $h = rtrim($m[1], '.'); $p = $m[2];
        if ($p === '443' && $scheme !== 'http') return $h;
        if ($p === '80' && $scheme !== 'https') return $h;
        return $h . ':' . $p;
    }
    return $host;
}

/** The host a browser URL points at, normalised like lum_csrf_norm(). 'null' for an opaque origin. */
function lum_csrf_url_host(string $url): string {
    $url = trim($url);
    if ($url === '') return '';
    if (strtolower($url) === 'null') return 'null';
    $p = @parse_url($url);
    if (!is_array($p) || empty($p['host'])) return 'null';
    $scheme = strtolower((string)($p['scheme'] ?? ''));
    $h = (string)$p['host'] . (isset($p['port']) ? ':' . (int)$p['port'] : '');
    return lum_csrf_norm($h, $scheme);
}

function lum_csrf_self_host(): string {
    return lum_csrf_norm((string)($_SERVER['HTTP_HOST'] ?? ''));
}

/** Site-relative path of the entry script when it is an admin API, else null. */
function lum_csrf_admin_api_entry(): ?string {
    $sn = (string)($_SERVER['SCRIPT_NAME'] ?? '');
    $sn = '/' . ltrim(str_replace('\\', '/', $sn), '/');
    if (strpos($sn, '/admin/') !== 0 || strpos($sn, '..') !== false) return null;
    if (strpos($sn, '/admin/_retired/') === 0) return null;
    $rel  = substr($sn, 1);
    $base = basename($sn);
    if (preg_match('/api[^\/]*\.php$/i', $base)
        || strpos($sn, '/api/') !== false
        || strpos($sn, '/admin/ajax/') === 0) {
        return $rel;
    }
    return null;
}

function lum_csrf_has_admin_session(): bool {
    if (session_status() !== PHP_SESSION_ACTIVE) return false;
    if (!empty($_SESSION['user_id']) && !empty($_SESSION['user_role'])) return true;
    return isset($_SESSION['admin_logged_in']) && $_SESSION['admin_logged_in'] === true;
}

/** Every place an action name can come from. A request is exempt only if ALL of them are exempt. */
function lum_csrf_action_candidates(): array {
    $c = [];
    foreach ([$_GET['action'] ?? null, $_POST['action'] ?? null] as $v) {
        if (is_string($v) && $v !== '') $c[] = $v;
    }
    $ct = strtolower((string)($_SERVER['CONTENT_TYPE'] ?? ''));
    if (strpos($ct, 'multipart/') === false) {
        $raw = (string)@file_get_contents('php://input');
        if ($raw !== '' && strlen($raw) < 4000000) {
            $j = json_decode($raw, true);
            if (is_array($j) && is_string($j['action'] ?? null) && $j['action'] !== '') $c[] = $j['action'];
        }
    }
    return array_values(array_unique($c));
}

function lum_csrf_is_exempt(string $entry): bool {
    $ex = lum_csrf_exemptions();
    if (!isset($ex[$entry])) return false;
    if ($ex[$entry] === '*') return true;
    $cands = lum_csrf_action_candidates();
    if (!$cands) return false;
    foreach ($cands as $a) if (!in_array($a, $ex[$entry], true)) return false;
    return true;
}

/**
 * The decision, from the request headers only. null = allow, else a short reason.
 * Pure function of its inputs so it can be unit-tested.
 */
function lum_csrf_verdict(string $method, string $self, string $sfs, string $origin, string $referer): ?string {
    $method = strtoupper($method);
    $safe   = in_array($method, ['GET', 'HEAD', 'OPTIONS'], true);
    $sfs    = strtolower(trim($sfs));
    $oHost  = $origin  !== '' ? lum_csrf_url_host($origin)  : '';
    $rHost  = $referer !== '' ? lum_csrf_url_host($referer) : '';
    $src    = $oHost !== '' ? $oHost : $rHost;                 // Origin wins; Referer when no Origin
    if ($oHost === 'null' && $rHost !== '' && $rHost !== 'null' && !$safe) $src = 'null';   // an opaque Origin is never rescued by a Referer

    if ($sfs !== '') {
        // Browser-set and not forgeable by a page. No Origin cross-check here: a same-origin POST from a page with
        // Referrer-Policy no-referrer legitimately carries "Origin: null".
        if ($sfs === 'same-origin' || $sfs === 'none') return null;
        if ($sfs === 'same-site') {
            if ($src !== '' && $src !== 'null' && $self !== '' && $src === $self) return null;
            return 'same-site-other-host';
        }
        return 'cross-site';                                   // 'cross-site' or anything unknown
    }

    // No Sec-Fetch-Site: an older browser or a non-browser client.
    if ($safe) {
        if ($src !== '' && $src !== 'null' && $self !== '' && $src !== $self) return 'foreign-referer';
        return null;
    }
    if ($src === '')     return 'no-origin';
    if ($src === 'null') return 'null-origin';
    if ($self === '' || $src !== $self) return 'foreign-origin';
    return null;
}

function lum_admin_csrf_gate(): void {
    static $done = false;
    if ($done) return;
    if (PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg' || empty($_SERVER['REQUEST_METHOD'])) return;
    $mode = defined('LUM_CSRF_GATE') ? strtolower((string)LUM_CSRF_GATE) : 'enforce';
    if ($mode === 'off') return;
    $entry = lum_csrf_admin_api_entry();
    if ($entry === null) return;
    if (!lum_csrf_has_admin_session()) return;
    $done = true;
    if (lum_csrf_is_exempt($entry)) return;

    $method  = (string)$_SERVER['REQUEST_METHOD'];
    $sfs     = (string)($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '');
    $origin  = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
    $referer = (string)($_SERVER['HTTP_REFERER'] ?? '');
    $self    = lum_csrf_self_host();
    $why     = lum_csrf_verdict($method, $self, $sfs, $origin, $referer);
    if ($why === null) return;

    $cands = lum_csrf_action_candidates();
    $act   = substr(preg_replace('/[^A-Za-z0-9_.-]/', '', (string)($cands[0] ?? '')), 0, 48);
    $clean = function (string $s): string { return substr(preg_replace('/[^A-Za-z0-9_.:\[\]-]/', '', $s), 0, 80); };
    error_log(sprintf('%s %s %s action=%s reason=%s sec-fetch-site=%s origin-host=%s referer-host=%s host=%s ip=%s',
        $mode === 'report' ? 'WOULD-REFUSE' : 'refused', $clean(strtoupper($method)), $entry, $act ?: '-', $why,
        $clean($sfs) ?: '-', $clean($origin !== '' ? lum_csrf_url_host($origin) : '') ?: '-',
        $clean($referer !== '' ? lum_csrf_url_host($referer) : '') ?: '-', $clean($self) ?: '-',
        $clean((string)($_SERVER['REMOTE_ADDR'] ?? '')) ?: '-'));
    if ($mode === 'report') return;

    if (!headers_sent()) {
        http_response_code(403);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Luminal-Guard: csrf');
    }
    echo json_encode(['ok' => false, 'success' => false, 'code' => 'cross_site_refused',
        'error' => 'Request refused: it did not come from this site\'s admin pages. Reload the admin page and try again.'],
        JSON_UNESCAPED_SLASHES);
    exit;
}

}
