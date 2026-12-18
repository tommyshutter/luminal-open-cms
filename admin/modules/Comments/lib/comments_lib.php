<?php
/**
 * Luminal CMS — Comments: member comments anywhere on a site
 * @file /admin/modules/Comments/lib/comments_lib.php
 *
 * "visitor comments, subscribers only; on every article on every site AND in Luminal Open; built to sit
 * beside SiteBlog but a separate module, insertable anywhere as [[comments allow="member-only"]], each comment tied to
 * the page/stack/block it lives in. Our OWN, not Disqus. Sane: good spam filtering, real threading, LISTSERV-grade."
 *
 * This module is the "anywhere" layer. The engine stays in BlogManager (lib/comments.php + lib/readers.php): ONE
 * store, ONE moderation queue, ONE ban list and ONE member identity (6-digit emailed code or one-time link; the first
 * confirmation joins the blog list and the newsletter when linked = a subscriber) for posts, podcast episodes,
 * articles and every [[comments]] thread. Nothing here talks to a hub or another server (Luminal Open safe).
 *
 * What lives here:
 *   - the switches (admin/data/Comments/config.json): enabled, articles (an automatic thread under every article),
 *     pages ([[comments]] shortcodes), reply emails, the time trap, reply depth, a word list, the owner address
 *   - the [[comments]] thread key:  cm--p.<page>.<id>  a thread on one page (the default)
 *                                   cm--b.<id>         scope="block": one thread that follows a stack/block anywhere
 *     <page> is the address path (/ = home); <id> is the id="" attribute, else c1, c2… in page order (counting only
 *     the [[comments]] without an id, so naming one never renumbers the others).
 *   - the thread register (admin/data/Comments/threads.json): page, title, open/closed. A thread is registered by
 *     its FIRST comment, which must carry the signature the shortcode printed (HMAC over key|path|title with the
 *     readers key): nobody can create threads at made-up keys.
 *   - the admin page (Comments.php + api.php): queue, settings, threads.
 *
 * Data never lives in the module folder (deploys replace it): SITE_ROOT/admin/data/Comments/.
 *
 * Developed for & licensed to Brightborn Group for Luminal CMS by Tim Morgan & Morphient AI
 */
declare(strict_types=1);

const CMT_DEPTH_MAX = 6;

function cmt_root(): string
{
    if (function_exists('sb_site_root')) return sb_site_root();
    if (!empty($GLOBALS['SB_SITE_ROOT'])) return rtrim((string) $GLOBALS['SB_SITE_ROOT'], '/');
    return defined('SITE_ROOT') ? rtrim((string) SITE_ROOT, '/') : dirname(__DIR__, 4);
}

function cmt_dir(): string { return cmt_root() . '/admin/data/Comments'; }

function cmt_read(string $name): array
{
    $f = cmt_dir() . '/' . $name . '.json';
    if (!is_file($f)) return [];
    $d = json_decode((string) @file_get_contents($f), true);
    return is_array($d) ? $d : [];
}

/** $fn(array &$data) on <name>.json under the module lock; atomic write. A file that is there but unreadable is never
 *  replaced (null). */
function cmt_change(string $name, callable $fn)
{
    $dir = cmt_dir();
    if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) return null;
    $lk = @fopen($dir . '/.lock', 'c');
    if (!$lk || !flock($lk, LOCK_EX)) return null;
    try {
        $f = $dir . '/' . $name . '.json';
        $data = [];
        if (is_file($f)) { $data = json_decode((string) @file_get_contents($f), true); if (!is_array($data)) return null; }
        $ret = $fn($data);
        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false) return null;
        $tmp = $f . '.tmp-' . bin2hex(random_bytes(4));
        if (file_put_contents($tmp, $json, LOCK_EX) === false) { @unlink($tmp); return null; }
        @chmod($tmp, 0664);
        if (!@rename($tmp, $f)) { @unlink($tmp); return null; }
        return $ret;
    } finally { flock($lk, LOCK_UN); fclose($lk); }
}

/* ══════════════════════════════════════════════════════════════════════
 * Settings
 * ═══════════════════════════════════════════════════════════════════ */

function cmt_defaults(): array
{
    return [
        'enabled'      => true,    // the module's master switch on this site
        'articles'     => true,    // a thread under every article, on every site (default ON)
        'pages'        => true,    // [[comments]] shortcodes draw threads
        'reply_notify' => true,    // email the person who was answered (once per approved reply)
        'notify_held'  => true,    // email the owner when a comment waits for approval
        'owner_email'  => '',      // '' = the site's contact email (Site Settings)
        'min_seconds'  => 4,       // the time trap: a composer open for less is refused
        'max_depth'    => 4,       // reply levels shown as written (1 = flat, no replies)
        'blocklist'    => [],      // words that hold a comment for review
    ];
}

