<?php
/**
 * Morphient AI Platform Manager v1.1.0
 * Copyright 2026 Morphient AI. Included in Luminal Open by special permission: you may use, change and share this file as part of Luminal Open. No other rights are granted.
 *
 * Module: SiteBlog v1.1.5
 * File: SiteBlogFunctions.php
 *
 * Developed for & licensed to Brightborn Group for Luminal CMS by Tim Morgan & Morphient AI
 *
 * Ported to Luminal CMS as the engine of BlogManager 2.0. Kept from SiteBlog 1.1.5:
 * post storage + index, slugs, duplicate, scheduling, preview tokens, series/courses, authors, image
 * downscale, {{media:…}} markers, the Gutenberg strip and the body sanitizer (the original code, unchanged
 * unless marked "Luminal:"). Left out for Phase 1 (later phases, or replaced by Luminal modules):
 * SiteAudience subscribers, OTP, reader cookie, Mailgun mail, Stripe plans, layout/theme config,
 * comments (stubs below), view counters (no counters in this edition).
 *
 * Luminal changes, in one place:
 *  - data lives in SITE_ROOT/admin/data/BlogManager (never in the module folder); images in
 *    media/images/blog/{posts,authors} because admin/data is web-blocked;
 *  - series in series.json, authors in authors.json (not config.json);
 *  - no write on a public read minted a cookie secret on read);
 *  - dates compared with strtotime(), never as strings (migrated posts carry -04:00 offsets);
 *  - "scheduled" with publish_at in the past counts as published on every read (no cron);
 *  - reserved slugs and slugs held by ArticlesManager are refused at save;
 *  - members (free) posts fail closed (Phase 1 has no readers): only "open" posts are public.
 *  - 'free' posts open to signed-in readers (lib/readers.php). Round 2: there is no paid tier
 *    ("we will not charge for the newsletter or the blog; we monetize off ads"). A stored 'paid' (a post, a
 *    series override, the default) READS as 'free' (sb_tier_norm); post files are not rewritten.
 */
declare(strict_types=1);

/* ══════════════════════════════════════════════════════════════════════
 * Luminal: paths, config, JSON IO
 * ═══════════════════════════════════════════════════════════════════ */

function sb_site_root(): string
{
    if (!empty($GLOBALS['SB_SITE_ROOT'])) return rtrim((string) $GLOBALS['SB_SITE_ROOT'], '/');
    if (defined('SITE_ROOT')) return rtrim((string) SITE_ROOT, '/');
    return dirname(__DIR__, 4);
}

function sb_get_data_dir(): string
{
    $dir = !empty($GLOBALS['SB_DATA_DIR'])
        ? rtrim((string) $GLOBALS['SB_DATA_DIR'], '/')
        : sb_site_root() . '/admin/data/BlogManager';
    return $dir;
}

/** Create a data sub-directory on WRITE paths only. */
function sb_ensure_dir(string $dir): string
{
    if (!is_dir($dir)) @mkdir($dir, 0775, true);
    return $dir;
}

function sb_posts_dir(): string
{
    return sb_get_data_dir() . '/posts';
}

/** Atomic JSON write (tmp + rename), 0664. */
function sb_write_json(string $file, $data): bool
{
    sb_ensure_dir(dirname($file));
    $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if ($json === false) return false;
    $tmp = $file . '.tmp-' . bin2hex(random_bytes(4));
    if (file_put_contents($tmp, $json, LOCK_EX) === false) { @unlink($tmp); return false; }
    @chmod($tmp, 0664);
    if (!@rename($tmp, $file)) { @unlink($tmp); return false; }
    return true;
}

function sb_read_json(string $file, $default = [])
{
    if (!is_file($file)) return $default;
    $d = json_decode((string) @file_get_contents($file), true);
    return is_array($d) ? $d : $default;
}

function sb_default_config(): array
{
    return [
        'engine'              => 'on',       // 'off' = article.php and [[blog]] fall back to the legacy files
        'blog_title'          => 'Blog',
        'blog_tagline'        => '',
        'blog_description'    => '',
        'posts_per_page'      => 12,
        'default_access_tier' => 'open',
        'default_author'      => '',
        'hero_carousel'       => true,       // the article-listing rule: the blog page opens with the hero carousel
        'hero_count'          => 5,
        'feed_items'          => 20,
        'import_sideload_images' => true,
        /* readers (all free, all off until the site turns them on in Settings) */
        'readers_enabled'        => false,   // free sign-up + sign-in by 6-digit email code or link; 'free' posts open to signed-in readers
        'signup_under_posts'     => true,
        'signup_heading'         => '',
        'newsletter_sync'        => true,    // blog <-> the site's Newsletter, both ways (lib/newsletter_bridge.php)
        'comments_enabled'       => false,
        'podcast_comments'       => true,    // with comments on: threads under podcast episodes too
        'comment_moderation'     => 'first', // first | all | none
        'comment_notify_owner'   => false,
        'comment_notify_email'   => '',
        'publish_notify_enabled' => false,   // new-post email to subscribers
        'publish_notify_since'   => '',      // stamped when switched on: only posts live after it are mailed
        /* round 2: the member dashboard (/blog/account); each place is hidden while it has nothing to show */
        'dashboard_ad_slot'      => 'home-break',   // the site's display-ad slot (AffiliateProducts), '' = none
        'dashboard_market_heading' => '',
        'dashboard_market_text'  => '',
        'dashboard_market_shortcodes' => '',  // the site's own ad / product shortcodes only (BMR_DASH_SHORTCODES)
        /* Luminal autosave drafts in the editor; off until an admin turns it on */
        'autosave_enabled'       => false,
        'autosave_interval'      => 60,      // seconds: 30 | 60 | 120
    ];
}

/** Read-only: never writes. */
function sb_get_config(): array
{
    static $memo = null;
    if ($memo !== null && empty($GLOBALS['SB_NO_MEMO'])) return $memo;
    $data = sb_read_json(sb_get_data_dir() . '/config.json', []);
    $memo = array_merge(sb_default_config(), $data);
    $memo['default_access_tier'] = sb_tier_save($memo['default_access_tier'] ?? 'open');   // no paid tier
    return $memo;
}

function sb_save_config(array $config): bool
{
    $GLOBALS['SB_NO_MEMO'] = true;
    return sb_write_json(sb_get_data_dir() . '/config.json', $config);
}

function bm_engine_on(): bool
{
    return strtolower((string) (sb_get_config()['engine'] ?? 'on')) !== 'off';
}

/* ══════════════════════════════════════════════════════════════════════
 * Luminal: slugs shared with ArticlesManager
 * ═══════════════════════════════════════════════════════════════════ */

/** Addresses under /blog/ that belong to the blog's own pages (PLAN B6). */
function bm_reserved_slugs(): array
{
    return ['account', 'api', 'feed', 'series', 'tag', 'author', 'unsubscribe', 'post', 'page', 'sitemap'];
}

/** True when ArticlesManager's store holds this slug (/blog/<slug> is already an article). */
function bm_slug_in_articles(string $slug): bool
{
    if ($slug === '') return false;
    $lib = sb_site_root() . '/admin/modules/ArticlesManager/lib/ArticleStore.php';
    if (!class_exists('\\ArticlesManager\\ArticleStore') && is_file($lib)) require_once $lib;
    if (!class_exists('\\ArticlesManager\\ArticleStore')) return false;
    try {
        $store = new \ArticlesManager\ArticleStore(sb_site_root());
        return $store->get($slug) !== null;
    } catch (\Throwable $e) {
        return false;
    }
}

/** Why a slug cannot be used by a blog post, or '' when it can. */
function bm_slug_problem(string $slug): string
{
    if ($slug === '') return 'The address (slug) is empty.';
    if (!preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug)) return 'The address may use only a-z, 0-9 and single hyphens.';
    if (in_array($slug, bm_reserved_slugs(), true)) return '"' . $slug . '" is reserved for the blog\'s own pages. Choose another address.';
    if (bm_slug_in_articles($slug)) return 'An article already uses /blog/' . $slug . '. Choose another address.';
    return '';
}

