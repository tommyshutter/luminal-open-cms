<?php
/**
 * Luminal CMS — BlogManager 2.0: comments on blog posts and podcast episodes
 * @file /admin/modules/BlogManager/lib/comments.php
 *
 * Developed for & licensed to Brightborn Group for Luminal CMS by Tim Morgan & Morphient AI
 *
 * Phase 3 of PLAN, after SiteBlogComments.php (comment state off/closed/open, the post's own
 * allow_comments, first-post moderation, throttle, duplicate and link signals, shadow ban, owner notice),
 * trimmed: plain text only (stored as typed, escaped on output, links nofollow ugc), no replies or edits.
 * Round 2: emoji are kept whole in comments and names (bmr_strip_invisible keeps ZWJ sequences, skin
 * tones and flags; only invisible / direction characters go), and members react to a comment with one emoji from
 * a small closed set (BMC_REACTIONS, the original sb_react_comment rule: one reaction per member per comment, picking
 * another moves it, picking the same one takes it back). Reactions are stored as HMACs of the reader id
 * ("rx": {emoji: [hash, …]}), never the id or an address, and only counts reach the page.
 *
 * Threads: SITE_ROOT/admin/data/BlogManager/comments/<key>.json — <key> is a post slug (the engine's
 * sb_move_comments()/sb_delete_comments() already keep it with its post), or "ep--<16 hex>" for a podcast
 * episode (the episode id, sha256(guid)[0:16]; a post slug can never contain "--"), or "art--<article slug>"
 * for an ArticlesManager article. One store,
 * one moderation queue, one ban list: an article thread is a third kind of key beside posts and episodes, so every
 * existing thread file is read exactly as before and nothing is migrated.
 *
 * Who may comment: a signed-in, confirmed reader (lib/readers.php). Site switch comments_enabled is the master;
 * a post's allow_comments (null = site setting, open, closed = shown but no new ones, off) narrows it; episode
 * threads follow podcast_comments; article threads follow article_comments (default off, and off whenever readers or
 * comments are off). Moderation: 'first' (default: a reader's first comment waits for approval),
 * 'all', or 'none'. Over 2 links, or the same text twice → held. A banned reader's comment is accepted on
 * screen and dropped.
 *
 * one store, one queue, one ban list, one member identity for every comment
 * on the site. This file stays the engine; admin/modules/Comments is the "anywhere" layer on top of it.
 *  - Replies: a comment may carry "parent" (the id of an approved comment in the same thread). A record without it is
 *    top-level, so every thread file written before reads exactly as before (no migration). Depth is capped at
 *    BMC_MAX_DEPTH: a reply to a comment that deep joins that comment's parent and keeps "re" (who it answers).
 *  - A deleted comment that still has replies becomes a tombstone (status "removed", no text, no name, no reader) so
 *    the conversation under it keeps its place; tombstones with no replies left are pruned.
 *  - A fourth thread kind, "cm--…" (Comments module: [[comments]] on any page / stack / block), resolved by the module
 *    (cmt_target). Without the module such keys resolve to nothing.
 *  - Antispam beside the existing limits: a honeypot field and a signed form-time token (bmc_ft_*: too fast = refused),
 *    and content rules that HOLD for review rather than refuse (link shorteners, a site word list, shouting, long
 *    character runs); SpamGuard's random-name test on display names when admin/lib/SpamGuard.php is there.
 *  - "Someone replied to you" emails: once per reply, when it is approved, never to yourself, with a one-click
 *    unsubscribe for reply emails only (reader flag reply_mail = false).
 */
declare(strict_types=1);

require_once __DIR__ . '/readers.php';

const BMC_MAX_CHARS  = 2000;
const BMC_MAX_LINKS  = 2;
const BMC_MIN_GAP    = 20;     // seconds between two comments by one reader
const BMC_PER_HOUR   = 10;     // per reader
const BMC_THREAD_CAP = 2000;
const BMC_MAX_DEPTH  = 6;      // levels of replies kept as written (a deeper reply joins its parent's level)
const BMC_FT_MIN     = 4;      // seconds a composer must have been open before a comment is accepted
const BMC_FT_MAX     = 86400;  // ...and the token's lifetime (the page asks for a fresh one after that)
/** link shorteners hide where a link goes: a comment with one waits for review. */
const BMC_SHORTENERS = ['bit.ly', 'tinyurl.com', 'goo.gl', 't.co', 'ow.ly', 'is.gd', 'buff.ly', 'cutt.ly', 'rebrand.ly', 'shorturl.at', 'rb.gy', 'tiny.cc', 's.id', 'v.gd', 'lnkd.in'];
/** The closed reaction set (from the original SB_COMMENT_REACTIONS, the six most used). ❤️ is U+2764 U+FE0F. */
const BMC_REACTIONS  = ['👍', '❤️', '😂', '😮', '😢', '🔥'];

function bmc_dir(): string { return sb_get_data_dir() . '/comments'; }

function bmc_key_ok(string $k): bool
{
    /* art--<slug>: the article slug as article.php accepts it ([a-z0-9_-], lower case), starting with a letter or digit */
    /* cm--p.<page>.<id> | cm--b.<id> */
    return (bool) preg_match('/\A(?:[a-z0-9]+(?:-[a-z0-9]+)*|ep--[a-f0-9]{16}|art--[a-z0-9][a-z0-9_-]{0,149}|cm--(?:p\.[a-z0-9][a-z0-9-]{0,99}|b)\.[a-z0-9][a-z0-9-]{0,39})\z/', $k) && strlen($k) <= 160;
}

function bmc_is_episode(string $k): bool { return str_starts_with($k, 'ep--'); }
function bmc_is_article(string $k): bool { return str_starts_with($k, 'art--'); }
/** a Comments-module thread ([[comments]] on a page, stack or block). */
function bmc_is_page(string $k): bool { return str_starts_with($k, 'cm--'); }
/** The thread key of an article slug ('' when the slug cannot be one). */
function bmc_article_key(string $slug): string { $k = 'art--' . $slug; return bmc_key_ok($k) ? $k : ''; }
/** 'post' | 'episode' | 'article' | 'page' */
function bmc_kind(string $k): string { return bmc_is_episode($k) ? 'episode' : (bmc_is_article($k) ? 'article' : (bmc_is_page($k) ? 'page' : 'post')); }

