<?php
/**
 * Which articles are drafts, for the page routes.
 *
 * A draft article can have a page file of the same name.
 * Draft = article.php's own test: neither "published" nor "is_published" is set.
 *
 * Loaded only where site-settings.json says "hide_draft_pages": true. articles.json is read once per change:
 * an ordinary request does one stat() of it and reads
 * a small list, admin/data/caches/article-drafts.json. A site without the store does the stat() and stops.
 */
declare(strict_types=1);

if (!defined('SITE_ROOT')) { http_response_code(404); exit; }

/** @return array<string,bool> draft slugs (lower case) as keys */
function lum_article_drafts(): array {
    static $out = null;
    if ($out !== null) return $out;
    $src = SITE_ROOT . '/admin/data/ArticlesManager/articles.json';
    $st  = is_file($src) ? @stat($src) : false;
    if (!$st) return $out = [];
    $sig   = $st['mtime'] . '-' . $st['ctime'] . '-' . $st['size'] . '-' . $st['ino'];
    $file  = SITE_ROOT . '/admin/data/caches/article-drafts.json';
    $cache = is_file($file) ? json_decode((string)@file_get_contents($file), true) : null;
    $known = is_array($cache) && is_array($cache['drafts'] ?? null) ? $cache['drafts'] : null;
    if ($known !== null && ($cache['sig'] ?? '') === $sig) return $out = array_fill_keys($known, true);

    $d = json_decode((string)@file_get_contents($src), true);
    if (!is_array($d)) return $out = array_fill_keys($known ?? [], true);   // unreadable: the last known list
    $seen = [];
    foreach ((array)($d['articles'] ?? $d) as $a) {
        if (!is_array($a) || !is_string($a['slug'] ?? null) || $a['slug'] === '') continue;
        $s = strtolower($a['slug']);
        if (!isset($seen[$s])) $seen[$s] = empty($a['published']) && empty($a['is_published']);   // the first record counts, as in ArticleStore
    }
    $drafts = array_map('strval', array_keys(array_filter($seen)));
    // A file changed within the last 2 s could change again under the same stamp: use it, do not remember it.
    if (max($st['mtime'], $st['ctime']) < time() - 2) {
        $dir = dirname($file);
        if (!is_dir($dir)) @mkdir($dir, 0775, true);
        $tmp = $file . '.' . getmypid() . '.tmp';
        if (@file_put_contents($tmp, json_encode(['sig' => $sig, 'drafts' => $drafts])) === false || !@rename($tmp, $file)) @unlink($tmp);
    }
    return $out = array_fill_keys($drafts, true);
}

/** Is this page the page copy of a draft article? Never for the home page, a moved page, or a slug with no page file. */
function lum_page_is_draft(string $slug): bool {
    if ($slug === '' || $slug === 'home' || !isset(lum_article_drafts()[$slug])) return false;
    $pf = SITE_ROOT . '/admin/data/pages/' . $slug . '/' . $slug . '.json';
    if (!is_file($pf)) return false;
    $ss   = json_decode((string)@file_get_contents(SITE_ROOT . '/admin/data/site-settings.json'), true);
    $home = is_array($ss) ? (string)(($ss['home_page_slug'] ?? '') ?: ($ss['home'] ?? '')) : '';
    if (preg_replace('/[^a-z0-9_\-]/', '', strtolower(trim($home))) === $slug) return false;
    $pj = json_decode((string)@file_get_contents($pf), true);
    return !(is_array($pj) && !empty($pj['redirect_to']));
}

/** The current session may open the Articles Manager (its guard, plus: account active, has CMS access). */
function lum_draft_viewer(): bool {
    if (empty($_SESSION['user_id']) && empty($_SESSION['admin_logged_in'])) return false;   // visitors, members, clients: no admin code loaded
    $guard = SITE_ROOT . '/admin/modules/UserManager/guard.php';
    if (!is_file($guard)) return false;
    try {
        require_once $guard;                                    // auth.php also enforces the two-step sign-in
        if (!guard_is_authenticated()) return false;
        $g = guard_user() ?? [];
        if (in_array((string)($g['luminal_role'] ?? ''), ['', 'guest', 'client', 'member'], true)) return false;
        if (!empty($_SESSION['user_id']) && !empty($_SESSION['user_role'])) {
            $u = findUserById((string)$_SESSION['user_id']);
            return $u && ($u['status'] ?? '') === 'active' && (!function_exists('has_cms_access') || has_cms_access($u));
        }
        return ($_SESSION['admin_logged_in'] ?? null) === true;
    } catch (\Throwable $e) {
        error_log('article drafts: ' . $e->getMessage());
        return false;
    }
}
