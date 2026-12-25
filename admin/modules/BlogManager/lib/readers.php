<?php
/**
 * Luminal CMS — BlogManager 2.0: readers (free sign-up, magic-link sign-in, unsubscribe)
 * @file /admin/modules/BlogManager/lib/readers.php
 *
 * Developed for & licensed to Brightborn Group for Luminal CMS by Tim Morgan & Morphient AI
 *
 * Phase 2 of PLAN, built for site readers: people sign up free with their email and prove it with a
 * 6-digit code or the one-time link in the same email; returning members sign in the same way
 * (no passwords). Everything is free (round 2: "we will not charge for the newsletter or the blog";
 * there is no paid tier, and a post stored as "paid" reads as "free"). Signing up puts a person on BOTH the
 * newsletter and the blog; each list is left on its own (dashboard toggles, each email's own unsubscribe link).
 * SiteBlog kept readers in SiteAudience (aud_*) with plaintext OTP codes; Luminal keeps readers here and
 * proves codes through the Newsletter's hashed OTP store (nl_otp_issue_identity / nl_otp_verify_identity: 10
 * minutes, 5 tries, 20 an hour per IP, never subscribes anyone), with a local hashed fallback on a site without
 * the Newsletter module. The newsletter link is lib/newsletter_bridge.php.
 *
 * Data (never in the module folder): SITE_ROOT/admin/data/BlogManager/readers/
 *   readers.json   { "<rid>": reader }                 written under readers/.lock
 *   tokens.json    { sha256(token): {rid,intent,ret,exp} }   single-use sign-in links (30 min); "c|…" rows are
 *                  the fallback codes (HMAC of the code, 10 min, 5 tries) when there is no Newsletter module
 *   rate.json      rate-limit buckets (keys are hashes, never an address)
 *   removed.json   { sha256(email): at }  people an admin removed: the newsletter sync never brings them back
 *   .secret        HMAC key for the reader cookie, minted on the first WRITE (never on a page read)
 *   outbox/        new-post emails being sent (lib/notify.php)
 *
 * Rules: a GET never changes anything (mail scanners open links): the link page shows a button and the POST
 * acts. One answer, one timing, for every address (no account enumeration): the page always moves on to the code
 * box. Limits per network, per address (counted for unknown addresses too) and per site. Public POSTs need this
 * site's Origin, JSON and the double-submit token (cookie bmr_c == header X-BMR-CSRF). Mail goes through bmr_mail()
 * only (tests stub it).
 */
declare(strict_types=1);

require_once __DIR__ . '/engine.php';

const BMR_LINK_TTL      = 1800;          // a sign-in / confirm link works for 30 minutes, once
const BMR_COOKIE        = 'bmr';         // the signed-in reader
const BMR_CSRF_COOKIE   = 'bmr_c';       // double-submit token for public POSTs
const BMR_COOKIE_DAYS   = 60;
/** Ad slots the dashboard may draw (AffiliateProducts afp_render_slot names; '' = none). */
const BMR_DASH_SLOTS    = ['', 'home-break', 'article-end', 'rail', 'footer'];
/** Shortcodes the dashboard marketplace may hold (the site's own ad / product shortcodes; nothing else). */
const BMR_DASH_SHORTCODES = ['ad-slot', 'adslot', 'affiliate-products', 'affiliates', 'affiliate-product', 'recommended', 'recommends'];
const BMR_CODE_TTL     = 600;           // a 6-digit code works for 10 minutes (the Newsletter's OTP rule), 5 tries
const BMR_SAME_ANSWER   = 'Check your inbox: if this address can be used here, we sent a 6-digit code (it works for 10 minutes) and a one-click link (30 minutes).';

/* ══════════════════════════════════════════════════════════════════════
 * Storage
 * ═══════════════════════════════════════════════════════════════════ */

function bmr_dir(): string { return sb_get_data_dir() . '/readers'; }

/** Run $fn(array &$data) on readers/<name>.json under an exclusive lock; returns $fn's result. A file that is
 *  there but unreadable is never replaced (returns null). */
function bmr_change(string $name, callable $fn)
{
    $dir = sb_ensure_dir(bmr_dir());
    $lk = @fopen($dir . '/.lock', 'c');
    if (!$lk || !flock($lk, LOCK_EX)) return null;
    try {
        $f = $dir . '/' . $name . '.json';
        $data = [];
        if (is_file($f)) {
            $data = json_decode((string) @file_get_contents($f), true);
            if (!is_array($data)) return null;
        }
        $ret = $fn($data);
        if (!sb_write_json($f, $data)) return null;
        return $ret;
    } finally {
        flock($lk, LOCK_UN);
        fclose($lk);
    }
}

function bmr_read(string $name): array
{
    return sb_read_json(bmr_dir() . '/' . $name . '.json', []);
}

/** The cookie key. $create only on write paths: a page read never creates files. '' = none yet. */
function bmr_secret(bool $create = false): string
{
    $f = bmr_dir() . '/.secret';
    $k = is_file($f) ? trim((string) @file_get_contents($f)) : '';
    if (strlen($k) >= 64 || !$create) return strlen($k) >= 64 ? $k : '';
    sb_ensure_dir(bmr_dir());
    $k = bin2hex(random_bytes(32));
    $fh = @fopen($f, 'x');                       // first writer wins; a racing second one reads it back
    if ($fh) { fwrite($fh, $k); fclose($fh); @chmod($f, 0660); return $k; }
    $k = trim((string) @file_get_contents($f));
    return strlen($k) >= 64 ? $k : '';
}

function bmr_email_norm(string $e): string { return strtolower(trim($e)); }
function bmr_email_ok(string $e): bool { return $e !== '' && strlen($e) <= 254 && filter_var($e, FILTER_VALIDATE_EMAIL) !== false && !preg_match('/[\r\n<>"]/', $e); }
function bmr_hash(string $s): string { return hash('sha256', 'bmr|' . $s); }
function bmr_now(): string { return gmdate('Y-m-d\TH:i:s\Z'); }