function bmc_load(string $k): array
{
    if (!bmc_key_ok($k)) return [];
    $d = sb_read_json(bmc_dir() . '/' . $k . '.json', []);
    return array_values(array_filter($d, 'is_array'));
}

/** Change one thread under the comments lock. Returns $fn's result, or null when it could not be saved. */
function bmc_change(string $k, callable $fn)
{
    if (!bmc_key_ok($k)) return null;
    $dir = sb_ensure_dir(bmc_dir());
    $lk = @fopen($dir . '/.lock', 'c');
    if (!$lk || !flock($lk, LOCK_EX)) return null;
    try {
        $f = $dir . '/' . $k . '.json';
        $list = [];
        if (is_file($f)) { $list = json_decode((string) @file_get_contents($f), true); if (!is_array($list)) return null; }
        $ret = $fn($list);
        $list = array_values($list);
        if (!$list) { if (is_file($f)) @unlink($f); return $ret; }
        return sb_write_json($f, $list) ? $ret : null;
    } finally { flock($lk, LOCK_UN); fclose($lk); }
}

/** Every thread key that has a file. */
function bmc_keys(): array
{
    $out = [];
    foreach (glob(bmc_dir() . '/*.json') ?: [] as $f) { $k = basename($f, '.json'); if (bmc_key_ok($k)) $out[] = $k; }
    return $out;
}

/* ══════════════════════════════════════════════════════════════════════
 * Podcast episodes (the id, so both features name an episode the same way)
 * ═══════════════════════════════════════════════════════════════════ */

function bmc_episode_guid(array $ep): string
{
    $guid = trim((string) ($ep['guid'] ?? ''));
    if ($guid !== '') return $guid;
    $audio = (string) ($ep['audioUrl'] ?? '');
    return $audio !== '' ? (string) preg_replace('/\.[a-z0-9]+$/i', '', basename((string) parse_url($audio, PHP_URL_PATH))) : '';
}

/** id => ['id','src','title'] for this site's episodes (admin/data/podcasts/episodes.json). */
function bmc_episodes(): array
{
    static $memo = null;
    if ($memo !== null && empty($GLOBALS['SB_NO_MEMO'])) return $memo;
    $memo = [];
    $list = sb_read_json(sb_site_root() . '/admin/data/podcasts/episodes.json', []);
    foreach ($list as $e) {
        if (!is_array($e)) continue;
        $g = bmc_episode_guid($e);
        $src = is_string($e['audioUrl'] ?? null) ? $e['audioUrl'] : '';
        if ($g === '' || $src === '') continue;
        $id = substr(hash('sha256', $g), 0, 16);
        $memo[$id] = ['id' => $id, 'src' => $src, 'title' => (string) ($e['title'] ?? 'Episode')];
    }
    return $memo;
}

/** Blog readers own episode threads on this site (then the comment button stands down). */
function bmc_episode_threads_on(): bool
{
    if (!bmr_enabled()) return false;
    $c = bmr_config();
    return $c['comments_enabled'] && $c['podcast_comments'];
}

/* ══════════════════════════════════════════════════════════════════════
 * Articles (ArticlesManager), resolved the way article.php resolves /blog/<slug> and /articles/<slug>
 * ═══════════════════════════════════════════════════════════════════ */

/**
 * The article a slug shows, or null: ArticleStore first (only when ArticlesManager is installed, read straight from
 * its JSON so a read never creates a folder), then nothing when the blog owns the slug (that page is a blog post with
 * its own thread), then the legacy admin/data/articles/<slug>.json. ['slug','title','live'].
 */