/* ══════════════════════════════════════════════════════════════════════
 * Luminal: dates and public visibility (THE one rule; sitemap, feed,
 * widgets, index and article.php all call these)
 * ═══════════════════════════════════════════════════════════════════ */

function bm_ts($iso): int
{
    if (!is_string($iso) || trim($iso) === '') return 0;
    $t = strtotime($iso);
    return $t === false ? 0 : $t;
}

function bm_now_ts(): int
{
    return isset($GLOBALS['SB_NOW']) ? (int) $GLOBALS['SB_NOW'] : time();
}

/** published, or scheduled with publish_at in the past (lazy publish on read, no cron). */
function bm_post_is_live(array $p): bool
{
    $st = (string) ($p['status'] ?? 'draft');
    if ($st === 'published') return true;
    if ($st === 'scheduled') {
        $at = bm_ts($p['publish_at'] ?? null);
        return $at > 0 && $at <= bm_now_ts();
    }
    return false;
}

/** The date a reader sees: published_at, or publish_at for a lazily published scheduled post. */
function bm_effective_date(array $p): string
{
    if (($p['status'] ?? '') === 'scheduled') return (string) ($p['publish_at'] ?? '');
    return (string) ($p['published_at'] ?? $p['publish_at'] ?? $p['created_at'] ?? '');
}

/**
 * Listed publicly (index, feed, sitemap, widgets): live, and its effective tier is 'open'.
 * Phase 1 has no readers, so members (free) posts are never listed with a body; the post page
 * shows their excerpt and a "for subscribers" note (fail closed).
 */
function bm_post_is_public(array $p): bool
{
    if (!bm_engine_on()) return false;
    if (!bm_post_is_live($p)) return false;
    return sb_effective_access_tier($p) === 'open';
}

/**
 * Is this reader entitled to the full body? Fail closed.
 * 'free' = a signed-in, confirmed reader on a site with readers on (lib/readers.php). There is no paid tier
 *: a stored 'paid' arrives here as 'free' (sb_effective_access_tier → sb_tier_norm).
 */
function sb_is_entitled(string $effectiveTier): bool
{
    $effectiveTier = sb_tier_norm($effectiveTier);
    if ($effectiveTier === 'open') return true;
    if ($effectiveTier !== 'free') return false;
    if (!function_exists('bmr_current')) {
        $f = dirname(__DIR__) . '/lib/readers.php';
        if (!is_file($f)) return false;
        require_once $f;
    }
    return bmr_enabled() && bmr_current() !== null;
}

/** READ path: the two tiers, failing CLOSED: '' / 'open' → 'open'; 'free', a stored 'paid', and anything unknown
 *  (a typo, an old 'premium', a non-string) → 'free' (members only), never public. */
function sb_tier_norm($t): string
{
    if ($t === null || $t === '') return 'open';
    $t = is_string($t) ? strtolower(trim($t)) : 'x';
    return $t === 'open' ? 'open' : 'free';
}

/** SAVE path (editor, settings, import): 'free' / 'paid' → 'free'; anything else → 'open' (the base's coercion). */
function sb_tier_save($t): string
{
    $t = is_string($t) ? strtolower(trim($t)) : '';
    return ($t === 'free' || $t === 'paid') ? 'free' : 'open';
}

/** Public index rows, newest first by effective date. */
function bm_public_posts(array $filters = []): array
{
    if (!bm_engine_on()) return [];
    $rows = array_values(array_filter(sb_load_post_index(), function (array $p) use ($filters): bool {
        if (!bm_post_is_public($p)) return false;
        if (isset($filters['series_key']) && ($p['series_key'] ?? null) !== $filters['series_key']) return false;
        if (isset($filters['tag']) && !in_array($filters['tag'], $p['tags'] ?? [], true)) return false;
        if (isset($filters['category']) && strcasecmp((string) ($p['category'] ?? ''), (string) $filters['category']) !== 0) return false;
        return true;
    }));
    usort($rows, fn(array $a, array $b): int => bm_ts(bm_effective_date($b)) <=> bm_ts(bm_effective_date($a)));
    return $rows;
}

/** Live posts of any tier (shown as teasers when not open), newest first. */
function bm_live_posts(array $filters = []): array
{
    if (!bm_engine_on()) return [];
    $rows = array_values(array_filter(sb_load_post_index(), function (array $p) use ($filters): bool {
        if (!bm_post_is_live($p)) return false;
        if (isset($filters['series_key']) && ($p['series_key'] ?? null) !== $filters['series_key']) return false;
        if (isset($filters['tag']) && !in_array($filters['tag'], $p['tags'] ?? [], true)) return false;
        return true;
    }));
    usort($rows, fn(array $a, array $b): int => bm_ts(bm_effective_date($b)) <=> bm_ts(bm_effective_date($a)));
    return $rows;
}

/** Engine on AND at least one live post: [[blog]] / article.php use the new engine. */
function bm_blog_engine_active(): bool
{
    return bm_engine_on() && count(bm_live_posts()) > 0;
}

/** Words / 225, at least 1. */
function bm_read_minutes(string $html): int
{
    $words = str_word_count(strip_tags($html));
    return max(1, (int) round($words / 225));
}

/* ══════════════════════════════════════════════════════════════════════
 * Comments: Phase 3. sb_save_post()/sb_delete_post() call these to keep a
 * thread with its post; until Phase 3 there are no threads, so they only
 * move/remove a file if one exists.
 * ═══════════════════════════════════════════════════════════════════ */

if (!function_exists('sb_move_comments')) {
    function sb_move_comments(string $fromSlug, string $toSlug): bool
    {
        $dir  = sb_get_data_dir() . '/comments';
        $from = $dir . '/' . sb_slugify($fromSlug) . '.json';
        $to   = $dir . '/' . sb_slugify($toSlug) . '.json';
        if (!is_file($from)) return true;
        if (is_file($to)) return false;
        return @rename($from, $to);
    }
}
if (!function_exists('sb_delete_comments')) {
    function sb_delete_comments(string $slug): bool
    {
        $f = sb_get_data_dir() . '/comments/' . sb_slugify($slug) . '.json';
        return !is_file($f) || @unlink($f);
    }
}

/** the original author "use site logo" option: the site's logo from site-settings, if any. */
function sb_site_logo_url(array $config = []): string
{
    $ss = sb_read_json(sb_site_root() . '/admin/data/site-settings.json', []);
    foreach (['logo_url', 'logo', 'site_logo'] as $k) {
        $v = $ss[$k] ?? '';
        if (is_string($v) && $v !== '') return $v;
    }
    return '';
}

/* ══════════════════════════════════════════════════════════════════════
 * Misc helpers + post storage
 * ═══════════════════════════════════════════════════════════════════ */

function sb_slugify(string $text): string
{
    $slug = strtolower(trim($text));
    $slug = preg_replace('/[^a-z0-9]+/', '-', $slug) ?? '';
    return trim($slug, '-');
}

function sb_unique_slug(string $base): string
{
    $slug = $base !== '' ? $base : 'post';
    $i = 2;
    /* Luminal: also step past reserved slugs and slugs ArticlesManager holds (/blog/<slug> is shared). */
    while (is_file(sb_posts_dir() . '/' . $slug . '.json') || in_array($slug, bm_reserved_slugs(), true) || bm_slug_in_articles($slug)) {
        $slug = $base . '-' . $i;
        $i++;
    }
    return $slug;
}

function sb_now(): string
{
    return (new DateTime('now', new DateTimeZone('UTC')))->format(DateTime::ATOM);
}

function sb_gen_token(): string
{
    return bin2hex(random_bytes(24));
}

/* ══════════════════════════════════════════════════════════════════════
 * Post storage -- one file per post + a lightweight summary index
 * ═══════════════════════════════════════════════════════════════════ */