function bmr_config(): array
{
    $c = sb_get_config();
    return [
        'readers_enabled'        => !empty($c['readers_enabled']),
        'signup_under_posts'     => ($c['signup_under_posts'] ?? true) !== false,
        'newsletter_sync'        => ($c['newsletter_sync'] ?? true) !== false,
        'comments_enabled'       => !empty($c['comments_enabled']),
        'podcast_comments'       => ($c['podcast_comments'] ?? true) !== false,
        'article_comments'       => !empty($c['article_comments']),          // members comment on Articles; default off
        'comment_moderation'     => in_array($c['comment_moderation'] ?? 'first', ['first', 'all', 'none'], true) ? (string) ($c['comment_moderation'] ?? 'first') : 'first',
        'comment_notify_owner'   => !empty($c['comment_notify_owner']),
        'comment_notify_email'   => (string) ($c['comment_notify_email'] ?? ''),
        'publish_notify_enabled' => !empty($c['publish_notify_enabled']),
        'publish_notify_since'   => (string) ($c['publish_notify_since'] ?? ''),
        'signup_heading'         => (string) ($c['signup_heading'] ?? ''),
        /* the member dashboard (/blog/account): an ads/offers slot + a marketplace section the site owner fills */
        'dashboard_ad_slot'      => in_array($c['dashboard_ad_slot'] ?? 'home-break', BMR_DASH_SLOTS, true) ? (string) ($c['dashboard_ad_slot'] ?? 'home-break') : '',
        'dashboard_market_heading' => (string) ($c['dashboard_market_heading'] ?? ''),
        'dashboard_market_text'  => (string) ($c['dashboard_market_text'] ?? ''),
        'dashboard_market_shortcodes' => (string) ($c['dashboard_market_shortcodes'] ?? ''),
    ];
}

function bmr_enabled(): bool { return bm_engine_on() && bmr_config()['readers_enabled']; }

/**
 * the Comments module (admin/modules/Comments) is installed and switched on here. Loads its library on demand
 * (a read: no file is created). Its threads (shortcode [[comments]] anywhere, and articles) need a signed-in member,
 * so it needs the member identity below even on a site whose blog sign-up box is off.
 */
function bmr_comments_module(): bool
{
    if (!function_exists('cmt_enabled')) {
        $f = sb_site_root() . '/admin/modules/Comments/lib/comments_lib.php';
        if (!is_file($f)) return false;
        require_once $f;
    }
    return function_exists('cmt_enabled') && cmt_enabled();
}

/**
 * member sign-in (6-digit code / link), the member API, the dashboard and unsubscribe are available: the blog's
 * readers are on, OR the Comments module is on. Narrower than switching readers on: the sign-up box under posts, the
 * free-post gate, the newsletter reconcile and new-post emails still follow readers_enabled (bmr_enabled) only.
 * Confirming the first code still joins the blog's list (and the newsletter when linked): that is what makes a
 * commenter a subscriber.
 */
function bmr_identity_on(): bool { return bm_engine_on() && (bmr_config()['readers_enabled'] || bmr_comments_module()); }

function bmr_site_name(): string
{
    $t = trim((string) (sb_get_config()['blog_title'] ?? ''));
    $host = bmr_host();
    return ($t !== '' && strcasecmp($t, 'Blog') !== 0) ? $t : $host;
}

/**
 * The site's own domain for links in emails. Never trusts the request's Host header when the site knows its own
 * name (a request header must not decide the domain a sign-in link names): SITE_DOMAIN_NAME
 * (site_config.php), else the vhost folder when it is a domain (the site folder), else the request host.
 */
function bmr_host(): string
{
    $ok = fn(string $h): bool => (bool) preg_match('/^(?=.{1,253}$)[a-z0-9](?:[a-z0-9-]*[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]*[a-z0-9])?)+$/', $h);
    $strip = fn(string $h): string => (string) preg_replace('/^www\./', '', strtolower(trim($h)));
    if (defined('SITE_DOMAIN_NAME') && $ok($strip((string) SITE_DOMAIN_NAME))) return $strip((string) SITE_DOMAIN_NAME);
    $dir = $strip(basename(sb_site_root()));
    if ($ok($dir)) return $dir;
    $h = $strip((string) preg_replace('/:\d+$/', '', (string) ($_SERVER['HTTP_HOST'] ?? '')));
    return $ok($h) ? $h : ($dir !== '' ? $dir : 'localhost');
}

function bmr_url(string $path): string { return 'https://' . bmr_host() . $path; }

/** A root-relative path on this site, or the default (no open redirect: no //host, no scheme, no backslash). */
function bmr_safe_path($p, string $default = '/blog'): string
{
    $p = is_string($p) ? trim($p) : '';
    if ($p === '' || $p[0] !== '/' || ($p[1] ?? '') === '/' || ($p[1] ?? '') === '\\' || preg_match('/[\x00-\x1f\\\\]/', $p) || strlen($p) > 300) return $default;
    return $p;
}

/* ══════════════════════════════════════════════════════════════════════
 * Readers
 * ═══════════════════════════════════════════════════════════════════ */

function bmr_new_reader(string $email, string $name, string $source): array
{
    return [
        'id' => 'r_' . bin2hex(random_bytes(8)), 'email' => $email, 'name' => $name, 'status' => 'pending',
        'subscribed' => true, 'source' => mb_substr($source, 0, 40), 'created_at' => bmr_now(), 'confirmed_at' => null,
        'last_signin_at' => null, 'unsubscribed_at' => null, 'banned' => false, 'banned_at' => null,
        'ver' => 1, 'unsub_key' => bin2hex(random_bytes(16)),
    ];
}

function bmr_all(): array { return bmr_read('readers'); }

function bmr_get(string $rid): ?array
{
    $r = bmr_all()[$rid] ?? null;
    return is_array($r) ? $r : null;
}

function bmr_find_email(string $email): ?array
{
    $email = bmr_email_norm($email);
    foreach (bmr_all() as $r) if (is_array($r) && ($r['email'] ?? '') === $email) return $r;
    return null;
}

/** Patch one reader under the lock. Returns the reader after, or null. */
function bmr_update(string $rid, callable $fn): ?array
{
    return bmr_change('readers', function (array &$all) use ($rid, $fn) {
        if (!is_array($all[$rid] ?? null)) return null;
        $r = $all[$rid];
        $fn($r);
        $all[$rid] = $r;
        return $r;
    });
}