function cmt_config(): array
{
    static $memo = null;
    if ($memo !== null && empty($GLOBALS['SB_NO_MEMO']) && empty($GLOBALS['CMT_NO_MEMO'])) return $memo;
    return $memo = cmt_normalise(cmt_read('config'));
}

/** Any stored array → a clean config (unknown keys dropped, ranges clamped). */
function cmt_normalise(array $c): array
{
    $d = cmt_defaults();
    $out = [];
    foreach (['enabled', 'articles', 'pages', 'reply_notify', 'notify_held'] as $k) $out[$k] = array_key_exists($k, $c) ? ($c[$k] === true || $c[$k] === 1 || $c[$k] === '1' || $c[$k] === 'true') : $d[$k];
    $e = strtolower(trim((string) ($c['owner_email'] ?? '')));
    $out['owner_email'] = ($e !== '' && filter_var($e, FILTER_VALIDATE_EMAIL) && !preg_match('/[\r\n<>"]/', $e)) ? $e : '';
    $out['min_seconds'] = max(0, min(60, (int) ($c['min_seconds'] ?? $d['min_seconds'])));
    $out['max_depth'] = max(1, min(CMT_DEPTH_MAX, (int) ($c['max_depth'] ?? $d['max_depth'])));
    $words = $c['blocklist'] ?? [];
    if (is_string($words)) $words = preg_split('/[\r\n,]+/', $words) ?: [];
    $clean = [];
    foreach ((array) $words as $w) {
        $w = trim(preg_replace('/\s+/u', ' ', strip_tags((string) $w)) ?? '');
        if ($w !== '' && mb_strlen($w) >= 3 && mb_strlen($w) <= 60) $clean[mb_strtolower($w)] = true;
        if (count($clean) >= 200) break;
    }
    $out['blocklist'] = array_keys($clean);
    return $out;
}

/** Save a partial change (admin api). Returns the new config, or null when it could not be saved. */
function cmt_save_config(array $in): ?array
{
    $ok = cmt_change('config', function (array &$c) use ($in) {
        $c = cmt_normalise(array_merge(cmt_normalise($c), array_intersect_key($in, cmt_defaults())));
        return true;
    });
    $GLOBALS['CMT_NO_MEMO'] = true;
    $c = cmt_config();
    unset($GLOBALS['CMT_NO_MEMO']);
    return $ok ? $c : null;
}

function cmt_enabled(): bool { return cmt_config()['enabled']; }
function cmt_articles_on(): bool { $c = cmt_config(); return $c['enabled'] && $c['articles']; }
function cmt_pages_on(): bool { $c = cmt_config(); return $c['enabled'] && $c['pages']; }

/** Where the owner hears about held comments: the setting, else the site's contact email. '' = nobody. */
function cmt_owner_address(): string
{
    $c = cmt_config();
    if (!$c['notify_held']) return '';
    if ($c['owner_email'] !== '') return $c['owner_email'];
    $f = cmt_root() . '/admin/data/site-settings.json';
    $ss = is_file($f) ? json_decode((string) @file_get_contents($f), true) : null;
    $e = is_array($ss) ? strtolower(trim((string) ($ss['contact_email'] ?? $ss['email'] ?? ''))) : '';
    return ($e !== '' && filter_var($e, FILTER_VALIDATE_EMAIL) && !preg_match('/[\r\n<>"]/', $e)) ? $e : '';
}

/* ══════════════════════════════════════════════════════════════════════
 * Thread keys and signatures
 * ═══════════════════════════════════════════════════════════════════ */

/** An address path → the <page> part of a key: '/' → home, '/Shows/2026/' → shows-2026; long ones end in a hash. */
function cmt_page_slug(string $path): string
{
    $p = (string) parse_url($path, PHP_URL_PATH);
    $p = strtolower(trim(rawurldecode($p), '/'));
    if ($p === '' || $p === 'index.php') return 'home';
    $s = trim((string) preg_replace('/[^a-z0-9]+/', '-', $p), '-');
    if ($s === '') $s = 'p-' . substr(hash('sha256', $p), 0, 10);
    if (strlen($s) > 100) $s = rtrim(substr($s, 0, 89), '-') . '-' . substr(hash('sha256', $p), 0, 10);
    return $s;
}