function sb_default_post(): array
{
    return [
        'slug'           => '',
        'title'          => '',
        'excerpt'        => '',
        'body_html'      => '',
        'status'         => 'draft',        // draft | scheduled | published
        'access_tier'    => 'open',          // open | free (a stored 'paid' reads as free)
        'series_key'     => null,
        'series_order'   => null,
        'tags'           => [],
        'author'         => '',
        'author_id'      => null,   // FK to authors[].id; null = unlisted, credited by 'author' name only
        'featured_image' => '',
        'seo'            => [
            'meta_title'       => '',
            'meta_description' => '',
            'og_image'         => '',
            'canonical_url'    => '',
        ],
        'preview_token'  => '',
        /* While false and the post is an unpublished draft, the permalink slug
           tracks the title (so autosaving "Untitled" then a real title doesn't
           strand the post). Set true on first publish -- and by a future manual
           rename UI -- to freeze it. */
        'slug_locked'    => false,
        /* Per-page appearance overrides (BL-141). `enabled` false or absent =>
           the page inherits the site Layout config untouched. When enabled,
           only the non-empty keys below override their layout_* counterparts
           for this one post -- see sb_post_appearance_override(). An empty
           string / null on any field still means "inherit that one". */
        'appearance'     => [
            'enabled'         => false,
            'body_ink'        => '',   // -> layout_body_ink
            'font'            => '',   // '' | serif | sans | brand  -> layout_font
            'surface'         => '',   // '' | solid | glass | trueglass -> layout_surface
            'page_bg'         => '',   // -> layout_page_bg
            'page_opacity'    => null, // null = inherit, 0-100 -> layout_page_opacity
            'link_color'      => '',   // -> layout_link_color
            'link_hover_color'=> '',   // -> layout_link_hover_color
            'link_decoration' => '',   // '' | underline | hover | none -> layout_link_decoration
        ],
        /* null = inherit the global comments_enabled. Deliberately not false:
           every post written before this feature existed has no such key, and
           reading absence as "off" would opt the whole back catalogue out. */
        'allow_comments' => null,
        'publish_at'     => null,
        'published_at'   => null,
        'updated_at'     => null,
        'created_at'     => null,
        /* BL-156: when subscribers were emailed about this post. Set once, the
           first time it publishes with publish_notify_enabled on (or via the
           manual "Notify subscribers" button). Its presence is the idempotency
           guard -- a later edit or re-publish never re-sends. */
        'subscribers_notified_at' => null,
    ];
}

/**
 * Normalise a post's `appearance` block coming off the wire. Every unknown
 * or malformed value collapses to "inherit" (empty string / null) rather
 * than to a guess, so a bad payload can only ever fall back to the site
 * Layout config -- never paint a page a broken colour.
 */
function sb_sanitize_appearance($raw): array
{
    $d = sb_default_post()['appearance'];
    if (!is_array($raw)) return $d;

    $hex = static function ($v): string {
        $v = is_string($v) ? trim($v) : '';
        return preg_match('/^#[0-9a-fA-F]{3}([0-9a-fA-F]{3})?$/', $v) ? $v : '';
    };
    $enum = static function ($v, array $allowed): string {
        return (is_string($v) && in_array($v, $allowed, true)) ? $v : '';
    };

    $out = [
        'enabled'          => !empty($raw['enabled']),
        'body_ink'         => $hex($raw['body_ink'] ?? ''),
        'font'             => $enum($raw['font'] ?? '', ['serif', 'sans', 'brand']),
        'surface'          => $enum($raw['surface'] ?? '', ['solid', 'glass', 'trueglass']),
        'page_bg'          => $hex($raw['page_bg'] ?? ''),
        'page_opacity'     => null,
        'link_color'       => $hex($raw['link_color'] ?? ''),
        'link_hover_color' => $hex($raw['link_hover_color'] ?? ''),
        'link_decoration'  => $enum($raw['link_decoration'] ?? '', ['underline', 'hover', 'none']),
    ];
    if (isset($raw['page_opacity']) && $raw['page_opacity'] !== '' && $raw['page_opacity'] !== null && is_numeric($raw['page_opacity'])) {
        $out['page_opacity'] = max(0, min(100, (int) $raw['page_opacity']));
    }
    return $out;
}

/**
 * Turn a post's appearance block into a partial config array that overrides
 * the site Layout config for this one page. Returns [] (no override) unless
 * `enabled` is set; otherwise only the fields the editor actually filled in
 * are mapped onto their layout_* keys. Consumed by sb_r_layout()'s
 * $configOverride param -- see SiteBlogRenderer.
 */
function sb_post_appearance_override(array $post): array
{
    $a = $post['appearance'] ?? [];
    if (empty($a['enabled'])) return [];

    $map = [
        'body_ink'         => 'layout_body_ink',
        'font'             => 'layout_font',
        'surface'          => 'layout_surface',
        'page_bg'          => 'layout_page_bg',
        'link_color'       => 'layout_link_color',
        'link_hover_color' => 'layout_link_hover_color',
        'link_decoration'  => 'layout_link_decoration',
    ];
    $override = [];
    foreach ($map as $src => $dst) {
        if (isset($a[$src]) && $a[$src] !== '' && $a[$src] !== null) {
            $override[$dst] = $a[$src];
        }
    }
    if (isset($a['page_opacity']) && $a['page_opacity'] !== null && $a['page_opacity'] !== '') {
        $override['layout_page_opacity'] = (int) $a['page_opacity'];
    }
    return $override;
}

function sb_load_post(string $slug): ?array
{
    $slug = sb_slugify($slug);
    $file = sb_posts_dir() . '/' . $slug . '.json';
    if (!is_file($file)) return null;
    $data = json_decode((string) file_get_contents($file), true);
    if (!is_array($data)) return null;
    $post = array_merge(sb_default_post(), $data);
    // Shallow merge above would let a partial stored `appearance` drop keys;
    // re-normalise so every field is always present.
    $post['appearance'] = sb_sanitize_appearance($post['appearance'] ?? []);
    return $post;
}

function sb_load_post_index(): array
{
    $file = sb_get_data_dir() . '/posts/index.json';
    if (!is_file($file)) return [];
    $data = json_decode((string) file_get_contents($file), true);
    return is_array($data) ? $data : [];
}

/**
 * Rebuild posts/index.json from every post file on disk. Called after
 * every save/delete -- post counts are realistically in the hundreds to
 * low thousands, so a full rebuild is cheap and avoids the index ever
 * silently drifting out of sync with the actual post files.
 */
function sb_rebuild_post_index(): array
{
    $index = [];
    foreach (glob(sb_posts_dir() . '/*.json') ?: [] as $file) {
        $data = json_decode((string) file_get_contents($file), true);
        if (!is_array($data) || !isset($data['slug'])) continue;
        $index[] = [
            'slug'           => $data['slug'],
            'title'          => $data['title'] ?? '',
            'excerpt'        => $data['excerpt'] ?? '',
            'status'         => $data['status'] ?? 'draft',
            'access_tier'    => $data['access_tier'] ?? 'open',
            'series_key'     => $data['series_key'] ?? null,
            'series_order'   => $data['series_order'] ?? null,
            'tags'           => $data['tags'] ?? [],
            'author'         => $data['author'] ?? '',
            'author_id'      => $data['author_id'] ?? null,
            'featured_image' => $data['featured_image'] ?? '',
            /* Luminal what a listing card shows: thumbnail → local copy → featured → first picture */
            'featured_thumb' => $data['featured_thumb'] ?? '',
            'featured_local' => $data['featured_local'] ?? '',
            'featured_opt_out' => !empty($data['featured_opt_out']),
            'first_image'    => function_exists('bm_featured_first_image') ? bm_featured_first_image((string) ($data['body_html'] ?? '')) : '',
            'publish_at'     => $data['publish_at'] ?? null,
            'published_at'   => $data['published_at'] ?? null,
            'updated_at'     => $data['updated_at'] ?? null,
            /* Luminal: BlogManager 1.0's category and the migrated-markup flag ride in the index too. */
            'category'       => $data['category'] ?? '',
            'legacy_markup'  => !empty($data['legacy_markup']),
        ];
    }
    /* Luminal: dates carry offsets (migrated posts are -04:00/-05:00), so compare instants, not strings. */
    usort($index, function (array $a, array $b): int {
        return bm_ts($b['published_at'] ?? $b['publish_at'] ?? $b['updated_at'] ?? '') <=> bm_ts($a['published_at'] ?? $a['publish_at'] ?? $a['updated_at'] ?? '');
    });
    sb_write_json(sb_get_data_dir() . '/posts/index.json', $index);
    return $index;
}