function bmc_article(string $slug): ?array
{
    if ($slug === '' || !preg_match('/\A[a-z0-9][a-z0-9_-]{0,149}\z/', $slug)) return null;
    $root = sb_site_root();
    $pick = function (array $a) use ($slug): array {
        $live = (!empty($a['is_published']) || !empty($a['published'])) && trim((string) ($a['body_html'] ?? '')) !== '';
        $title = trim(html_entity_decode(strip_tags((string) ($a['title'] ?? '')), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        return ['slug' => $slug, 'title' => $title !== '' ? $title : $slug, 'live' => $live];
    };
    static $memo = null;                                                     // slug => record (first one wins, as ArticleStore::get)
    if ($memo === null || !empty($GLOBALS['SB_NO_MEMO'])) {
        $memo = [];
        if (is_file($root . '/admin/modules/ArticlesManager/lib/ArticleStore.php')) {
            $store = sb_read_json($root . '/admin/data/ArticlesManager/articles.json', []);
            foreach ((array) ($store['articles'] ?? []) as $a) if (is_array($a) && is_string($a['slug'] ?? null) && !isset($memo[$a['slug']])) $memo[$a['slug']] = $a;
        }
    }
    if (isset($memo[$slug])) return $pick($memo[$slug]);
    if (function_exists('bm_owns_slug') && bm_owns_slug($slug)) return null;
    $legacy = sb_read_json($root . '/admin/data/articles/' . $slug . '.json', []);
    return $legacy ? $pick($legacy) : null;
}

/**
 * Article threads are open on this site: readers on, comments on, and "Comments on articles" on.
 * where the Comments module is installed it owns this switch (its "Comments on articles", default ON per
 * every article on every site), and the blog's readers need not be on.
 */
function bmc_article_threads_on(): bool
{
    if (function_exists('bmr_comments_module') && is_file(sb_site_root() . '/admin/modules/Comments/lib/comments_lib.php')) {
        return bmr_comments_module() && function_exists('cmt_articles_on') && cmt_articles_on();
    }
    if (!bmr_enabled()) return false;
    $c = bmr_config();
    return $c['comments_enabled'] && $c['article_comments'];
}

/* ══════════════════════════════════════════════════════════════════════
 * State of a thread
 * ═══════════════════════════════════════════════════════════════════ */

/** 'off' | 'closed' | 'open' for a post. */
function bmc_post_state(array $post): string
{
    if (!bmr_enabled() || !bmr_config()['comments_enabled']) return 'off';
    $v = $post['allow_comments'] ?? null;
    if ($v === false || $v === 'off') return 'off';
    if ($v === 'closed') return 'closed';
    return 'open';
}

/** What a key points at: ['type','title','state'] or null when it is not a live post / known episode. */
function bmc_target(string $k): ?array
{
    if (!bmc_key_ok($k)) return null;
    if (bmc_is_episode($k)) {
        $ep = bmc_episodes()[substr($k, 4)] ?? null;
        if (!$ep) return null;
        return ['type' => 'episode', 'title' => $ep['title'], 'state' => bmc_episode_threads_on() ? 'open' : 'off', 'url' => ''];
    }
    if (bmc_is_page($k)) {                                                  // the Comments module answers
        return (bmr_comments_module() && function_exists('cmt_target')) ? cmt_target($k) : null;
    }
    if (bmc_is_article($k)) {
        $a = bmc_article(substr($k, 5));
        if (!$a || !$a['live']) return null;
        return ['type' => 'article', 'title' => $a['title'], 'state' => bmc_article_threads_on() ? 'open' : 'off', 'url' => '/blog/' . $a['slug'], 'tier' => 'open'];
    }
    $post = sb_load_post($k);
    if (!$post || ($post['slug'] ?? '') !== $k || !bm_post_is_live($post)) return null;
    $state = bmc_post_state($post);
    $tier = sb_effective_access_tier($post);                            // open | free (a stored "paid" reads as free)
    return ['type' => 'post', 'title' => (string) ($post['title'] ?? $k), 'state' => $state, 'url' => '/blog/' . $k, 'tier' => $tier];
}

/**
 * Title + link of a thread for lists (member dashboard, admin), live or not. ['title','label','url'].
 * label: "Post: …" | "Article: …" | "Episode: …" (the admin's kind column; .
 */
function bmc_thread_info(string $k, string $page = ''): array
{
    if (bmc_is_page($k)) {                                                  //
        if (function_exists('bmr_comments_module') && bmr_comments_module() && function_exists('cmt_thread_info')) return cmt_thread_info($k);
        return ['title' => 'Page comments', 'label' => 'Page: ' . $k, 'url' => '', 'live' => false];
    }
    if (bmc_is_episode($k)) {
        $t = (bmc_episodes()[substr($k, 4)]['title'] ?? '') ?: 'an episode no longer in the feed';
        return ['title' => 'Episode: ' . $t, 'label' => 'Episode: ' . $t, 'url' => bmr_safe_path($page, ''), 'live' => true];
    }
    if (bmc_is_article($k)) {
        $a = bmc_article(substr($k, 5));
        $t = $a ? $a['title'] : substr($k, 5) . ' (article removed)';
        return ['title' => 'Article: ' . $t, 'label' => 'Article: ' . $t, 'url' => '/blog/' . substr($k, 5), 'live' => $a && $a['live']];
    }
    $p = sb_load_post($k);
    $t = $p ? (string) ($p['title'] ?? $k) : $k . ' (post removed)';
    return ['title' => $t, 'label' => 'Post: ' . $t, 'url' => '/blog/' . $k, 'live' => $p && bm_post_is_live($p), 'removed' => !$p];
}

/* ══════════════════════════════════════════════════════════════════════
 * Text
 * ═══════════════════════════════════════════════════════════════════ */

/** As typed (emoji included), minus invisible/direction characters; \n kept; at most one blank line in a row. */
function bmc_clean_body($v): string
{
    if (!is_string($v)) return '';
    $v = str_replace(["\r\n", "\r"], "\n", $v);
    $v = bmr_strip_invisible($v, true);
    $v = (string) preg_replace("/[ \t]+\n/", "\n", $v);
    return trim((string) preg_replace("/\n{3,}/", "\n\n", $v));
}

function bmc_link_count(string $body): int { return (int) preg_match_all('~\bhttps?://|\bwww\.~i', $body); }

/** Plain text → safe HTML: escaped, paragraphs, http(s) links rel="nofollow ugc noopener". (Emails, no-JS, tests.) */
function bmc_render_html(string $body): string
{
    $out = '';
    foreach (preg_split('/\n{2,}/', trim($body)) ?: [] as $p) {
        if (trim($p) === '') continue;
        $esc = htmlspecialchars($p, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $esc = (string) preg_replace_callback('~\bhttps?://[^\s<>"\']+~i', function ($m) {
            $url = rtrim($m[0], '.,;:!?)');
            $tail = substr($m[0], strlen($url));
            return '<a href="' . $url . '" rel="nofollow ugc noopener" target="_blank">' . $url . '</a>' . $tail;
        }, $esc);
        $out .= '<p>' . nl2br($esc, false) . '</p>';
    }
    return $out;
}

/* ══════════════════════════════════════════════════════════════════════
 * Posting
 * ═══════════════════════════════════════════════════════════════════ */

function bmc_reader_has_approved(string $rid): bool
{
    $r = bmr_get($rid);
    return $r !== null && !empty($r['has_approved']);
}

/* ── antispam ─────────────────────────────────────────────────── */

/** The extra settings the Comments module may set (defaults when it is not installed). */
function bmc_opts(): array
{
    $d = ['reply_notify' => true, 'min_seconds' => BMC_FT_MIN, 'blocklist' => [], 'max_depth' => BMC_MAX_DEPTH];
    if (function_exists('bmr_comments_module') && bmr_comments_module() && function_exists('cmt_config')) {
        $c = cmt_config();
        $d['reply_notify'] = (bool) $c['reply_notify'];
        $d['min_seconds'] = (int) $c['min_seconds'];
        $d['blocklist'] = (array) $c['blocklist'];
        $d['max_depth'] = (int) $c['max_depth'];
    }
    return $d;
}

/** A form-time token for a composer: "<unix time>.<hmac>". Signed with the readers key (minted here when missing:
 *  this is the API's state call, not a page read). '' when no key could be made. */
function bmc_ft_issue(?int $now = null): string
{
    $key = bmr_secret(true);
    if ($key === '') return '';
    $t = (string) ($now ?? time());
    return $t . '.' . substr(hash_hmac('sha256', 'ft|' . $t, $key), 0, 32);
}

/** null when the token is good and old enough; else ['code', 'error', 'ft'?]. */
function bmc_ft_check($ft, int $minSeconds, ?int $now = null): ?array
{
    $now = $now ?? time();
    $stale = ['code' => 409, 'error' => 'This page has been open a long time. Please try again.', 'ft_stale' => true];
    if (!is_string($ft) || !preg_match('/\A(\d{10})\.([a-f0-9]{32})\z/', $ft, $m)) return $stale;
    $key = bmr_secret(false);
    if ($key === '' || !hash_equals(substr(hash_hmac('sha256', 'ft|' . $m[1], $key), 0, 32), $m[2])) return $stale;
    $age = $now - (int) $m[1];
    if ($age < 0 || $age > BMC_FT_MAX) return $stale;
    if ($age < $minSeconds) return ['code' => 429, 'error' => 'That was very quick. Please read it over and press the button again.'];
    return null;
}

/** Hosts of the http(s) links in a text (lower case, no www.). */
function bmc_link_hosts(string $body): array
{
    $out = [];
    if (preg_match_all('~\b(?:https?://|www\.)([a-z0-9.-]+)~i', $body, $m)) foreach ($m[1] as $h) $out[] = (string) preg_replace('/^www\./', '', strtolower(rtrim($h, '.')));
    return $out;
}

/**
 * Content rules. They HOLD a comment for the owner rather than refuse it: a person who trips one is told it
 * waits for approval, a bot learns nothing. Returns a reason code or null.
 */
function bmc_spam_reason(string $text, array $opts): ?string
{
    if (bmc_link_count($text) > BMC_MAX_LINKS) return 'links';
    foreach (bmc_link_hosts($text) as $h) if (in_array($h, BMC_SHORTENERS, true)) return 'short_link';
    $low = mb_strtolower($text);
    foreach ((array) ($opts['blocklist'] ?? []) as $w) {
        $w = mb_strtolower(trim((string) $w));
        if ($w === '' || mb_strlen($w) < 3) continue;
        if (preg_match('/(?<![\p{L}\p{N}])' . preg_quote($w, '/') . '(?![\p{L}\p{N}])/u', $low)) return 'word';
    }
    $letters = (int) preg_match_all('/\p{L}/u', $text);
    $upper = (int) preg_match_all('/\p{Lu}/u', $text);
    if ($letters >= 24 && $upper / max(1, $letters) > 0.7) return 'shouting';
    if (preg_match('/(.)\1{11,}/u', $text)) return 'repeats';
    bmc_name_is_random('');                                                   // loads the shared guard when it is installed
    if (function_exists('spamguard_token_is_random') && spamguard_token_is_random(trim($text))) return 'random';   // held for a moderator
    return null;
}

/** A display name that SpamGuard reads as machine-made (only when the core helper is installed). */
function bmc_name_is_random(string $name): bool
{
    if (!function_exists('spamguard_name_is_jibberish')) {
        $f = sb_site_root() . '/admin/lib/SpamGuard.php';
        if (!is_file($f)) return false;
        require_once $f;
    }
    return function_exists('spamguard_name_is_jibberish') && spamguard_name_is_jibberish($name) !== null;
}

/* ── threads: replies, tombstones ─────────────────────────────── */

/** id => record for a thread list. */
function bmc_index(array $list): array
{
    $by = [];
    foreach ($list as $c) if (is_array($c) && isset($c['id'])) $by[(string) $c['id']] = $c;
    return $by;
}

/** How deep a comment sits (0 = top level). Loops and missing parents end the walk. */
function bmc_depth(array $by, string $id): int
{
    $d = 0; $seen = [];
    while (isset($by[$id]) && ($p = (string) ($by[$id]['parent'] ?? '')) !== '' && !isset($seen[$p])) { $seen[$p] = 1; $id = $p; $d++; if ($d > 50) break; }
    return $d;
}

/** Remove one comment from a thread list in place: a tombstone when it still has replies, else gone (and any
 *  tombstone above it that is left with no replies goes too). Returns the removed record, or null. */
function bmc_remove_in(array &$list, string $id): ?array
{
    $hit = null; $at = null;
    foreach ($list as $i => $c) if (is_array($c) && ($c['id'] ?? '') === $id) { $hit = $c; $at = $i; break; }
    if ($hit === null) return null;
    $hasKids = false;
    foreach ($list as $c) if (is_array($c) && ($c['parent'] ?? '') === $id) { $hasKids = true; break; }
    if ($hasKids) {
        $list[$at] = ['id' => $id, 'parent' => (string) ($hit['parent'] ?? ''), 'status' => 'removed', 'at' => (int) ($hit['at'] ?? 0), 'removed_at' => bmr_now()];
        if (($list[$at]['parent'] ?? '') === '') unset($list[$at]['parent']);
    } else {
        unset($list[$at]);
    }
    bmc_prune($list);
    return $hit;
}

/** Drop tombstones that no longer have replies (repeat until none). */
function bmc_prune(array &$list): void
{
    do {
        $kids = [];
        foreach ($list as $c) if (is_array($c) && ($c['parent'] ?? '') !== '') $kids[(string) $c['parent']] = true;
        $gone = 0;
        foreach ($list as $i => $c) if (is_array($c) && ($c['status'] ?? '') === 'removed' && empty($kids[(string) ($c['id'] ?? '')])) { unset($list[$i]); $gone++; }
    } while ($gone > 0);
}

/**
 * Post a comment. $reader must be the signed-in reader (bmr_current()). Returns
 * ['ok'=>true,'held'=>bool,'comment'=>public row] or ['ok'=>false,'error'=>…, 'needs_name'?].
 * $parent = the id of the comment this answers ('' = top level); $x = ['hp' => honeypot field,
 * 'ft' => form-time token]. Callers that pass no $x (older code, the tests of ) skip the form checks.
 */
function bmc_post(string $k, array $reader, $body, $name, string $page, string $ip, string $parent = '', ?array $x = null): array
{
    $t = bmc_target($k);
    if (!$t || $t['state'] === 'off') return ['ok' => false, 'error' => 'Comments are not open here.', 'code' => 404];
    if ($t['state'] !== 'open') return ['ok' => false, 'error' => 'Comments are closed on this one.', 'code' => 403];
    if (($reader['status'] ?? '') !== 'active') return ['ok' => false, 'error' => 'Please sign in first.', 'code' => 401];
    if ($parent !== '' && !preg_match('/\A[a-f0-9]{16}\z/', $parent)) return ['ok' => false, 'error' => 'That comment is not there any more.', 'code' => 404];
    $opts = bmc_opts();

    if ($x !== null) {
        if (is_string($x['hp'] ?? null) && trim($x['hp']) !== '') {           // honeypot: looks held, is dropped
            return ['ok' => true, 'held' => true, 'comment' => ['id' => bin2hex(random_bytes(8)), 'name' => (string) ($reader['name'] ?? ''), 'body' => bmc_clean_body($body), 'at' => time(), 'mine' => true, 'held' => true, 'parent' => $parent]];
        }
        $bad = bmc_ft_check($x['ft'] ?? null, max(0, (int) $opts['min_seconds']));
        if ($bad) return ['ok' => false] + $bad;
    }

    $display = (string) ($reader['name'] ?? '');
    if ($display === '') {
        $display = bmr_clean_name($name);
        if ($display === '') return ['ok' => false, 'needs_name' => true, 'error' => 'Choose the name shown with your comments (not an email address).', 'code' => 400];
        if (bmc_name_is_random($display)) return ['ok' => false, 'needs_name' => true, 'error' => 'Please use a real name or nickname (with a space or fewer mixed capitals).', 'code' => 400];
    }
    $text = bmc_clean_body($body);
    if ($text === '') return ['ok' => false, 'error' => 'Write something first.', 'code' => 400];
    if (mb_strlen($text) > BMC_MAX_CHARS) return ['ok' => false, 'error' => 'That is too long: ' . BMC_MAX_CHARS . ' characters at most.', 'code' => 400];

    $rid = (string) $reader['id'];
    $slow = ['ok' => false, 'error' => 'You are commenting very quickly. Please wait a little and try again.', 'code' => 429];
    if (bmr_rate_hit('cmt_gap', $rid, 1, BMC_MIN_GAP)) return $slow;
    if (bmr_rate_hit('cmt_hour', $rid, BMC_PER_HOUR, 3600) || bmr_rate_hit('cmt_net', bmr_net($ip), 30, 3600) || bmr_rate_hit('cmt_site', 'site', 300, 3600)) return $slow;

    if (($reader['name'] ?? '') === '') bmr_update($rid, function (array &$x) use ($display) { if (($x['name'] ?? '') === '') $x['name'] = $display; });

    if (!empty($reader['banned'])) {                                          // shadow ban: looks held, is dropped
        return ['ok' => true, 'held' => true, 'comment' => ['id' => bin2hex(random_bytes(8)), 'name' => $display, 'body' => $text, 'at' => time(), 'mine' => true, 'held' => true, 'parent' => $parent]];
    }

    $cfg = bmr_config();
    $reason = null;
    if ($cfg['comment_moderation'] === 'all') $reason = 'moderation';
    elseif ($cfg['comment_moderation'] === 'first' && !bmc_reader_has_approved($rid)) $reason = 'first_comment';
    $rule = bmc_spam_reason($text, $opts);
    if ($rule !== null) $reason = $rule;
    $hash = hash('sha256', strtolower((string) preg_replace('/\s+/u', ' ', $text)));

    $rec = ['id' => bin2hex(random_bytes(8)), 'rid' => $rid, 'name' => $display, 'body' => $text, 'status' => $reason === null ? 'approved' : 'pending',
            'reason' => $reason, 'created_at' => bmr_now(), 'at' => time(), 'page' => bmr_safe_path($page, $t['url'] !== '' ? $t['url'] : '/'),
            'ip_hash' => substr(hash('sha256', bmr_net($ip) . '|' . bmr_secret(true)), 0, 16), 'h' => substr($hash, 0, 24)];
    $maxDepth = max(1, min(BMC_MAX_DEPTH, (int) $opts['max_depth']));
    $res = bmc_change($k, function (array &$list) use (&$rec, $parent, $maxDepth) {
        if (count($list) >= BMC_THREAD_CAP) return 'full';
        foreach ($list as $c) if (is_array($c) && ($c['rid'] ?? '') === $rec['rid'] && ($c['h'] ?? '') === $rec['h']) return 'dup';
        if ($parent !== '') {
            $by = bmc_index($list);
            $p = $by[$parent] ?? null;
            if (!$p || ($p['status'] ?? '') !== 'approved') return 'noparent';     // replies only to approved, present comments
            $rec['re'] = (string) ($p['name'] ?? '');
            $at = $parent;
            while (bmc_depth($by, $at) + 1 > $maxDepth - 1 && ($up = (string) ($by[$at]['parent'] ?? '')) !== '') $at = $up;   // too deep: join the level above
            $rec['parent'] = $at;
        }
        $list[] = $rec;
        return 'ok';
    });
    if ($res === 'dup') return ['ok' => false, 'error' => 'You already posted that here.', 'code' => 409];
    if ($res === 'noparent') return ['ok' => false, 'error' => 'The comment you are answering is not there any more.', 'code' => 404];
    if ($res !== 'ok') return ['ok' => false, 'error' => 'It could not be saved. Please try again.', 'code' => 500];

    if ($cfg['comment_notify_owner'] || ($rec['status'] !== 'approved' && function_exists('cmt_owner_address') && bmr_comments_module() && cmt_owner_address() !== '')) {
        try { bmc_notify_owner($k, $t, $rec); } catch (\Throwable $e) { error_log('[BlogManager comments] notify: ' . $e->getMessage()); }
    }
    if ($rec['status'] === 'approved' && !empty($rec['parent'])) bmc_reply_notify($k, (string) $rec['id']);
    return ['ok' => true, 'held' => $rec['status'] === 'pending', 'comment' => bmc_public_row($rec, $rid)];
}

/* ── "someone replied to your comment" ───────────────────────── */

/**
 * Mail the author of the comment that an APPROVED reply answers. Once per reply (the "rn" flag is claimed under the
 * thread lock before the mail goes, so two approvals never send twice); never to the replier themself, a removed,
 * banned or unconfirmed reader, or one who turned reply emails off; at most 20 an hour to one person. Returns
 * 'sent' | a reason it was not.
 */
function bmc_reply_notify(string $k, string $id): string
{
    if (!bmc_opts()['reply_notify']) return 'off';
    $claim = bmc_change($k, function (array &$list) use ($id) {
        $by = bmc_index($list);
        $c = $by[$id] ?? null;
        if (!$c || ($c['status'] ?? '') !== 'approved' || !empty($c['rn']) || ($c['parent'] ?? '') === '') return null;
        foreach ($list as $i => $x) if (is_array($x) && ($x['id'] ?? '') === $id) $list[$i]['rn'] = 1;
        $p = $by[(string) $c['parent']] ?? null;
        return ['reply' => $c, 'parent' => $p];
    });
    if (!is_array($claim) || !is_array($claim['parent'])) return 'none';
    $reply = $claim['reply'];
    $to = bmr_get((string) ($claim['parent']['rid'] ?? ''));
    if (!$to || ($to['status'] ?? '') !== 'active' || !empty($to['banned'])) return 'nobody';
    if ((string) $to['id'] === (string) ($reply['rid'] ?? '')) return 'self';
    if (($to['reply_mail'] ?? true) === false) return 'opted_out';
    if (bmr_rate_hit('reply_mail', (string) $to['id'], 20, 3600)) return 'capped';
    $t = bmc_thread_info($k);
    $site = bmr_site_name();
    $url = bmr_url(bmr_safe_path((string) ($reply['page'] ?? ''), $t['url'] !== '' ? $t['url'] : '/') . '#c-' . $reply['id']);
    $where = $t['title'] !== '' ? '“' . $t['title'] . '”' : $site;
    $html = bmr_email_shell($site, '<p style="margin:0 0 12px"><strong>' . bmr_e($reply['name']) . '</strong> replied to your comment on ' . bmr_e($where) . ':</p>'
        . '<blockquote style="margin:0 0 16px;padding:8px 14px;border-left:3px solid #ccc">' . bmc_render_html((string) $reply['body']) . '</blockquote>'
        . '<p style="margin:0 0 16px"><a href="' . bmr_e($url) . '" style="display:inline-block;background:#111;color:#fff;text-decoration:none;font-weight:bold;padding:10px 18px;border-radius:6px">Read the conversation</a></p>'
        . '<p style="margin:0;color:#666;font-size:13px">To answer, use the page (reply by email is not open yet). '
        . '<a href="' . bmr_e(bmr_unsub_url($to, 'replies')) . '">Stop reply emails</a> (only these).</p>', $to);
    $text = $reply['name'] . ' replied to your comment on ' . $where . ":\n\n" . $reply['body'] . "\n\nRead the conversation: " . $url
        . "\n\nStop reply emails (only these): " . bmr_unsub_url($to, 'replies') . "\n";
    $r = bmr_mail((string) $to['email'], 'New reply to your comment on ' . mb_substr($t['title'] !== '' ? $t['title'] : $site, 0, 70), $html, $text, bmr_unsub_headers($to, 'replies'), 'comment-reply');
    return !empty($r['ok']) ? 'sent' : 'failed';
}

function bmc_public_row(array $c, string $me = ''): array
{
    $mine = '';
    $counts = bmc_rx_counts($c);
    if ($me !== '' && $counts) {
        $h = bmc_rx_hash($me, false);
        if ($h !== '') foreach ((array) ($c['rx'] ?? []) as $e => $ids) if (in_array($h, (array) $ids, true)) { $mine = (string) $e; break; }
    }
    if (($c['status'] ?? '') === 'removed') {                               // a tombstone keeps its replies in place
        return ['id' => (string) $c['id'], 'parent' => (string) ($c['parent'] ?? ''), 'removed' => true, 'name' => '', 'body' => '', 'at' => (int) ($c['at'] ?? 0),
                'mine' => false, 'held' => false, 'rx' => (object) [], 'myrx' => ''];
    }
    return ['id' => (string) $c['id'], 'name' => (string) ($c['name'] ?? ''), 'body' => (string) ($c['body'] ?? ''), 'at' => (int) ($c['at'] ?? 0),
            'mine' => $me !== '' && ($c['rid'] ?? '') === $me, 'held' => ($c['status'] ?? '') !== 'approved',
            'rx' => (object) $counts, 'myrx' => $mine,
            'parent' => (string) ($c['parent'] ?? ''), 're' => (string) ($c['re'] ?? '')];
}

/* ══════════════════════════════════════════════════════════════════════
 * Reactions (closed set, one per member per comment, hashed identity)
 * ═══════════════════════════════════════════════════════════════════ */

/** The reader's reaction identity: an HMAC of their id with the readers key ('' when there is no key and $create is false). */
function bmc_rx_hash(string $rid, bool $create): string
{
    $k = bmr_secret($create);
    return $k === '' ? '' : substr(hash_hmac('sha256', 'rx|' . $rid, $k), 0, 20);
}

/** emoji => count, only the set's emoji with at least one, in the set's order. */
function bmc_rx_counts(array $c): array
{
    $out = [];
    $rx = (array) ($c['rx'] ?? []);
    foreach (BMC_REACTIONS as $e) { $n = count((array) ($rx[$e] ?? [])); if ($n > 0) $out[$e] = $n; }
    return $out;
}

/**
 * React to an approved comment in an open thread. Returns ['ok', 'rx' => counts, 'myrx' => emoji|''] or an error.
 */
function bmc_react(string $k, string $id, array $reader, string $emoji, string $ip): array
{
    if (!in_array($emoji, BMC_REACTIONS, true)) return ['ok' => false, 'error' => 'That reaction is not one of the choices.', 'code' => 400];
    $t = bmc_target($k);
    if (!$t || $t['state'] === 'off') return ['ok' => false, 'error' => 'Comments are not open here.', 'code' => 404];
    if ($t['state'] !== 'open') return ['ok' => false, 'error' => 'This conversation is closed.', 'code' => 403];
    if (($reader['status'] ?? '') !== 'active' || !empty($reader['banned'])) return ['ok' => false, 'error' => 'Please sign in first.', 'code' => 401];
    if (!preg_match('/\A[a-f0-9]{16}\z/', $id)) return ['ok' => false, 'error' => 'That comment is not there any more.', 'code' => 404];
    if (bmr_rate_hit('rx', (string) $reader['id'], 120, 3600) || bmr_rate_hit('rx_net', bmr_net($ip), 600, 3600)) return ['ok' => false, 'error' => 'Too many reactions. Please wait a little.', 'code' => 429];
    $h = bmc_rx_hash((string) $reader['id'], true);
    if ($h === '') return ['ok' => false, 'error' => 'It could not be saved. Please try again.', 'code' => 500];
    $out = bmc_change($k, function (array &$list) use ($id, $h, $emoji) {
        foreach ($list as $i => $c) {
            if (!is_array($c) || ($c['id'] ?? '') !== $id) continue;
            if (($c['status'] ?? '') !== 'approved') return 'held';
            $rx = (array) ($c['rx'] ?? []);
            $had = in_array($h, (array) ($rx[$emoji] ?? []), true);
            foreach ($rx as $e => $ids) $rx[$e] = array_values(array_diff((array) $ids, [$h]));   // one per member
            if (!$had) $rx[$emoji][] = $h;
            $rx = array_filter($rx, fn($ids) => !empty($ids));
            if ($rx) $list[$i]['rx'] = $rx; else unset($list[$i]['rx']);
            return ['rx' => bmc_rx_counts($list[$i]), 'myrx' => $had ? '' : $emoji];
        }
        return null;
    });
    if ($out === 'held') return ['ok' => false, 'error' => 'Reactions open once the comment is approved.', 'code' => 403];
    if (!is_array($out)) return ['ok' => false, 'error' => 'That comment is not there any more.', 'code' => 404];
    return ['ok' => true, 'rx' => (object) $out['rx'], 'myrx' => $out['myrx']];
}

/** Take one reader's reactions off every comment (admin removal). */
function bmc_purge_reactions(string $rid): int
{
    $h = bmc_rx_hash($rid, false);
    if ($h === '') return 0;
    $n = 0;
    foreach (bmc_keys() as $k) {
        bmc_change($k, function (array &$list) use ($h, &$n) {
            foreach ($list as $i => $c) {
                if (!is_array($c) || empty($c['rx'])) continue;
                $rx = [];
                foreach ((array) $c['rx'] as $e => $ids) { $keep = array_values(array_diff((array) $ids, [$h])); $n += count((array) $ids) - count($keep); if ($keep) $rx[$e] = $keep; }
                if ($rx) $list[$i]['rx'] = $rx; else unset($list[$i]['rx']);
            }
            return true;
        });
    }
    return $n;
}

/** The signed-in member's own comments on every thread, newest first, for the dashboard. */
function bmc_by_reader(string $rid, int $limit = 200): array
{
    $eps = bmc_episodes();
    $out = [];
    foreach (bmc_keys() as $k) {
        $title = null; $url = null;
        foreach (bmc_load($k) as $c) {
            if (($c['rid'] ?? '') !== $rid) continue;
            if ($title === null) {
                if (bmc_is_episode($k)) { $title = 'Episode: ' . (($eps[substr($k, 4)]['title'] ?? '') ?: 'an episode no longer in the feed'); $url = bmr_safe_path((string) ($c['page'] ?? ''), ''); }
                elseif (bmc_is_article($k)) { $ti = bmc_thread_info($k); $title = $ti['live'] ? $ti['title'] : 'An article that was removed'; $url = $ti['live'] ? $ti['url'] : ''; }
                else { $p = sb_load_post($k); $live = $p && bm_post_is_live($p); $title = $p ? (string) ($p['title'] ?? $k) : 'A post that was removed'; $url = $live ? '/blog/' . $k : ''; }
            }
            $out[] = ['thread' => $k, 'id' => (string) $c['id'], 'title' => $title, 'url' => $url, 'body' => (string) ($c['body'] ?? ''),
                      'at' => (int) ($c['at'] ?? 0), 'status' => ($c['status'] ?? '') === 'approved' ? 'approved' : 'pending', 'rx' => bmc_rx_counts($c)];
        }
    }
    usort($out, fn($a, $b) => $b['at'] <=> $a['at']);
    return array_slice($out, 0, $limit);
}

/**
 * What a visitor sees: approved comments, plus the signed-in reader's own held ones (marked), plus tombstones that
 * still hold replies. Oldest first; the page builds the tree from 'parent'. At most the newest 500, and
 * every kept reply keeps the comments it hangs from (a cut never orphans a reply).
 */
function bmc_public(string $k, ?array $reader): array
{
    $me = $reader ? (string) $reader['id'] : '';
    $all = bmc_load($k);
    $out = [];
    foreach ($all as $c) {
        $st = $c['status'] ?? '';
        if ($st === 'approved' || $st === 'removed' || ($me !== '' && ($c['rid'] ?? '') === $me)) $out[] = bmc_public_row($c, $me);
    }
    usort($out, fn($a, $b) => [$a['at'], $a['id']] <=> [$b['at'], $b['id']]);
    if (count($out) > 500) {
        $by = []; foreach ($out as $r) $by[$r['id']] = $r;
        $keep = [];
        foreach (array_slice($out, -500) as $r) {
            $keep[$r['id']] = true;
            $p = $r['parent'] ?? ''; $n = 0;
            while ($p !== '' && isset($by[$p]) && !isset($keep[$p]) && $n++ < 50) { $keep[$p] = true; $p = $by[$p]['parent'] ?? ''; }
        }
        $out = array_values(array_filter($out, fn($r) => isset($keep[$r['id']])));
    }
    /* a reply whose parent is not shown (held, or gone) shows at the top level rather than vanishing */
    $ids = []; foreach ($out as $r) $ids[$r['id']] = true;
    foreach ($out as $i => $r) if (($r['parent'] ?? '') !== '' && !isset($ids[$r['parent']])) $out[$i]['parent'] = '';
    /* a tombstone left with nothing under it on this view (its replies are someone else's held ones) is not shown */
    $kids = []; foreach ($out as $r) if (($r['parent'] ?? '') !== '') $kids[$r['parent']] = true;
    return array_values(array_filter($out, fn($r) => empty($r['removed']) || isset($kids[$r['id']])));
}

function bmc_count_public(string $k): int
{
    $n = 0;
    foreach (bmc_load($k) as $c) if (($c['status'] ?? '') === 'approved') $n++;
    return $n;
}

/** A reader removes their own comment. */
function bmc_delete_own(string $k, string $id, array $reader): bool
{
    return (bool) bmc_change($k, function (array &$list) use ($id, $reader) {
        foreach ($list as $c) if (is_array($c) && ($c['id'] ?? '') === $id && ($c['rid'] ?? '') === $reader['id'] && ($c['status'] ?? '') !== 'removed') return bmc_remove_in($list, $id) !== null;
        return false;
    });
}

/** Mail the site owner about a new comment (setting comment_notify_owner + comment_notify_email). */
function bmc_notify_owner(string $k, array $t, array $c): array
{
    $cfg = bmr_config();
    $to = $cfg['comment_notify_owner'] ? trim($cfg['comment_notify_email']) : '';
    /* with the blog's owner emails off, the Comments module still tells the site's owner about a HELD comment
       (else held first comments sit unseen) at its own address setting, or the site's contact email */
    if ($to === '' && $c['status'] !== 'approved' && function_exists('cmt_owner_address') && bmr_comments_module()) $to = cmt_owner_address();
    if (!bmr_email_ok($to)) return ['ok' => false, 'why' => 'no owner address'];
    $site = bmr_site_name();
    $held = $c['status'] !== 'approved';
    $where = ($t['type'] === 'episode' ? 'the episode ' : ($t['type'] === 'article' ? 'the article ' : ($t['type'] === 'page' ? 'the page ' : ''))) . '“' . $t['title'] . '”';
    $admin = (function_exists('bmr_comments_module') && bmr_comments_module()) ? bmr_url('/admin/modules/Comments/Comments.php#pending') : bmr_url('/admin/modules/BlogManager/BlogManager.php#comments');
    $html = bmr_email_shell($site, '<p style="margin:0 0 12px"><strong>' . bmr_e($c['name']) . '</strong> commented on ' . bmr_e($where) . ($held ? ' (waiting for your approval)' : '') . ':</p>'
        . '<blockquote style="margin:0 0 16px;padding:8px 14px;border-left:3px solid #ccc">' . bmc_render_html($c['body']) . '</blockquote>'
        . '<p style="margin:0"><a href="' . bmr_e($admin) . '">Open the Comments tab</a></p>', null);
    $text = $c['name'] . ' commented on ' . $where . ($held ? ' (waiting for your approval)' : '') . ":\n\n" . $c['body'] . "\n\nComments tab: " . $admin . "\n";
    return bmr_mail($to, ($held ? 'Comment to approve: ' : 'New comment: ') . mb_substr($t['title'], 0, 80), $html, $text, [], 'blog-comment-owner');
}

/* ══════════════════════════════════════════════════════════════════════
 * Admin (Comments tab)
 * ═══════════════════════════════════════════════════════════════════ */

/**
 * Every comment on the site, held first, newest first. $status: null | 'pending' | 'approved'.
 * $type: null = every kind | 'post' | 'article' | 'episode'. Each row carries 'type' and 'label'
 * ("Post: …", "Article: …", "Episode: …"); 'title' stays as before for posts and episodes, "Article: …" for articles.
 */
function bmc_all(?string $status = null, int $limit = 500, ?string $type = null): array
{
    $readers = bmr_all();
    $out = [];
    foreach (bmc_keys() as $k) {
        $kind = bmc_kind($k);
        if ($type !== null && $type !== $kind) continue;
        $info = null;
        foreach (bmc_load($k) as $c) {
            if (($c['status'] ?? '') === 'removed') continue;                    // tombstones are not comments
            if ($status !== null && ($c['status'] ?? '') !== $status) continue;
            if ($info === null) $info = bmc_thread_info($k);
            $r = $readers[$c['rid'] ?? ''] ?? null;
            $out[] = ['key' => $k, 'id' => (string) $c['id'], 'title' => $info['title'], 'label' => $info['label'], 'type' => $kind,
                      'url' => $kind === 'episode' ? (string) ($c['page'] ?? '') : $info['url'],
                      'name' => (string) ($c['name'] ?? ''), 'body' => (string) ($c['body'] ?? ''), 'status' => (string) ($c['status'] ?? ''),
                      'reason' => (string) ($c['reason'] ?? ''), 'at' => (int) ($c['at'] ?? 0), 'rid' => (string) ($c['rid'] ?? ''),
                      'email' => is_array($r) ? (string) $r['email'] : '', 'banned' => is_array($r) && !empty($r['banned']),
                      'parent' => (string) ($c['parent'] ?? ''), 're' => (string) ($c['re'] ?? '')];
        }
    }
    usort($out, fn($a, $b) => [$a['status'] === 'approved', -$a['at']] <=> [$b['status'] === 'approved', -$b['at']]);
    return array_slice($out, 0, $limit);
}

function bmc_pending_count(): int
{
    $n = 0;
    foreach (bmc_keys() as $k) foreach (bmc_load($k) as $c) if (($c['status'] ?? '') === 'pending') $n++;
    return $n;
}

/** approve | delete one comment. Approving marks its reader as trusted for 'first' moderation. */
function bmc_moderate(string $k, string $id, string $act): bool
{
    if (!in_array($act, ['approve', 'delete'], true)) return false;
    $rid = bmc_change($k, function (array &$list) use ($id, $act) {
        foreach ($list as $i => $c) {
            if (!is_array($c) || ($c['id'] ?? '') !== $id || ($c['status'] ?? '') === 'removed') continue;
            if ($act === 'delete') { bmc_remove_in($list, $id); return '-'; }      // a tombstone while it has replies
            $list[$i]['status'] = 'approved'; $list[$i]['approved_at'] = bmr_now();
            return (string) ($c['rid'] ?? '-');
        }
        return null;
    });
    if (!is_string($rid)) return false;
    if ($act === 'approve' && $rid !== '-') {
        bmr_update($rid, function (array &$x) { $x['has_approved'] = true; });
        try { bmc_reply_notify($k, $id); } catch (\Throwable $e) { error_log('[BlogManager comments] reply mail: ' . $e->getMessage()); }
    }
    return true;
}

function bmc_counts_by_reader(): array
{
    $n = [];
    foreach (bmc_keys() as $k) foreach (bmc_load($k) as $c) { $r = (string) ($c['rid'] ?? ''); $n[$r] = ($n[$r] ?? 0) + 1; }
    return $n;
}

/** Remove every comment by a reader ($onlyPending: just the held ones). Returns how many. */
function bmc_delete_by_reader(string $rid, bool $onlyPending = false): int
{
    $n = 0;
    foreach (bmc_keys() as $k) {
        bmc_change($k, function (array &$list) use ($rid, $onlyPending, &$n) {
            $ids = [];
            foreach ($list as $c) if (is_array($c) && ($c['rid'] ?? '') === $rid && ($c['status'] ?? '') !== 'removed' && (!$onlyPending || ($c['status'] ?? '') !== 'approved')) $ids[] = (string) $c['id'];
            foreach ($ids as $id) if (bmc_remove_in($list, $id) !== null) $n++;     // replies by others keep their place
            return true;
        });
    }
    return $n;
}