/** An id="" attribute → the <id> part ('' when nothing usable is left). */
function cmt_id_slug($id): string
{
    $s = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower(trim((string) $id))), '-');
    return substr($s, 0, 40) === '' ? '' : rtrim(substr($s, 0, 40), '-');
}

/** The thread key for a shortcode. scope: page (default) | block (needs an id; else it falls back to the page). */
function cmt_key(string $path, string $id, string $scope, int $ordinal): string
{
    $id = cmt_id_slug($id);
    if ($scope === 'block' && $id !== '') return 'cm--b.' . $id;
    return 'cm--p.' . cmt_page_slug($path) . '.' . ($id !== '' ? $id : 'c' . max(1, $ordinal));
}

/** The signing key: derived from the readers key (one secret file per site, minted on first use). */
function cmt_secret(bool $create): string
{
    if (!function_exists('bmr_secret')) return '';
    $k = bmr_secret($create);
    return $k === '' ? '' : hash_hmac('sha256', 'comments-module-thread-v1', $k);
}

function cmt_sign(string $key, string $path, string $title, bool $create = true): string
{
    $s = cmt_secret($create);
    return $s === '' ? '' : substr(hash_hmac('sha256', $key . '|' . $path . '|' . $title, $s), 0, 40);
}

/**
 * The first comment on a [[comments]] thread proves where it lives: the signature the shortcode printed. A good one
 * registers the thread (first page, title) or adds the page to a block thread's list. A thread an admin turned
 * off refuses. Returns true when the comment may go on.
 */
function cmt_claim(string $key, string $sig, string $path, string $title): bool
{
    if (!cmt_pages_on() || !function_exists('bmc_key_ok') || !bmc_key_ok($key) || !str_starts_with($key, 'cm--')) return false;
    if (!preg_match('/\A[a-f0-9]{40}\z/', $sig)) return false;
    $good = cmt_sign($key, $path, $title, false);
    if ($good === '' || !hash_equals($good, $sig)) return false;
    $path = function_exists('bmr_safe_path') ? bmr_safe_path($path, '/') : '/';
    $title = mb_substr(trim($title), 0, 120);
    $res = cmt_change('threads', function (array &$all) use ($key, $path, $title) {
        $t = $all[$key] ?? null;
        if (!is_array($t)) {
            if (count($all) >= 5000) return false;
            $all[$key] = ['page' => $path, 'title' => $title, 'scope' => str_starts_with($key, 'cm--b.') ? 'block' : 'page', 'state' => 'open', 'created_at' => gmdate('Y-m-d\TH:i:s\Z'), 'pages' => [$path]];
            return true;
        }
        if (($t['state'] ?? 'open') === 'off') return false;
        $pages = array_values(array_unique(array_merge((array) ($t['pages'] ?? []), [$path])));
        $all[$key]['pages'] = array_slice($pages, -10);
        if (($t['title'] ?? '') === '' && $title !== '') $all[$key]['title'] = $title;
        return true;
    });
    return $res === true;
}

/** bmc_target() for a cm-- key: ['type'=>'page','title','state','url','tier'] or null (module or pages off). */
function cmt_target(string $key): ?array
{
    if (!cmt_pages_on()) return null;
    $t = cmt_read('threads')[$key] ?? null;
    $state = is_array($t) ? (string) ($t['state'] ?? 'open') : 'open';
    if (!in_array($state, ['open', 'closed', 'off'], true)) $state = 'open';
    return ['type' => 'page', 'title' => is_array($t) ? (string) ($t['title'] ?? '') : '', 'state' => $state, 'url' => is_array($t) ? (string) ($t['page'] ?? '') : '', 'tier' => 'open'];
}

/** bmc_thread_info() for a cm-- key. */
function cmt_thread_info(string $key): array
{
    $t = cmt_read('threads')[$key] ?? null;
    $page = is_array($t) ? (string) ($t['page'] ?? '') : '';
    $title = is_array($t) ? trim((string) ($t['title'] ?? '')) : '';
    $name = $title !== '' ? $title : ($page !== '' ? $page : $key);
    return ['title' => 'Page: ' . $name, 'label' => 'Page: ' . $name, 'url' => $page, 'live' => is_array($t) && ($t['state'] ?? 'open') !== 'off'];
}