/**
 * List posts from the index with optional filters. Pass includeDrafts=true
 * only from admin contexts -- public renderers must never see drafts.
 */
function sb_list_posts(array $filters = [], bool $includeDrafts = false): array
{
    $index = sb_load_post_index();
    return array_values(array_filter($index, function (array $p) use ($filters, $includeDrafts): bool {
        if (!$includeDrafts && !bm_post_is_live($p)) return false;   // Luminal: lazy publish of due scheduled posts
        if (isset($filters['status']) && $p['status'] !== $filters['status']) return false;
        if (isset($filters['series_key']) && $p['series_key'] !== $filters['series_key']) return false;
        if (isset($filters['tag']) && !in_array($filters['tag'], $p['tags'] ?? [], true)) return false;
        return true;
    }));
}

/**
 * How many published posts carry this tag, across the whole site.
 */
function sb_tag_post_count(string $tag): int
{
    return count(sb_list_posts(['tag' => $tag]));
}

/**
 * @param bool $skipIndex  Skip the sb_rebuild_post_index() call at the end.
 *                         Only a bulk writer (the BL-50 importer) that will
 *                         rebuild once at the end should pass true — every
 *                         other caller relies on the index being current.
 */
function sb_save_post(array $post, bool $skipIndex = false): array
{
    $defaults = sb_default_post();
    $post = array_merge($defaults, $post);

    if (!in_array($post['status'], ['draft', 'scheduled', 'published'], true)) {
        $post['status'] = 'draft';
    }

    /* A title is only required to publish. A draft can be nameless -- autosave
       creates it the moment there is any content, and the slug follows the
       title once one is typed (see the rename block below). */
    $titleGiven = trim((string) $post['title']) !== '';
    if (!$titleGiven && $post['status'] === 'published') {
        return ['ok' => false, 'error' => 'Title is required to publish'];
    }

    if ($post['preview_token'] === '') {
        $post['preview_token'] = sb_gen_token();
    }

    $isNew = trim((string) $post['slug']) === '' || !is_file(sb_posts_dir() . '/' . sb_slugify((string) $post['slug']) . '.json');
    if (trim((string) $post['slug']) === '') {
        /* A nameless new draft gets a stable throwaway slug from its preview
           token, not "post"/"post-2" -- those collide and read like real posts
           in the file list. The rename block below swaps in a title-based slug
           on the next save once the draft is named. */
        $base = $titleGiven
            ? sb_slugify((string) $post['title'])
            : 'draft-' . substr((string) $post['preview_token'], 0, 8);
        $post['slug'] = sb_unique_slug($base);
    } else {
        $post['slug'] = sb_slugify((string) $post['slug']);
    }

    /* Draft slug follows the title until the post is published or otherwise
       locked -- a draft has no audience and nothing links to it yet. Renames
       the file and carries any comment thread (a no-op for a fresh draft). */
    /* Luminal fix: a draft whose address already follows its title ("pic-post", or "pic-post-2" when
       another post holds "pic-post") keeps it. sb_unique_slug() counts the draft's OWN file as taken, so every
       save renamed it to -2 and the next one back again (the preview address and the thread flipped each save;
       autosave would have flipped it every interval). */
    $tBase = $titleGiven ? sb_slugify((string) $post['title']) : '';
    $follows = $tBase !== '' && preg_match('/\A' . preg_quote($tBase, '/') . '(?:-\d+)?\z/', (string) $post['slug']) === 1;
    if (!$isNew && !$post['slug_locked'] && $post['status'] !== 'published' && $titleGiven && !$follows) {
        $want = sb_unique_slug($tBase);
        if ($want !== $post['slug'] && $want !== '') {
            $from = sb_posts_dir() . '/' . $post['slug'] . '.json';
            $to   = sb_posts_dir() . '/' . $want . '.json';
            if (is_file($from) && !is_file($to) && @rename($from, $to)) {
                sb_move_comments($post['slug'], $want);
                $post['slug'] = $want;
            }
        }
    }
    /* Luminal: /blog/<slug> is shared with ArticlesManager and the blog's own pages. */
    $slugProblem = bm_slug_problem((string) $post['slug']);
    if ($slugProblem !== '') {
        return ['ok' => false, 'error' => $slugProblem];
    }
    /* Publishing freezes the slug -- from here it is a real URL people may link. */
    if ($post['status'] === 'published') {
        $post['slug_locked'] = true;
    }
    $post['access_tier'] = sb_tier_save($post['access_tier'] ?? 'open');   // no paid tier
    /* null = inherit the global. Legacy booleans are normalised to the tri-state
       on save so old records converge, but are still read correctly either way
       by sb_comment_state(). Anything unrecognised falls back to inherit rather
       than to a guess. */
    if ($post['allow_comments'] === true)  $post['allow_comments'] = 'open';
    if ($post['allow_comments'] === false) $post['allow_comments'] = 'off';
    if (!in_array($post['allow_comments'], ['open', 'closed', 'off'], true)) {
        $post['allow_comments'] = null;
    }
    $post['appearance'] = sb_sanitize_appearance($post['appearance'] ?? []);
    if ($post['status'] === 'scheduled' && empty($post['publish_at'])) {
        return ['ok' => false, 'error' => 'A scheduled post needs a publish_at date/time'];
    }
    if ($post['status'] === 'published' && empty($post['published_at'])) {
        $post['published_at'] = sb_now();
    }
    if (empty($post['created_at'])) {
        $post['created_at'] = sb_now();
    }
    $post['updated_at'] = sb_now();

    $file = sb_posts_dir() . '/' . $post['slug'] . '.json';
    $toStore = $post;
    unset($toStore['original_slug']);
    if (!sb_write_json($file, $toStore)) {   // Luminal: atomic write
        return ['ok' => false, 'error' => 'Failed to write post file'];
    }

    /* A slug rename has to carry the comment thread with it — comments are
       keyed by slug, so without this the conversation is orphaned silently: the
       post keeps working and the discussion simply disappears, with nothing
       anywhere reporting it. Reported back rather than swallowed, because the
       one case that legitimately fails (a thread already existing at the
       destination) is one the editor should be told about instead of merging
       two conversations into one. */
    $originalSlug = sb_slugify(trim((string) ($post['original_slug'] ?? '')));
    unset($post['original_slug']);          // never persisted; it is a request field
    $commentsMoved = true;
    if ($originalSlug !== '' && $originalSlug !== $post['slug']) {
        $commentsMoved = sb_move_comments($originalSlug, $post['slug']);
        // The old post file is the caller's business (rename already handled
        // elsewhere if at all); only the thread is ours.
    }

    if (!$skipIndex) {
        sb_rebuild_post_index();
    }

    $out = ['ok' => true, 'post' => $post, 'is_new' => $isNew];
    if (!$commentsMoved) {
        $out['warning'] = 'The post was saved, but its comment thread could not be moved to the new slug — a thread already exists there.';
    }
    return $out;
}

function sb_delete_post(string $slug): bool
{
    $slug = sb_slugify($slug);
    $file = sb_posts_dir() . '/' . $slug . '.json';
    if (!is_file($file)) return false;
    $ok = @unlink($file);
    if ($ok) {
        sb_rebuild_post_index();
        /* Comments are keyed by slug, so they do not go away with the post
           unless told to. Leaving them behind is not merely untidy: if the slug
           is ever reused, the old conversation reappears under an unrelated new
           post, attributed to people who never commented on it. */
        sb_delete_comments($slug);
    }
    return $ok;
}

/**
 * Clone a post as a fresh draft. Deliberately drops everything that
 * identifies the original: publish state/dates, the preview token, and the
 * series slot (two posts can't share a series_order, and silently colliding
 * would scramble series nav).
 */
function sb_duplicate_post(string $slug): array
{
    $source = sb_load_post($slug);
    if (!$source) return ['ok' => false, 'error' => 'Post not found'];

    $copy = $source;
    $copy['slug']          = sb_unique_slug(sb_slugify($source['slug'] . '-copy'));
    $copy['title']         = $source['title'] . ' (copy)';
    $copy['status']        = 'draft';
    $copy['series_order']  = null;
    $copy['preview_token'] = '';   // sb_save_post() mints a new one
    $copy['publish_at']    = null;
    $copy['published_at']  = null;
    $copy['created_at']    = null; // sb_save_post() stamps it fresh
    $copy['updated_at']    = null;

    return sb_save_post($copy);
}