/**
 * Take out what people cannot see or that turns text around, and keep every emoji whole.
 * Removed: control characters (Cc; "\n" kept when $keepNewlines), private-use characters, zero-width space,
 * direction marks / embeddings / overrides / isolates, word joiners, the BOM, interlinear annotation marks, and tag
 * characters EXCEPT inside a subdivision flag (🏴 + 2–6 tag letters/digits + cancel tag, e.g. England 🏴󠁧󠁢󠁥󠁮󠁧󠁿).
 * Kept: ZWJ U+200D (family 👨‍👩‍👧, ❤️‍🔥), ZWNJ, variation selectors (❤️), skin tones (👍🏽), unassigned code points
 * (new emoji an older PCRE does not know yet). Invalid UTF-8 gives ''.
 */
function bmr_strip_invisible(string $v, bool $keepNewlines): string
{
    if ($v === '' || !mb_check_encoding($v, 'UTF-8')) return '';
    $v = (string) preg_replace_callback('/(\x{1F3F4}[\x{E0030}-\x{E0039}\x{E0061}-\x{E007A}]{2,6}\x{E007F})|[\x{E0000}-\x{E007F}]/u',
        fn(array $m): string => ($m[1] ?? '') !== '' ? $m[1] : '', $v);
    $cc = $keepNewlines ? '[\x{0000}-\x{0009}\x{000B}-\x{001F}\x{007F}-\x{009F}]' : '\p{Cc}';
    return (string) preg_replace('/' . $cc . '|\p{Co}|[\x{061C}\x{200B}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2060}-\x{2064}\x{2066}-\x{206F}\x{FEFF}\x{FFF9}-\x{FFFB}]/u', '', $v);
}

/** A display name: plain text, one line, no address, 2–40 characters. '' when unusable. */
function bmr_clean_name($v): string
{
    if (!is_string($v)) return '';
    $v = bmr_strip_invisible($v, false);                              // no control / direction characters; emoji kept
    $v = trim((string) preg_replace('/\s+/u', ' ', strip_tags($v)));
    if ($v === '' || str_contains($v, '@') || preg_match('#https?://|www\.#i', $v)) return '';
    return mb_substr($v, 0, 40);
}

/* ══════════════════════════════════════════════════════════════════════
 * Rate limits — keys are hashed; buckets self-expire
 * ═══════════════════════════════════════════════════════════════════ */

function bmr_net(string $ip): string
{
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) return implode('.', array_slice(explode('.', $ip), 0, 3)) . '.0/24';
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) { $b = inet_pton($ip); return bin2hex(substr((string) $b, 0, 8)) . '::/64'; }
    return 'unknown';
}

/** Count one hit; true when the bucket is now OVER $max in $window seconds. */
function bmr_rate_hit(string $bucket, string $key, int $max, int $window): bool
{
    $now = time();
    $over = bmr_change('rate', function (array &$d) use ($bucket, $key, $max, $window, $now) {
        foreach ($d as $k => $row) if (!is_array($row) || (int) ($row['until'] ?? 0) < $now) unset($d[$k]);
        $id = $bucket . ':' . substr(bmr_hash($key), 0, 24);
        $row = $d[$id] ?? ['n' => 0, 'until' => $now + $window];
        $row['n'] = (int) $row['n'] + 1;
        $d[$id] = $row;
        return $row['n'] > $max;
    });
    return $over !== false;            // a lock failure counts as over (fail closed)
}