/** Every registered thread for the admin: key => row (+ counts). */
function cmt_threads(): array
{
    $out = [];
    foreach (cmt_read('threads') as $k => $t) {
        if (!is_array($t) || !is_string($k)) continue;
        $n = ['approved' => 0, 'pending' => 0];
        if (function_exists('bmc_load')) foreach (bmc_load($k) as $c) { $s = $c['status'] ?? ''; if (isset($n[$s])) $n[$s]++; }
        $out[] = ['key' => $k, 'page' => (string) ($t['page'] ?? ''), 'title' => (string) ($t['title'] ?? ''), 'scope' => (string) ($t['scope'] ?? 'page'),
                  'state' => (string) ($t['state'] ?? 'open'), 'pages' => array_values((array) ($t['pages'] ?? [])), 'created_at' => (string) ($t['created_at'] ?? ''),
                  'approved' => $n['approved'], 'pending' => $n['pending']];
    }
    usort($out, fn($a, $b) => strcmp($b['created_at'], $a['created_at']));
    return $out;
}

/** open | closed (shown, no new comments) | off (hidden) for one registered thread. */
function cmt_set_thread_state(string $key, string $state): bool
{
    if (!in_array($state, ['open', 'closed', 'off'], true)) return false;
    return cmt_change('threads', function (array &$all) use ($key, $state) {
        if (!isset($all[$key]) || !is_array($all[$key])) return false;
        $all[$key]['state'] = $state;
        return true;
    }) === true;
}

/* ══════════════════════════════════════════════════════════════════════
 * The shortcode
 * ═══════════════════════════════════════════════════════════════════ */

/** The address path of this request ('/' when there is none). */
function cmt_request_path(): string
{
    $p = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
    return $p === '' ? '/' : $p;
}

/** Load the engine (BlogManager's reader side). false when BlogManager is not installed or its engine is off. */
function cmt_engine(): bool
{
    $render = cmt_root() . '/admin/modules/BlogManager/lib/render.php';
    if (!function_exists('bm_readers_lib')) { if (!is_file($render)) return false; require_once $render; }
    return function_exists('bm_readers_lib') && bm_readers_lib() && function_exists('bm_engine_on') && bm_engine_on();
}

/**
 * [[comments allow="member-only" id="…" scope="page|block" title="…"]]
 * allow: member-only (the default, and the only kind in v1: members sign in with an emailed code; there are no
 * anonymous comments). '' when the module, its shortcode switch or the engine is off. In the admin (shortcode
 * previews, the page editor) it shows a placeholder instead of a live thread.
 */
function cmt_shortcode(array $attrs = []): string
{
    $path = cmt_request_path();
    if (preg_match('#^/admin(/|$)#', $path)) {
        return '<div class="cmt-ph" style="padding:14px;border:1px dashed currentColor;border-radius:10px;opacity:.8">Comments (members only) appear here on the live page.</div>';
    }
    if (!cmt_engine() || !cmt_pages_on()) return '';
    static $ord = [];
    $id = (string) ($attrs['id'] ?? '');
    $scope = strtolower((string) ($attrs['scope'] ?? 'page')) === 'block' ? 'block' : 'page';
    $heading = trim(strip_tags((string) ($attrs['title'] ?? $attrs['heading'] ?? ''))) ?: 'Comments';
    $heading = mb_substr($heading, 0, 80);

    /* on an article or blog post page, a [[comments]] with no id IS that page's own thread (never two threads) */
    if (cmt_id_slug($id) === '' && preg_match('#^/(?:blog|articles?)/([a-z0-9][a-z0-9_-]{0,149})/?$#', $path, $m)) {
        foreach ([$m[1], function_exists('bmc_article_key') ? bmc_article_key($m[1]) : ''] as $k) {
            if ($k === '' || !bmc_key_ok($k)) continue;
            $t = bmc_target($k);
            if ($t && $t['state'] !== 'off') return bmr_comments_html($k, $heading);
        }
    }

    $pslug = cmt_page_slug($path);
    if (cmt_id_slug($id) === '') $ord[$pslug] = ($ord[$pslug] ?? 0) + 1;   // c1, c2… count only the threads without an id
    $key = cmt_key($path, $id, $scope, $ord[$pslug] ?? 1);
    if (!bmc_key_ok($key)) return '';
    $title = '';
    $pd = $GLOBALS['PAGE_DATA'] ?? null;
    if (is_array($pd)) $title = trim(strip_tags((string) ($pd['title'] ?? $pd['page_title'] ?? '')));
    if ($title === '') $title = $path === '/' ? 'Home' : $path;
    $title = mb_substr($title, 0, 120);
    $tpath = function_exists('bmr_safe_path') ? bmr_safe_path($path, '/') : '/';
    $sig = cmt_sign($key, $tpath, $title, true);
    if ($sig === '') return '';
    return bmr_comments_html($key, $heading, ['tsig' => $sig, 'tpath' => $tpath, 'ttitle' => $title]);
}