/**
 * Read back the per-post view counters that sb_bump_view_count() has been

/* ── Series ── */
function sb_load_series_map(): array
{
    $file = sb_get_data_dir() . '/series.json';   // Luminal: flat (DATA-SHAPE.md)
    if (!is_file($file)) return [];
    $data = json_decode((string) file_get_contents($file), true);
    return is_array($data) ? $data : [];
}

function sb_save_series_map(array $map): bool
{
    return sb_write_json(sb_get_data_dir() . '/series.json', $map);   // Luminal: flat file, atomic
}

function sb_get_series(string $key): ?array
{
    $map = sb_load_series_map();
    return $map[$key] ?? null;
}

function sb_save_series(array $series): array
{
    if (trim((string) ($series['title'] ?? '')) === '') {
        return ['ok' => false, 'error' => 'Title is required'];
    }
    $key = trim((string) ($series['key'] ?? '')) !== '' ? sb_slugify((string) $series['key']) : sb_slugify((string) $series['title']);
    if ($key === '') {
        return ['ok' => false, 'error' => 'Could not derive a series key'];
    }

    $map = sb_load_series_map();
    $existing = $map[$key] ?? [];
    $map[$key] = array_merge([
        'key'                 => $key,
        'title'               => '',
        'description'         => '',
        'type'                => 'blog-series', // blog-series | course
        'access_tier_override' => null,
        'created_at'          => sb_now(),
    ], $existing, $series, ['key' => $key]);

    if (!in_array($map[$key]['type'], ['blog-series', 'course'], true)) {
        $map[$key]['type'] = 'blog-series';
    }

    sb_save_series_map($map);
    return ['ok' => true, 'series' => $map[$key]];
}

function sb_delete_series(string $key): bool
{
    $map = sb_load_series_map();
    if (!isset($map[$key])) return false;
    unset($map[$key]);
    return sb_save_series_map($map);
}

/**
 * Members of a series, sorted by series_order, from the full post files
 * (not just the index) so callers get complete records for nav rendering.
 */
function sb_series_members(string $key, bool $includeDrafts = false): array
{
    $index = sb_list_posts(['series_key' => $key], $includeDrafts);
    usort($index, fn(array $a, array $b) => ((int) ($a['series_order'] ?? 0)) <=> ((int) ($b['series_order'] ?? 0)));
    return $index;
}

/**
 * A post's 1-based position within its series, plus the series length.
 *
 * For a course this is load-bearing rather than decorative: a lesson that
 * can't say which lesson it is has lost the thing that makes it a course.
 * Returns null when the post isn't a member.
 */
function sb_series_position(string $seriesKey, string $slug): ?array
{
    $members = sb_series_members($seriesKey);
    foreach ($members as $i => $m) {
        if ($m['slug'] === $slug) {
            return ['index' => $i + 1, 'total' => count($members)];
        }
    }
    return null;
}

/**
 * Order-integrity report for a series, for the admin editor.
 *
 * A blog-series tolerates sloppy ordering -- read them out of sequence and you
 * lose flavour, not comprehension. A course does not: two lessons sharing a
 * number, or an unset one, means the sequence a learner depends on is broken.
 * Reports facts either way and lets the caller decide how loudly to complain.
 *
 * @return array{duplicates: list<int>, unset_count: int, gaps: list<int>, total: int}
 */
function sb_series_order_report(string $key): array
{
    $members = sb_series_members($key, true);
    $seen = [];
    $unset = 0;
    $orders = [];

    foreach ($members as $m) {
        $raw = $m['series_order'] ?? null;
        if ($raw === null || $raw === '') { $unset++; continue; }
        $n = (int) $raw;
        $orders[] = $n;
        $seen[$n] = ($seen[$n] ?? 0) + 1;
    }

    $duplicates = [];
    foreach ($seen as $n => $count) {
        if ($count > 1) $duplicates[] = $n;
    }
    sort($duplicates);

    $gaps = [];
    if ($orders) {
        $max = max($orders);
        for ($i = 1; $i < $max; $i++) {
            if (!isset($seen[$i])) $gaps[] = $i;
        }
    }

    return [
        'duplicates'  => $duplicates,
        'unset_count' => $unset,
        'gaps'        => $gaps,
        'total'       => count($members),
    ];
}

/**
 * Previous/next post within the same series as $slug, or nulls if the
 * post isn't part of a series or is first/last.
 */
function sb_series_nav(string $seriesKey, string $slug): array
{
    $members = sb_series_members($seriesKey);
    $idx = null;
    foreach ($members as $i => $m) {
        if ($m['slug'] === $slug) { $idx = $i; break; }
    }
    if ($idx === null) return ['prev' => null, 'next' => null];
    return [
        'prev' => $idx > 0 ? $members[$idx - 1] : null,
        'next' => $idx < count($members) - 1 ? $members[$idx + 1] : null,
    ];
}

/**
 * A post's actual gate, after applying its series' access_tier_override
 * (if any) -- lets an admin gate an entire course/series at once instead
 * of hand-setting every member post. The override only tightens the
 * gate to a tier at least as strict as the post's own; it never loosens.
 */
function sb_effective_access_tier(array $post): string
{
    $tierRank = ['open' => 0, 'free' => 1];
    $tier = sb_tier_norm($post['access_tier'] ?? 'open');

    if (!empty($post['series_key'])) {
        $series = sb_get_series((string) $post['series_key']);
        $override = isset($series['access_tier_override']) && $series['access_tier_override'] ? sb_tier_norm($series['access_tier_override']) : null;
        if ($override && ($tierRank[$override] ?? -1) > ($tierRank[$tier] ?? -1)) {
            $tier = $override;
        }
    }
    return $tier;
}

function sb_authors(): array
{
    /* Luminal: authors.json, not config.authors (DATA-SHAPE.md). */
    $a = sb_read_json(sb_get_data_dir() . '/authors.json', []);
    return array_values(array_filter($a, 'is_array'));
}

function sb_save_authors(array $authors): bool
{
    return sb_write_json(sb_get_data_dir() . '/authors.json', array_values($authors));
}

/** Legacy lookup by soft name/slug -- kept only for posts saved before author_id
 *  existed, and for genuinely unlisted authors who never get an id at all. */
function sb_find_author(string $name): ?array
{
    $name = trim($name);
    if ($name === '') return null;
    foreach (sb_authors() as $a) {
        if (strcasecmp(trim((string) ($a['name'] ?? '')), $name) === 0) return $a;
        if (strcasecmp(trim((string) ($a['key'] ?? '')), $name) === 0) return $a;
    }
    return null;
}

function sb_find_author_by_id(?string $id): ?array
{
    $id = trim((string) $id);
    if ($id === '') return null;
    foreach (sb_authors() as $a) {
        if (($a['id'] ?? '') === $id) return $a;
    }
    return null;
}

/** The real resolver every renderer should call: id first (the actual FK),
 *  falling back to the legacy name/key match for posts not yet migrated.
 *  Null means genuinely unlisted -- callers fall back to the raw name string. */
function sb_post_author_profile(array $post): ?array
{
    $byId = sb_find_author_by_id($post['author_id'] ?? null);
    if ($byId) return $byId;
    return sb_find_author((string) ($post['author'] ?? ''));
}

function sb_post_author_display(array $post): string
{
    $profile = sb_post_author_profile($post);
    return $profile['name'] ?? trim((string) ($post['author'] ?? ''));
}

/* ══════════════════════════════════════════════════════════════════════
 * Authors
 *
 * An author is a profile, not a string. It can be a real person (bio,
 * role, links, long-form About) or a brand voice with nothing but a name
 * and the site logo -- the same record shape serves both, so a blog can
 * start impersonal and grow a face without a migration.
 * ═══════════════════════════════════════════════════════════════════ */