function bmr_client_ip(): string { return (string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'); }

/* ══════════════════════════════════════════════════════════════════════
 * Cookies — the signed-in reader, and the public CSRF token
 * ═══════════════════════════════════════════════════════════════════ */

function bmr_set_cookie(string $name, string $value, int $expires): void
{
    if (isset($GLOBALS['BMR_TEST_COOKIES'])) { $GLOBALS['BMR_TEST_COOKIES'][$name] = $value; if ($value === '') unset($_COOKIE[$name]); else $_COOKIE[$name] = $value; return; }
    if (headers_sent()) return;
    setcookie($name, $value, ['expires' => $expires, 'path' => '/', 'secure' => true, 'httponly' => true, 'samesite' => 'Lax']);
}

function bmr_sig(string $rid, int $exp, int $ver, string $secret): string
{
    return hash_hmac('sha256', 'bmr1|' . $rid . '|' . $exp . '|' . $ver, $secret);
}

function bmr_issue_session(array $reader): void
{
    $secret = bmr_secret(true);
    $exp = time() + BMR_COOKIE_DAYS * 86400;
    $ver = (int) ($reader['ver'] ?? 1);
    bmr_set_cookie(BMR_COOKIE, $reader['id'] . '.' . $exp . '.' . $ver . '.' . bmr_sig($reader['id'], $exp, $ver, $secret), $exp);
    $GLOBALS['BMR_ME'] = $reader;
}

function bmr_sign_out(): void
{
    bmr_set_cookie(BMR_COOKIE, '', 1);
    $GLOBALS['BMR_ME'] = null;
}

/**
 * The signed-in reader, or null. Read-only (no file is created or changed). An unknown, unconfirmed or
 * removed reader, an old cookie version ("sign out everywhere", ban) or a bad signature all give null.
 */
function bmr_current(): ?array
{
    if (array_key_exists('BMR_ME', $GLOBALS)) return $GLOBALS['BMR_ME'];
    $GLOBALS['BMR_ME'] = null;
    $c = $_COOKIE[BMR_COOKIE] ?? '';
    if (!is_string($c) || !preg_match('/\A(r_[a-f0-9]{16})\.(\d{10})\.(\d{1,6})\.([a-f0-9]{64})\z/', $c, $m)) return null;
    if ((int) $m[2] < time() || !bm_engine_on()) return null;
    $secret = bmr_secret(false);
    if ($secret === '' || !hash_equals(bmr_sig($m[1], (int) $m[2], (int) $m[3], $secret), $m[4])) return null;
    $r = bmr_get($m[1]);
    if (!$r || ($r['status'] ?? '') !== 'active' || (int) ($r['ver'] ?? 1) !== (int) $m[3]) return null;
    return $GLOBALS['BMR_ME'] = $r;
}

/** The public double-submit token: set once per browser, returned to the page's script by the state call. */
function bmr_csrf_token(): string
{
    $t = $_COOKIE[BMR_CSRF_COOKIE] ?? '';
    if (is_string($t) && preg_match('/\A[a-f0-9]{32}\z/', $t)) return $t;
    $t = bin2hex(random_bytes(16));
    bmr_set_cookie(BMR_CSRF_COOKIE, $t, time() + 365 * 86400);
    return $t;
}

/** A public POST from this site's own page: same Origin (or Referer), and header token == cookie token. */
function bmr_csrf_ok(array $server, array $cookies): bool
{
    $origin = (string) ($server['HTTP_ORIGIN'] ?? '');
    if ($origin === '' || $origin === 'null') $origin = (string) ($server['HTTP_REFERER'] ?? '');
    $host = strtolower((string) preg_replace('/:\d+$/', '', (string) ($server['HTTP_HOST'] ?? '')));
    if ($origin === '' || $host === '' || strtolower((string) parse_url($origin, PHP_URL_HOST)) !== $host) return false;
    $sfs = (string) ($server['HTTP_SEC_FETCH_SITE'] ?? '');
    if ($sfs !== '' && $sfs !== 'same-origin') return false;
    $c = $cookies[BMR_CSRF_COOKIE] ?? '';
    $h = (string) ($server['HTTP_X_BMR_CSRF'] ?? '');
    return is_string($c) && strlen($c) === 32 && hash_equals($c, $h);
}

/** Same-origin only (the email-link and unsubscribe forms, which carry their own secret). */
function bmr_same_origin(array $server): bool
{
    $origin = (string) ($server['HTTP_ORIGIN'] ?? '');
    if ($origin === '' || $origin === 'null') $origin = (string) ($server['HTTP_REFERER'] ?? '');
    $host = strtolower((string) preg_replace('/:\d+$/', '', (string) ($server['HTTP_HOST'] ?? '')));
    return $origin !== '' && strtolower((string) parse_url($origin, PHP_URL_HOST)) === $host;
}

/* ══════════════════════════════════════════════════════════════════════
 * Sign-up / sign-in: a 6-digit code (typed into the page) or the one-time link, both in ONE email
 * ═══════════════════════════════════════════════════════════════════ */

/**
 * Someone typed an address into a sign-up or sign-in box. ALWAYS returns the same answer (BMR_SAME_ANSWER, and
 * 'otp' => true so the page shows its code box) unless the input itself is malformed or the asker is rate-limited,
 * and takes about the same time. Banned, capped, honeypot and unknown-but-fine addresses look identical.
 * $intent: 'subscribe' (the sign-up box: also turns blog emails back on) | 'signin' (comment / dashboard box).
 * A new address becomes a PENDING reader (double opt-in); nothing is subscribed until the code or link is used.
 */
function bmr_request_link(string $email, string $name, string $intent, string $ip, string $returnTo = '/blog', string $honeypot = ''): array
{
    $t0 = microtime(true);
    $email = bmr_email_norm($email);
    if (!bmr_identity_on()) return ['ok' => false, 'error' => 'Sign-up is not open on this site.', 'code' => 404];
    if (!bmr_email_ok($email)) return ['ok' => false, 'error' => 'Please enter a valid email address.', 'code' => 400];
    if (!bmr_mail_ready()) return ['ok' => false, 'error' => 'Email sign-in is not available on this site yet, because the site has no email service set up. Please try again later.', 'code' => 503];
    $intent = $intent === 'subscribe' ? 'subscribe' : 'signin';
    $slow = ['ok' => false, 'error' => 'Too many tries. Please wait a while and try again.', 'code' => 429];
    if (bmr_rate_hit('link_net', bmr_net($ip), 8, 3600) || bmr_rate_hit('link_site', 'site', 120, 3600)) return $slow;
    $capped = bmr_rate_hit('link_to', $email, 3, 3600);                   // counted for every address, known or not
    if ($honeypot !== '') { bmr_log('honeypot', $email); bmr_pad($t0); return ['ok' => true, 'otp' => true, 'message' => BMR_SAME_ANSWER]; }   // a bot sees the normal answer
    if ($capped) {
        // The same for every address (known or not, the bucket counts all of them), so it says nothing about who is registered.
        bmr_log('capped-address', $email);
        bmr_pad($t0);
        return ['ok' => false, 'error' => 'We have already sent codes to this address a few times in the last hour. Check your inbox and spam folder, or try again a little later.', 'code' => 429];
    }
    try { $res = bmr_send_link($email, bmr_clean_name($name), $intent, bmr_safe_path($returnTo)); }
    catch (\Throwable $e) { error_log('[BlogManager readers] link: ' . $e->getMessage()); $res = 'error'; }
    if ($res === 'mail' || $res === 'store' || $res === 'error') {      // OUR failure, not a fact about the address: say so, so the reader can try again
        bmr_pad($t0);
        return ['ok' => false, 'error' => 'We could not send your code just now. Please press the button to try again in a minute. If it keeps failing, tell the site owner.', 'code' => 503];
    }
    bmr_pad($t0);
    return ['ok' => true, 'otp' => true, 'message' => BMR_SAME_ANSWER];
}

/** Can this site send email at all? A test stub, the Newsletter's sender, or the site's SMTP / Mailgun setting. Plain PHP mail() ("local") does not count: nothing says it arrives. */
function bmr_mail_ready(): bool
{
    if (isset($GLOBALS['BM_MAILER']) && is_callable($GLOBALS['BM_MAILER'])) return true;
    try {
        if (function_exists('bmr_nl_ready') && bmr_nl_ready() && function_exists('nl_send_one')) return true;
        $lib = sb_site_root() . '/admin/includes/mail.php';
        if (is_file($lib)) {
            require_once $lib;
            if (function_exists('luminal_mail_config')) { $c = luminal_mail_config(); return in_array((string) ($c['effective'] ?? ''), ['smtp', 'mailgun'], true); }
        }
    } catch (\Throwable $e) { error_log('[BlogManager readers] mail check: ' . $e->getMessage()); }
    return false;
}

/** "ann@example.com" -> "a***@example.com": enough to find a case, never the whole address. */
function bmr_mask_email(string $e): string
{
    $p = strrpos($e, '@');
    if ($p === false) return '***';
    return substr($e, 0, 1) . '***' . substr($e, $p);
}

/**
 * One line to the PHP error log and to readers/send.log (kept to the last ~200 lines) for every sign-in email that did
 * not go out or was held back. Never the full address, never a code or link. Cannot throw.
 */
function bmr_log(string $reason, string $email, string $why = ''): void
{
    try {
        $why = substr((string) preg_replace('/[^\s@]+@[^\s@]+/', '[addr]', str_replace(["\r", "\n"], ' ', $why)), 0, 160);
        $line = gmdate('Y-m-d\TH:i:s\Z') . ' signin-mail ' . $reason . ' to=' . bmr_mask_email($email) . ($why !== '' ? ' why=' . $why : '');
        error_log('[BlogManager readers] ' . $line);
        $dir = bmr_dir();
        if (!is_dir($dir)) return;
        $f = $dir . '/send.log';
        $lines = is_file($f) ? (array) file($f, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : [];
        $lines[] = $line;
        @file_put_contents($f, implode("\n", array_slice($lines, -200)) . "\n", LOCK_EX);
    } catch (\Throwable $e) { /* logging must never break a sign-in */ }
}

/** A refused public POST (403): which check failed, for the owner. No address, no cookie value. Cannot throw. */
function bmr_log_csrf(array $server, bool $noCookie): void
{
    try {
        $o = (string) ($server['HTTP_ORIGIN'] ?? '') ?: (string) ($server['HTTP_REFERER'] ?? '');
        $oh = strtolower((string) parse_url($o, PHP_URL_HOST));
        $h = strtolower((string) preg_replace('/:\d+$/', '', (string) ($server['HTTP_HOST'] ?? '')));
        $why = $o === '' ? 'no-origin' : ($oh !== $h ? 'origin-host-differs(' . substr($oh, 0, 60) . ' vs ' . substr($h, 0, 60) . ')' : ((string) ($server['HTTP_SEC_FETCH_SITE'] ?? 'same-origin') !== 'same-origin' && ($server['HTTP_SEC_FETCH_SITE'] ?? '') !== '' ? 'cross-site' : ($noCookie ? 'no-cookie' : 'token-differs')));
        error_log('[BlogManager readers] signin-post refused (403) ' . $why);
    } catch (\Throwable $e) { }
}

function bmr_pad(float $t0, float $seconds = 1.2): void
{
    if (!empty($GLOBALS['BMR_NO_PAD'])) return;
    $left = $seconds - (microtime(true) - $t0);
    if ($left > 0) usleep((int) ($left * 1e6));
}

/** The Newsletter's hashed OTP store is here (identity-only codes). Else the local fallback in tokens.json. */
function bmr_codes_via_newsletter(): bool
{
    return function_exists('bmr_nl_lib') && bmr_nl_lib() && function_exists('nl_otp_issue_identity') && function_exists('nl_otp_verify_identity');
}

/** Store a fresh code for this reader (replacing an earlier one) and return it; '' when it could not be stored. */
function bmr_code_issue(array $r, string $intent, string $ret): string
{
    $email = (string) $r['email'];
    $extra = ['rid' => (string) $r['id'], 'intent' => $intent, 'ret' => $ret];
    if (bmr_codes_via_newsletter()) {
        try { return nl_otp_issue_identity($email, $extra); }
        catch (\Throwable $e) { error_log('[BlogManager readers] code: ' . $e->getMessage()); return ''; }
    }
    $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    $secret = bmr_secret(true);
    if ($secret === '') return '';
    $ok = bmr_change('tokens', function (array &$t) use ($email, $code, $secret, $extra) {
        $t['c|' . bmr_hash('code|' . $email)] = $extra + ['h' => hash_hmac('sha256', 'code|' . $code, $secret), 'exp' => time() + BMR_CODE_TTL, 'tries' => 0];
        return true;
    });
    return $ok ? $code : '';
}

/** Check a code (either store). ['ok'=>true,'rid','intent','ret'] once, or ok=false with one message for every failure. */
function bmr_code_check(string $email, string $code, string $ip): array
{
    $bad = ['ok' => false, 'error' => 'That code did not work. Check it, or ask for a new one.', 'code' => 400];
    if (bmr_codes_via_newsletter()) {
        try { $v = nl_otp_verify_identity($email, $code, $ip); }
        catch (\Throwable $e) { error_log('[BlogManager readers] verify: ' . $e->getMessage()); return $bad; }
        if (empty($v['ok'])) return ['ok' => false, 'error' => (string) ($v['error'] ?? $bad['error']), 'code' => (int) ($v['code'] ?? 400)];
        $x = (array) ($v['x'] ?? []);
        return ['ok' => true, 'rid' => (string) ($x['rid'] ?? ''), 'intent' => (string) ($x['intent'] ?? 'signin'), 'ret' => (string) ($x['ret'] ?? '/blog')];
    }
    if (bmr_rate_hit('code_ip', $ip, 20, 3600)) return ['ok' => false, 'error' => 'Too many attempts. Please try again later.', 'code' => 429];
    $secret = bmr_secret(false);
    if ($secret === '') return $bad;
    $row = bmr_change('tokens', function (array &$t) use ($email, $code, $secret) {
        $k = 'c|' . bmr_hash('code|' . $email);
        $e = $t[$k] ?? null;
        if (!is_array($e) || (int) ($e['exp'] ?? 0) < time()) { unset($t[$k]); return null; }
        if (!hash_equals((string) ($e['h'] ?? ''), hash_hmac('sha256', 'code|' . $code, $secret))) {
            $t[$k]['tries'] = (int) ($e['tries'] ?? 0) + 1;
            if ($t[$k]['tries'] >= 5) unset($t[$k]);                         // five wrong codes: ask for a new one
            return null;
        }
        unset($t[$k]);
        return $e;
    });
    if (!is_array($row)) return $bad;
    return ['ok' => true, 'rid' => (string) ($row['rid'] ?? ''), 'intent' => (string) ($row['intent'] ?? 'signin'), 'ret' => (string) ($row['ret'] ?? '/blog')];
}

/** Is the newsletter linked to the blog on this site (sync on + the module present)? No file is read or loaded. */
function bmr_nl_linked(): bool
{
    return bmr_config()['newsletter_sync'] && function_exists('bmr_nl_adapter') && bmr_nl_adapter() !== 'none';
}

/** the original round-2 rule, said plainly wherever someone signs up, confirms, or manages their emails. */
function bmr_lists_message(): string
{
    if (bmr_nl_linked()) return 'Signing up puts you on both the newsletter and the blog (new-post emails). You stay on each until you opt out of either, both, or neither, any time, from your dashboard. Each email\'s own unsubscribe link removes only that list.';
    return 'Signing up puts you on the blog\'s new-post emails. You stay on until you opt out, any time, from your dashboard or with the unsubscribe link in any of those emails.';
}

/**
 * The work behind bmr_request_link. Returns what happened, for the caller and the log only (never shown as such):
 * 'sent' | 'silent' (banned) | 'capped' (too many live links) | 'store' (could not save) | 'mail' (the mailer said no).
 */
function bmr_send_link(string $email, string $name, string $intent, string $ret): string
{
    if (function_exists('bmr_nl_adopt_one')) bmr_nl_adopt_one($email);        // a newsletter subscriber is already proved
    $r = bmr_find_email($email);
    if ($r && !empty($r['banned'])) { bmr_log('banned', $email); return 'silent'; }   // banned: silence (same answer outside)
    if (!$r) {
        $new = bmr_new_reader($email, $name, $intent === 'subscribe' ? 'signup' : 'signin');
        $r = bmr_change('readers', function (array &$all) use ($new, $email) {
            foreach ($all as $x) if (is_array($x) && ($x['email'] ?? '') === $email) return $x;   // raced: keep the first
            $all[$new['id']] = $new;
            return $new;
        });
        if (!$r) { bmr_log('store-readers', $email); return 'store'; }
    } elseif ($name !== '' && ($r['name'] ?? '') === '') {
        $r = bmr_update($r['id'], function (array &$x) use ($name) { $x['name'] = $name; }) ?? $r;
    }
    $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    $liveCap = false;
    $ok = bmr_change('tokens', function (array &$t) use ($token, $r, $intent, $ret, &$liveCap) {
        $now = time();
        $mine = 0;
        foreach ($t as $k => $row) {
            if (!is_array($row) || (int) ($row['exp'] ?? 0) < $now) { unset($t[$k]); continue; }
            if (($row['rid'] ?? '') === $r['id'] && !str_starts_with((string) $k, 'c|')) $mine++;
        }
        if ($mine >= 5) { $liveCap = true; return false; }                      // a handful of live links per person
        $t[bmr_hash($token)] = ['rid' => $r['id'], 'intent' => $intent, 'ret' => $ret, 'exp' => $now + BMR_LINK_TTL];
        return true;
    });
    if (!$ok) {
        if ($liveCap) { bmr_log('capped-live-links', $email); return 'capped'; }     // a fact about a KNOWN reader: stays silent outside
        bmr_log('store-tokens', $email); return 'store';
    }
    $code = bmr_code_issue($r, $intent, $ret);
    $url = bmr_url('/blog/account?t=' . rawurlencode($token));
    $site = bmr_site_name();
    $pending = ($r['status'] ?? '') !== 'active';
    if ($pending) {
        $subject = 'Confirm your email for ' . $site;
        $lead = 'Someone (we hope you) asked to join ' . $site . ' with this address. Joining is free, and you can comment. ' . bmr_lists_message();
        $button = 'Yes, confirm and sign me in';
    } else {
        $subject = 'Your sign-in code for ' . $site;
        $lead = 'Here is your code to sign in to ' . $site . '.';
        $button = 'Sign me in';
    }
    if ($code === '') bmr_log('code-not-stored', $email, 'the email goes out with the link only');
    $codeHtml = $code !== ''
        ? '<p style="margin:0 0 6px">Your code:</p><p style="margin:0 0 18px;font:bold 30px/1.2 ui-monospace,Menlo,Consolas,monospace;letter-spacing:6px">' . bmr_e($code) . '</p>'
          . '<p style="margin:0 0 14px">Type it on the page where you asked. Or press the button:</p>'
        : '';
    $html = bmr_email_shell($site, '<p style="margin:0 0 16px">' . bmr_e($lead) . '</p>' . $codeHtml
        . '<p style="margin:0 0 22px"><a href="' . bmr_e($url) . '" style="display:inline-block;background:#111;color:#fff;text-decoration:none;font-weight:bold;padding:12px 22px;border-radius:6px">' . bmr_e($button) . '</a></p>'
        . '<p style="margin:0 0 8px;color:#666;font-size:13px">' . ($code !== '' ? 'The code works for 10 minutes; the button works once, for 30 minutes. ' : 'The button works once, for 30 minutes. ')
        . 'If this was not you, ignore this message and nothing changes.</p>', $r);
    $text = $lead . "\n\n" . ($code !== '' ? 'Your code: ' . $code . " (type it on the page where you asked; it works for 10 minutes)\n\nOr " . lcfirst($button) : $button) . ': ' . $url
        . "\n\nThe link works once, for 30 minutes. If this was not you, ignore this message and nothing changes.\n\n"
        . 'Stop the blog\'s emails (only those): ' . bmr_unsub_url($r) . "\n";
    $m = bmr_mail($email, $subject, $html, $text, bmr_unsub_headers($r), 'blog-signin');
    if (empty($m['ok'])) { bmr_log('mail-failed', $email, (string) ($m['why'] ?? '')); return 'mail'; }
    return 'sent';
}

/** Look at a link without using it (the GET page). Returns ['ok', 'reader', 'intent'] or ok=false. */
function bmr_peek_link(string $token): array
{
    if (!preg_match('/\A[A-Za-z0-9_-]{40,60}\z/', $token)) return ['ok' => false];
    $row = bmr_read('tokens')[bmr_hash($token)] ?? null;
    if (!is_array($row) || (int) ($row['exp'] ?? 0) < time()) return ['ok' => false];
    $r = bmr_get((string) ($row['rid'] ?? ''));
    if (!$r || !empty($r['banned'])) return ['ok' => false];
    return ['ok' => true, 'reader' => $r, 'intent' => (string) ($row['intent'] ?? 'signin'), 'ret' => (string) ($row['ret'] ?? '/blog')];
}

/**
 * The reader proved their address (a code or a link): confirm a pending reader (double opt-in done), sign in,
 * and on a 'subscribe' box turn blog emails back on. The NEWSLETTER is joined only on the FIRST confirmation:
 * an existing reader who left the newsletter is never put back on it by signing in or by the blog's sign-up box
 * (each list is left on its own; the dashboard turns the newsletter back on).
 * Returns ['ok', 'reader', 'first'] (first: newly confirmed, or blog emails turned back on).
 */
function bmr_activate(string $rid, string $intent): array
{
    $first = false; $confirmed = false;
    $r = bmr_update($rid, function (array &$x) use ($intent, &$first, &$confirmed) {
        if (!empty($x['banned'])) return;
        $now = bmr_now();
        if (($x['status'] ?? '') !== 'active') { $x['status'] = 'active'; $x['confirmed_at'] = $now; $x['subscribed'] = true; $x['unsubscribed_at'] = null; $first = $confirmed = true; }
        elseif ($intent === 'subscribe' && empty($x['subscribed'])) { $x['subscribed'] = true; $x['unsubscribed_at'] = null; $first = true; }
        $x['last_signin_at'] = $now;
    });
    if (!$r || !empty($r['banned']) || ($r['status'] ?? '') !== 'active') return ['ok' => false];
    if ($first) bmr_change('removed', function (array &$d) use ($r) { unset($d[bmr_hash((string) $r['email'])]); return true; });
    if ($confirmed && function_exists('bmr_nl_on_confirm')) bmr_nl_on_confirm($r);   // blog → newsletter (their own new consent)
    bmr_issue_session($r);
    return ['ok' => true, 'reader' => $r, 'first' => $first];
}

/** Use a link (POST only): single use, 30 minutes. */
function bmr_consume_link(string $token, string $ip): array
{
    $bad = ['ok' => false, 'error' => 'This link has expired or was already used. Ask for a new one.'];
    if (bmr_rate_hit('use_net', bmr_net($ip), 30, 3600)) return ['ok' => false, 'error' => 'Too many tries. Please wait a while and try again.'];
    if (!preg_match('/\A[A-Za-z0-9_-]{40,60}\z/', $token)) return $bad;
    $row = bmr_change('tokens', function (array &$t) use ($token) {
        $k = bmr_hash($token);
        $row = $t[$k] ?? null;
        unset($t[$k]);                                                   // single use, even when expired
        return $row;
    });
    if (!is_array($row) || (int) ($row['exp'] ?? 0) < time()) return $bad;
    $a = bmr_activate((string) $row['rid'], (string) ($row['intent'] ?? 'signin'));
    if (empty($a['ok'])) return $bad;
    return ['ok' => true, 'reader' => $a['reader'], 'first' => $a['first'], 'ret' => bmr_safe_path($row['ret'] ?? '/blog')];
}

/**
 * Use a code typed into the page (POST only, through bmr_api 'verify'). One answer for every failure (wrong,
 * expired, used, unknown address, banned); 5 wrong codes kill it; limits per network, per address and per IP.
 */
function bmr_verify_code(string $email, string $code, string $ip): array
{
    $t0 = microtime(true);
    $email = bmr_email_norm($email);
    $code = (string) preg_replace('/\s+/', '', $code);
    $bad = ['ok' => false, 'error' => 'That code did not work. Check it, or ask for a new one.', 'code' => 400];
    if (!bmr_identity_on()) return ['ok' => false, 'error' => 'Sign-in is not open on this site.', 'code' => 404];
    if (!bmr_email_ok($email) || !preg_match('/\A\d{6}\z/', $code)) return $bad;
    if (bmr_rate_hit('code_net', bmr_net($ip), 30, 3600) || bmr_rate_hit('code_to', $email, 10, 3600)) return ['ok' => false, 'error' => 'Too many tries. Please wait a while and ask for a new code.', 'code' => 429];
    $c = bmr_code_check($email, $code, $ip);
    if (empty($c['ok'])) { bmr_pad($t0, 0.4); return ['ok' => false, 'error' => (string) ($c['error'] ?? $bad['error']), 'code' => (int) ($c['code'] ?? 400)]; }
    $r = bmr_get($c['rid']);
    if (!$r || ($r['email'] ?? '') !== $email) return $bad;
    $a = bmr_activate($c['rid'], $c['intent']);
    if (empty($a['ok'])) return $bad;
    return ['ok' => true, 'reader' => $a['reader'], 'first' => $a['first'], 'ret' => bmr_safe_path($c['ret'])];
}

/* ══════════════════════════════════════════════════════════════════════
 * Unsubscribe (every email carries it)
 * ═══════════════════════════════════════════════════════════════════ */

/** $list: 'blog' (new-post emails, the default) | 'replies'. */
function bmr_unsub_url(array $r, string $list = 'blog'): string
{
    return bmr_url('/blog/unsubscribe?u=' . rawurlencode((string) $r['id']) . '&x=' . rawurlencode((string) ($r['unsub_key'] ?? '')) . ($list === 'replies' ? '&l=replies' : ''));
}

function bmr_unsub_headers(array $r, string $list = 'blog'): array
{
    return ['List-Unsubscribe' => '<' . bmr_unsub_url($r, $list) . '>', 'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click'];
}

function bmr_unsub_lookup(string $rid, string $key): ?array
{
    if (!preg_match('/\Ar_[a-f0-9]{16}\z/', $rid) || !preg_match('/\A[a-f0-9]{32}\z/', $key)) return null;
    $r = bmr_get($rid);
    return ($r && hash_equals((string) ($r['unsub_key'] ?? ''), $key)) ? $r : null;
}

/**
 * Stop the BLOG's emails (new posts) and nothing else. The key is the proof; POST only. The newsletter has its own
 * unsubscribe link in every newsletter email and its own toggle on the dashboard.
 */
function bmr_unsubscribe(string $rid, string $key, string $list = 'blog'): array
{
    $r = bmr_unsub_lookup($rid, $key);
    if (!$r) return ['ok' => false, 'error' => 'This unsubscribe link is not valid any more.'];
    if ($list === 'replies') {                                                  // reply emails only
        bmr_update($rid, function (array &$x) { $x['reply_mail'] = false; });
        return ['ok' => true];
    }
    bmr_update($rid, function (array &$x) { if (!empty($x['subscribed']) || ($x['status'] ?? '') === 'pending') { $x['subscribed'] = false; $x['unsubscribed_at'] = bmr_now(); } });
    return ['ok' => true];
}

/* ══════════════════════════════════════════════════════════════════════
 * Mail — ONE way out, so tests can stub it and nothing else sends
 * ═══════════════════════════════════════════════════════════════════ */

function bmr_e($s): string { return htmlspecialchars((string) $s, ENT_QUOTES | ENT_HTML5, 'UTF-8'); }

/** A plain, light email body that reads well in any client; the unsubscribe line is always at the foot. */
function bmr_email_shell(string $site, string $inner, ?array $reader): string
{
    $foot = $reader ? '<p style="margin:22px 0 0;color:#888;font-size:12px">You get this because this address joined the blog on ' . bmr_e($site) . ' (always free). '
        . '<a href="' . bmr_e(bmr_unsub_url($reader)) . '" style="color:#888">Unsubscribe from the blog\'s emails</a> (only those: the newsletter has its own link). '
        . 'Manage both: <a href="' . bmr_e(bmr_url('/blog/account')) . '" style="color:#888">your dashboard</a>.</p>' : '';
    return '<!doctype html><html><body style="margin:0;background:#f4f4f4"><div style="max-width:560px;margin:0 auto;padding:28px 22px;background:#fff;font:16px/1.55 -apple-system,Segoe UI,Roboto,sans-serif;color:#222">'
        . '<p style="margin:0 0 18px;font-weight:bold;font-size:18px">' . bmr_e($site) . '</p>' . $inner . $foot . '</div></body></html>';
}

/**
 * Send one message. Order: the test stub ($GLOBALS['BM_MAILER']); the Newsletter's sender when it is ready (it
 * carries List-Unsubscribe headers through Amazon SES); else the site's own mailer (admin/includes/mail.php).
 * Never throws; returns ['ok'=>bool,'why'=>…].
 */
function bmr_mail(string $to, string $subject, string $html, string $text, array $headers = [], string $tag = 'blog'): array
{
    $subject = str_replace(["\r", "\n"], ' ', $subject);
    if (!bmr_email_ok($to)) return ['ok' => false, 'why' => 'bad address'];
    if (isset($GLOBALS['BM_MAILER']) && is_callable($GLOBALS['BM_MAILER'])) {
        return (array) ($GLOBALS['BM_MAILER'])($to, $subject, $html, $text, $headers, $tag);
    }
    if (!empty($GLOBALS['BM_MAIL_OFF'])) return ['ok' => false, 'why' => 'mail is off (test)'];
    try {
        if (function_exists('bmr_nl_ready') && bmr_nl_ready() && function_exists('nl_send_one')) {
            $r = nl_send_one($to, $subject, $html, $text, $headers, $tag);
            if (!empty($r['ok'])) return ['ok' => true, 'via' => 'newsletter'];
        }
        $lib = sb_site_root() . '/admin/includes/mail.php';
        if (is_file($lib)) {
            require_once $lib;
            if (function_exists('luminal_send_mail')) {
                $r = luminal_send_mail($to, $subject, $html, $text, ['tag' => $tag]);
                return ['ok' => !empty($r['ok']), 'via' => 'site', 'why' => (string) ($r['error'] ?? '')];
            }
        }
    } catch (\Throwable $e) {
        error_log('[BlogManager mail] ' . $e->getMessage());
        return ['ok' => false, 'why' => 'error'];
    }
    return ['ok' => false, 'why' => 'no mailer on this site'];
}

/* ══════════════════════════════════════════════════════════════════════
 * Admin helpers (Readers tab)
 * ═══════════════════════════════════════════════════════════════════ */

/** Rows for the Readers tab (no unsub keys, no tokens). */
function bmr_admin_list(): array
{
    $counts = function_exists('bmc_counts_by_reader') ? bmc_counts_by_reader() : [];
    $out = [];
    foreach (bmr_all() as $r) {
        if (!is_array($r)) continue;
        $out[] = ['id' => $r['id'], 'email' => $r['email'], 'name' => (string) ($r['name'] ?? ''), 'status' => (string) ($r['status'] ?? ''),
                  'subscribed' => !empty($r['subscribed']), 'banned' => !empty($r['banned']), 'source' => (string) ($r['source'] ?? ''),
                  'created_at' => (string) ($r['created_at'] ?? ''), 'confirmed_at' => (string) ($r['confirmed_at'] ?? ''),
                  'comments' => (int) ($counts[$r['id']] ?? 0)];
    }
    usort($out, fn($a, $b) => strcmp($b['created_at'], $a['created_at']));
    return $out;
}

/** A CSV cell that a spreadsheet will never run as a formula. */
function bmr_csv_cell($v): string
{
    $v = str_replace(["\r", "\n"], ' ', (string) $v);
    if ($v !== '' && strpbrk($v[0], "=+-@\t") !== false) $v = "'" . $v;
    return '"' . str_replace('"', '""', $v) . '"';
}

function bmr_export_csv(): string
{
    $cols = ['id', 'email', 'name', 'status', 'subscribed', 'banned', 'source', 'created_at', 'confirmed_at', 'comments'];
    $csv = implode(',', $cols) . "\r\n";
    foreach (bmr_admin_list() as $r) {
        $r['subscribed'] = $r['subscribed'] ? 'yes' : 'no';
        $r['banned'] = $r['banned'] ? 'yes' : 'no';
        $csv .= implode(',', array_map(fn($c) => bmr_csv_cell($r[$c] ?? ''), $cols)) . "\r\n";
    }
    return $csv;
}

/** Remove a reader from the BLOG (never the newsletter): record, live links and codes, comments, reactions; remembered (hashed) so the newsletter sync does not re-add them. */
function bmr_remove(string $rid): bool
{
    $r = bmr_get($rid);
    if (!$r) return false;
    bmr_change('readers', function (array &$all) use ($rid) { unset($all[$rid]); return true; });
    bmr_change('tokens', function (array &$t) use ($rid) { foreach ($t as $k => $row) if (($row['rid'] ?? '') === $rid) unset($t[$k]); return true; });
    bmr_change('removed', function (array &$d) use ($r) { $d[bmr_hash((string) $r['email'])] = bmr_now(); return true; });
    if (function_exists('bmc_delete_by_reader')) bmc_delete_by_reader($rid);
    if (function_exists('bmc_purge_reactions')) bmc_purge_reactions($rid);
    if (($GLOBALS['BMR_ME']['id'] ?? '') === $rid) $GLOBALS['BMR_ME'] = null;
    return true;
}

/** Ban or un-ban. A ban also signs them out everywhere (cookie version bump). */
function bmr_set_ban(string $rid, bool $ban): ?array
{
    return bmr_update($rid, function (array &$x) use ($ban) {
        $x['banned'] = $ban;
        $x['banned_at'] = $ban ? bmr_now() : null;
        if ($ban) $x['ver'] = (int) ($x['ver'] ?? 1) + 1;
    });
}

require_once __DIR__ . '/newsletter_bridge.php';