function sb_default_author(): array
{
    return [
        'id'         => '',         // opaque, server-minted primary key -- never client-set, see sb_save_author()
        'key'        => '',
        'name'       => '',
        'type'       => 'person',   // person | brand
        'role'       => '',         // "Founder", "Editorial", a product line...
        'avatar'     => '',         // explicit URL/upload path
        'use_site_logo' => false,   // ignore avatar, inherit SiteStudio's logo
        'bio'        => '',         // one or two lines, shown on the byline card
        'about'      => '',         // long-form; the "online resume" page
        'location'   => '',
        'email'      => '',
        'links'      => [],         // [{label,url}, ...]
        'created_at' => '',
    ];
}

/* Luminal: images are public files under media/ (admin/data is web-blocked). Created on write only. */
function sb_avatars_dir(): string
{
    return sb_site_root() . '/media/images/blog/authors';
}

function sb_post_images_dir(): string
{
    return sb_site_root() . '/media/images/blog/posts';
}

/** Public URL path for a file in one of the two image dirs. */
function sb_image_url(string $absPath): string
{
    $root = sb_site_root();
    return str_starts_with($absPath, $root) ? substr($absPath, strlen($root)) : '';
}

/**
 * GD flattens an animated GIF to its first frame, so we skip resizing those
 * entirely rather than silently destroying the animation. Counts Graphic
 * Control Extension blocks; more than one means more than one frame.
 */
function sb_gif_is_animated(string $path): bool
{
    $fh = @fopen($path, 'rb');
    if (!$fh) return false;
    $frames = 0;
    $tail   = '';
    while (!feof($fh) && $frames < 2) {
        $chunk  = $tail . (string) fread($fh, 65536);
        $frames += preg_match_all('/\x00\x21\xF9\x04/', $chunk);
        $tail   = substr($chunk, -3);   // a marker can straddle a chunk boundary
    }
    fclose($fh);
    return $frames > 1;
}

/**
 * Downscale an uploaded image in place to fit within a bounding box.
 *
 * Rewrites the file only when it is actually oversized, and always in its
 * original format so transparency survives (CustomerGallery's cg_make_thumb()
 * re-encodes everything to JPEG, which is fine for thumbnails and wrong here).
 * Returns true only when the file was rewritten.
 */
function sb_downscale_image_file(string $path, int $maxW, int $maxH): bool
{
    if (!extension_loaded('gd')) return false;

    $info = @getimagesize($path);
    if (!$info) return false;

    [$sw, $sh] = $info;
    $type = $info[2] ?? 0;
    if ($sw <= 0 || $sh <= 0) return false;
    if ($sw <= $maxW && $sh <= $maxH) return false;          // already within bounds
    if ($type === IMAGETYPE_GIF && sb_gif_is_animated($path)) return false;

    $src = match ($type) {
        IMAGETYPE_JPEG => @imagecreatefromjpeg($path),
        IMAGETYPE_PNG  => @imagecreatefrompng($path),
        IMAGETYPE_GIF  => @imagecreatefromgif($path),
        IMAGETYPE_WEBP => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($path) : false,
        default        => false,
    };
    if (!$src) return false;

    $ratio = min($maxW / $sw, $maxH / $sh);
    $tw    = max(1, (int) round($sw * $ratio));
    $th    = max(1, (int) round($sh * $ratio));

    $dst = imagecreatetruecolor($tw, $th);
    if ($type !== IMAGETYPE_JPEG) {
        imagealphablending($dst, false);
        imagesavealpha($dst, true);
        imagefill($dst, 0, 0, imagecolorallocatealpha($dst, 0, 0, 0, 127));
    }
    imagecopyresampled($dst, $src, 0, 0, 0, 0, $tw, $th, $sw, $sh);
    imagedestroy($src);

    $ok = match ($type) {
        IMAGETYPE_JPEG => @imagejpeg($dst, $path, 85),
        IMAGETYPE_PNG  => @imagepng($dst, $path, 6),
        IMAGETYPE_GIF  => @imagegif($dst, $path),
        IMAGETYPE_WEBP => function_exists('imagewebp') ? @imagewebp($dst, $path, 85) : false,
        default        => false,
    };
    imagedestroy($dst);
    return (bool) $ok;
}

function sb_save_author(array $author): array
{
    $author = array_merge(sb_default_author(), $author);
    if (trim((string) $author['name']) === '') {
        return ['ok' => false, 'error' => 'Name is required'];
    }
    $key = trim((string) $author['key']) !== ''
        ? sb_slugify((string) $author['key'])
        : sb_slugify((string) $author['name']);
    if ($key === '') return ['ok' => false, 'error' => 'Could not derive an author key'];
    $author['key'] = $key;
    if (!in_array($author['type'], ['person', 'brand'], true)) $author['type'] = 'person';
    $author['use_site_logo'] = (bool) $author['use_site_logo'];

    $clean = [];
    foreach ((array) $author['links'] as $l) {
        $label = trim((string) ($l['label'] ?? ''));
        $url   = trim((string) ($l['url'] ?? ''));
        if ($label !== '' && $url !== '') $clean[] = ['label' => $label, 'url' => $url];
    }
    $author['links'] = $clean;

    $authors = sb_authors();   // Luminal
    $found = false;
    foreach ($authors as $i => $a) {
        if (($a['key'] ?? '') === $key) {
            $author['created_at'] = $a['created_at'] ?? sb_now();
            // The primary key: never trust whatever the client sent, always carry
            // the existing record's id forward -- this is what makes it a real
            // immutable key rather than a value the UI happens not to show an
            // input for.
            $author['id'] = trim((string) ($a['id'] ?? '')) !== '' ? $a['id'] : sb_gen_token();
            $authors[$i] = $author;
            $found = true;
            break;
        }
    }
    if (!$found) {
        $author['created_at'] = sb_now();
        $author['id'] = sb_gen_token();
        $authors[] = $author;
    }
    sb_save_authors($authors);   // Luminal
    return ['ok' => true, 'author' => $author, 'is_new' => !$found];
}

function sb_delete_author(string $key): bool
{
    $authors = sb_authors();   // Luminal
    $before  = count($authors);
    $authors = array_values(array_filter($authors, fn($a) => ($a['key'] ?? '') !== $key));
    if (count($authors) === $before) return false;
    return sb_save_authors($authors);
}

/* Luminal: sb_migrate_author_ids() is not ported. */

/** The avatar actually shown, honouring use_site_logo. */
function sb_author_avatar(array $author): string
{
    if (!empty($author['use_site_logo'])) return sb_site_logo_url(sb_get_config());
    return (string) ($author['avatar'] ?? '');
}

/** Posts an author is credited on, newest first. */
function sb_author_posts(array $author, bool $includeDrafts = false): array
{
    $id   = trim((string) ($author['id'] ?? ''));
    $name = trim((string) ($author['name'] ?? ''));
    $key  = trim((string) ($author['key'] ?? ''));
    return array_values(array_filter(sb_list_posts([], $includeDrafts), function (array $p) use ($id, $name, $key) {
        if ($id !== '' && ($p['author_id'] ?? '') === $id) return true;
        // Legacy fallback for posts saved before author_id existed.
        $a = trim((string) ($p['author'] ?? ''));
        return $a !== '' && (strcasecmp($a, $name) === 0 || strcasecmp($a, $key) === 0);
    }));
}


// ============================================================================
// MEDIA DROPZONES
// ============================================================================
//
// {{media:PROVIDER:REF}} or {{media:PROVIDER:REF:PLACEMENT}} inside a post body.
//
// Design notes (media layout notes):
//  - Placement is a CLOSED vocabulary. A free grid would produce N posts with N
//    slightly different layouts and no way to restyle them centrally later.
//  - We store provider + id and render the embed ourselves. Accepting raw
//    author-pasted <iframe> markup would forfeit the ability to change embed
//    parameters, switch provider, or restyle every post at once.
//  - Media is NOT gated. It resolves before the entitlement split so a members-only
//    post can carry a free player with gated prose beneath it.

/**
 * The closed placement vocabulary.
 *
 * 'center' is deliberately absent: at reading-column width it is identical to
 * 'full', and the only thing it could otherwise mean is "centered but
 * narrower" -- a size decision wearing a position label. Size, if ever wanted,
 * arrives as its own argument rather than overloading this one.
 */
function sb_media_placements(): array
{
    return ['full', 'wide', 'left', 'right'];
}

function sb_media_placement(string $p): string
{
    $p = strtolower(trim($p));
    return in_array($p, sb_media_placements(), true) ? $p : 'full';
}

/* Luminal share resolution -- YouTube, Vimeo, X, Facebook, Instagram, TikTok links
   become {{media:…}} markers and real embeds. Parser, renderer and the bare-URL rule live in
   SiteBlogShare.php; the functions below keep the original names and contracts. */
require_once __DIR__ . '/SiteBlogShare.php';

/**
 * Pull an 11-character YouTube id out of whatever the author supplied.
 *
 * The shortcode splits on ':', so a full https:// URL cannot survive the parse
 * -- schemeless forms (youtu.be/ID, watch?v=ID) and a bare id all work, which
 * is what the editor will normalise to anyway.
 * Luminal anchored now (was "any 11 id-characters anywhere in the ref").
 */
function sb_media_youtube_id(string $raw): string
{
    $d = sb_share_ref_lenient('youtube', $raw);
    return $d !== null ? (string) $d['id'] : '';
}

function sb_media_marker_regex(): string
{
    return '/\{\{\s*media\s*:\s*([a-z]+)\s*:\s*([^:}\s]+)\s*(?::\s*([a-z]+)\s*)?\}\}/i';
}

/**
 * Render one media item, wrapper included.
 *
 * podcast/video delegate to SiteStudio's resolvers so PodcastManager stays the
 * owner of its own player and the existing local-file video shortcode keeps
 * working unchanged. Both calls are guarded -- SiteBlog ships in core_modules
 * with no declared dependencies, so a site without SiteStudio must degrade,
 * never fatal.
 */
function sb_render_media_item(string $provider, string $ref, string $placement, string $domain): string
{
    $placement = sb_media_placement($placement);
    $name = sb_share_provider_name($provider);

    switch ($name) {
        /* Luminal youtube, vimeo, x, facebook, instagram, tiktok -- every ref
           re-validated against its provider's anchored pattern; anything else renders nothing. */
        case 'youtube':
        case 'vimeo':
        case 'x':
        case 'facebook':
        case 'instagram':
        case 'tiktok':
            $d = sb_share_ref_lenient($name, $ref);
            if ($d === null) return '<!-- media: unreadable ' . $name . ' ref -->';
            return sb_share_render($d, $placement);

        /* Luminal: SiteStudio's podcast/video resolvers do not exist here. A post places our own
           players with the site's [[shortcodes]] (run by article.php after this), so these two
           markers render nothing rather than a broken player. */
        case 'podcast':
        case 'video':
            return '<!-- media: use the site\'s [[…]] player shortcodes for ' . htmlspecialchars($provider, ENT_QUOTES, 'UTF-8') . ' -->';

        default:
            return '<!-- media: unknown provider "' . htmlspecialchars($provider, ENT_QUOTES, 'UTF-8') . '" -->';
    }
}

/** Replace every marker in place. Used for the entitled body. */
function sb_resolve_media(string $html, string $domain): string
{
    $cb = function (array $m) use ($domain) {
        return sb_render_media_item($m[1], $m[2], $m[3] ?? '', $domain);
    };
    /* Luminal a marker alone in its paragraph replaces the whole <p> (a block inside <p> is
       invalid and left empty paragraphs around every player), then any marker left inline. The
       loader script is appended once, only when an embed needs it. */
    $html = (string) preg_replace_callback(sb_share_marker_para_regex(), $cb, $html);
    $html = (string) preg_replace_callback(sb_media_marker_regex(), $cb, $html);
    return $html . sb_share_loader_tag($html);
}

/** Resolved media only, in document order. Used for the gated body. */
function sb_extract_media(string $html, string $domain): array
{
    if (!preg_match_all(sb_media_marker_regex(), $html, $ms, PREG_SET_ORDER)) return [];
    $out = [];
    foreach ($ms as $m) {
        $item = sb_render_media_item($m[1], $m[2], $m[3] ?? '', $domain);
        if (trim($item) !== '') $out[] = $item;
    }
    return $out;
}

/**
 * Strip markers entirely.
 *
 * The RSS feed emits body_html raw for open posts, so without this the literal
 * braces would ship to every feed reader. Feed readers cannot run the facade
 * script anyway, so dropping the marker beats emitting a dead player.
 * Luminal the feed now uses sb_share_feed_html() (each embed becomes a plain linked line);
 * this stays for callers that want the marker gone.
 */
function sb_strip_media(string $html): string
{
    return (string) preg_replace(sb_media_marker_regex(), '', $html);
}

/* ══ Body cleaning ══ */


/**
 * Strip WordPress Gutenberg block markers and the handful of classic-editor
 * shortcodes an import is likely to hit, keeping the inner HTML. Runs BEFORE
 * sb_sanitize_body_html(). `[gallery]` can't be rendered without the media
 * library, so it's dropped and reported via the &$warnings out-param.
 */
function sb_gutenberg_strip(string $html, array &$warnings = []): string
{
    // <!-- wp:paragraph {"..."} --> ... <!-- /wp:paragraph -->  → keep the inner HTML
    $html = preg_replace('/<!--\s*\/?wp:[^>]*?-->/s', '', $html) ?? $html;

    // [caption id="" align="alignnone" width="640"]<img ...> Caption text[/caption]
    $html = preg_replace_callback(
        '/\[caption[^\]]*\](.*?)\[\/caption\]/is',
        function (array $m): string {
            $inner = trim($m[1]);
            // Split trailing caption text off the leading <img>/<a><img></a>.
            if (preg_match('/^(.*?<\/(?:a|img)>|<img[^>]*>)\s*(.*)$/is', $inner, $p)) {
                $media   = trim($p[1]);
                $caption = trim($p[2]);
                return $caption !== ''
                    ? "<figure>$media<figcaption>$caption</figcaption></figure>"
                    : "<figure>$media</figure>";
            }
            return "<figure>$inner</figure>";
        },
        $html
    ) ?? $html;

    // [gallery ids="1,2,3"] — no media library on import, drop it.
    if (preg_match('/\[gallery\b/i', $html)) {
        $warnings[] = 'One or more [gallery] shortcodes were dropped (no media-library equivalent on import).';
        $html = preg_replace('/\[gallery[^\]]*\]/i', '', $html) ?? $html;
    }

    // [embed]https://…[/embed]  and bare-URL wp:embed leftovers → a plain link
    // Luminal a supported YouTube/Vimeo/X/Facebook/Instagram/TikTok URL becomes its {{media:…}} marker.
    $html = preg_replace_callback(
        '/\[embed[^\]]*\](.*?)\[\/embed\]/is',
        function (array $m): string {
            $url = trim(strip_tags($m[1]));
            $share = sb_share_parse(html_entity_decode($url, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            if (!empty($share['ok'])) return '<p>' . sb_share_marker($share) . '</p>';
            return filter_var($url, FILTER_VALIDATE_URL)
                ? '<p><a href="' . htmlspecialchars($url, ENT_QUOTES) . '">' . htmlspecialchars($url, ENT_QUOTES) . '</a></p>'
                : '';
        },
        $html
    ) ?? $html;

    return $html;
}

/**
 * Reduce arbitrary HTML to a safe post body: an element allowlist (anything
 * unknown is unwrapped, keeping its children), a per-element attribute
 * allowlist, href/src scheme validation, and every on* handler removed.
 * Idempotent.
 *
 * @param array $opts  keep_classes (bool, default false),
 *                     allow_iframe_hosts (string[] of hostnames, default [])
 */
function sb_sanitize_body_html(string $html, array $opts = []): string
{
    $html = trim($html);
    if ($html === '') return '';

    $keepClasses = !empty($opts['keep_classes']);
    $iframeHosts = array_map('strtolower', $opts['allow_iframe_hosts'] ?? []);

    // Elements kept as-is (subject to attribute filtering).
    static $allow = [
        'p', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'ul', 'ol', 'li',
        'blockquote', 'pre', 'code', 'hr', 'br', 'figure', 'figcaption',
        'table', 'thead', 'tbody', 'tfoot', 'tr', 'th', 'td', 'caption',
        'a', 'strong', 'em', 'b', 'i', 'u', 's', 'sup', 'sub', 'mark',
        'del', 'ins', 'abbr', 'img',
    ];
    // Elements removed together with their entire subtree.
    static $kill = [
        'script', 'style', 'noscript', 'form', 'input', 'button', 'select',
        'textarea', 'object', 'embed', 'link', 'meta', 'base', 'title',
        'svg', 'math', 'iframe',
    ];

    $dom  = new DOMDocument();
    $prev = libxml_use_internal_errors(true);
    $dom->loadHTML(
        '<?xml encoding="UTF-8"><div id="sb-sanitize-root">' . $html . '</div>',
        LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD
    );
    libxml_clear_errors();
    libxml_use_internal_errors($prev);

    $xp   = new DOMXPath($dom);
    $root = $xp->query('//*[@id="sb-sanitize-root"]')->item(0);
    if (!$root instanceof DOMElement) return '';

    // 1. Comments (primary Gutenberg-marker defence, belt-and-braces).
    foreach (iterator_to_array($xp->query('//comment()')) as $c) {
        $c->parentNode?->removeChild($c);
    }

    // 2. Kill-list — remove element + subtree. An <iframe> to a whitelisted
    //    host is rescued to a plain link so an embed isn't silently lost.
    foreach (iterator_to_array($xp->query('//*')) as $el) {
        if (!$el instanceof DOMElement || $el->parentNode === null) continue;
        $tag = strtolower($el->nodeName);
        if (!in_array($tag, $kill, true)) continue;
        if ($tag === 'iframe') {
            $src  = trim($el->getAttribute('src'));
            $host = strtolower((string) parse_url($src, PHP_URL_HOST));
            if ($host !== '' && in_array($host, $iframeHosts, true)) {
                $link = $dom->createElement('a');
                $link->setAttribute('href', $src);
                $link->textContent = $src;
                $p = $dom->createElement('p');
                $p->appendChild($link);
                $el->parentNode->replaceChild($p, $el);
                continue;
            }
        }
        $el->parentNode->removeChild($el);
    }

    // 3. Unwrap non-allowlisted elements (keep their children). Repeated
    //    passes because unwrapping can expose a nested non-allowlisted parent.
    $schemeOk = static function (string $url, bool $allowMailto): bool {
        $url = trim($url);
        if ($url === '') return false;
        if (str_starts_with($url, '/') || str_starts_with($url, '#')) return true;   // root-relative / anchor
        if (preg_match('/^(javascript|vbscript|data)\s*:/i', $url)) return false;
        if (preg_match('#^https?://#i', $url)) return true;
        if ($allowMailto && preg_match('/^mailto:/i', $url)) return true;
        // Scheme-relative or bare relative — treat relative as ok, reject unknown schemes.
        return (bool) !preg_match('/^[a-z][a-z0-9+.\-]*:/i', $url);
    };

    for ($pass = 0; $pass < 8; $pass++) {
        $changed = false;
        foreach (iterator_to_array($xp->query('//*')) as $el) {
            if (!$el instanceof DOMElement || $el->parentNode === null) continue;
            $tag = strtolower($el->nodeName);
            if ($tag === 'div' && $el->getAttribute('id') === 'sb-sanitize-root') continue;
            if (in_array($tag, $allow, true)) continue;
            // Unwrap.
            while ($el->firstChild) {
                $el->parentNode->insertBefore($el->firstChild, $el);
            }
            $el->parentNode->removeChild($el);
            $changed = true;
        }
        if (!$changed) break;
    }

    // 4. Attribute allowlist on survivors + on* strip + scheme checks.
    foreach (iterator_to_array($xp->query('//*')) as $el) {
        if (!$el instanceof DOMElement) continue;
        $tag = strtolower($el->nodeName);
        if ($tag === 'div' && $el->getAttribute('id') === 'sb-sanitize-root') continue;

        foreach (iterator_to_array($el->attributes ?? []) as $attr) {
            $name = strtolower($attr->nodeName);
            $val  = $attr->nodeValue ?? '';
            $keep = false;

            if ($name === 'title') {
                $keep = true;
            } elseif ($name === 'class' && $keepClasses) {
                $keep = true;
            } elseif ($tag === 'a' && $name === 'href') {
                $keep = $schemeOk($val, true);
            } elseif ($tag === 'a' && in_array($name, ['rel', 'target'], true)) {
                $keep = true;
            } elseif ($tag === 'img' && $name === 'src') {
                $keep = $schemeOk($val, false);
            } elseif ($tag === 'img' && in_array($name, ['alt', 'width', 'height'], true)) {
                $keep = true;
            } elseif ($tag === 'img' && $name === 'data-source-url') {
                // Luminal where a picture copied to this site came from (lib/localize.php); http(s) only
                $keep = (bool) preg_match('#^https?://#i', trim($val));
            } elseif ($tag === 'img' && $name === 'data-align') {
                // The post editor's resize/align control (D-292). Styling is
                // entirely in sb_article_css()'s `article img[data-align=…]`
                // rules, so only the four known values are worth keeping.
                $keep = in_array(strtolower($val), ['left', 'center', 'right', 'full'], true);
            } elseif (in_array($tag, ['td', 'th'], true) && in_array($name, ['colspan', 'rowspan'], true)) {
                $keep = true;
            } elseif ($tag === 'ol' && in_array($name, ['start', 'type'], true)) {
                $keep = true;
            }

            if (!$keep) {
                $el->removeAttribute($attr->nodeName);
            }
        }

        // Force rel=noopener on target=_blank links.
        if ($tag === 'a' && strtolower($el->getAttribute('target')) === '_blank') {
            $rel = trim($el->getAttribute('rel') . ' noopener');
            $rel = implode(' ', array_unique(preg_split('/\s+/', $rel) ?: ['noopener']));   // Luminal never "noopener … noopener"
            $el->setAttribute('rel', trim(preg_replace('/\s+/', ' ', $rel) ?? 'noopener'));
        }
        // An <a> whose href was rejected becomes a bare span-equivalent — unwrap it.
        if ($tag === 'a' && !$el->hasAttribute('href')) {
            while ($el->firstChild) {
                $el->parentNode?->insertBefore($el->firstChild, $el);
            }
            $el->parentNode?->removeChild($el);
        }
        // An <img> with no valid src is useless.
        if ($tag === 'img' && !$el->hasAttribute('src')) {
            $el->parentNode?->removeChild($el);
        }
    }

    // 5. Serialise the root's inner HTML.
    $out = '';
    foreach ($root->childNodes as $child) {
        $out .= $dom->saveHTML($child);
    }
    $out = preg_replace('/<\?xml encoding="UTF-8"\?>\s*/', '', $out) ?? $out;
    return trim($out);
}

/**
 * Render-time gate for a stored post body (BL-155). sb_save_post() keeps the
 * body exactly as the editor / importer / an agent produced it -- untrusted
 * markup that only the importer sanitised until now. This runs the same
 * allowlist at render, so a <script>, an on* handler or a data: URL in a
 * hand-edited or agent-written post can't reach a reader, while stored HTML
 * stays fully editable.
 *
 * Runs BEFORE sb_resolve_media()/sb_extract_media(): {{media:…}} markers are
 * plain text and pass straight through, and the players those expand to
 * (our own markup, iframes included) are never fed back through the filter.
 * A raw pasted <iframe> to a known video host is downgraded to a link rather
 * than dropped silently; {{media:…}} is the supported embed path.
 *
 * Memoised per request -- sb_render_post_body() and its callers can touch the
 * same body more than once on one page.
 */
function sb_render_body_html(string $html): string
{
    if ($html === '') return '';
    static $memo = [];
    $key = md5($html);
    if (isset($memo[$key])) return $memo[$key];

    return $memo[$key] = sb_sanitize_body_html($html, [
        'allow_iframe_hosts' => [
            'www.youtube.com', 'youtube.com', 'www.youtube-nocookie.com',
            'player.vimeo.com', 'w.soundcloud.com',
        ],
    ]);
}
