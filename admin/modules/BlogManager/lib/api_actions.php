<?php
/**
 * Luminal CMS — BlogManager 2.0: admin API actions (no I/O of its own; blog_api.php does auth, CSRF and output)
 * @file /admin/modules/BlogManager/lib/api_actions.php
 *
 * Developed for & licensed to Brightborn Group for Luminal CMS by Tim Morgan & Morphient AI
 *
 * Ported from SiteBlogApi.php (posts, series, authors, uploads, import, export), hardened per
 * PLAN B7.2: every change is POST-only with the X-CSRF-Token (checked in blog_api.php), GET never
 * writes, and roles are split: staff writes posts/series/authors/images; admin also changes settings,
 * imports and exports. Layout and widgets tabs are later phases; there are no plans (nothing is sold).
 *
 *   bm_api_dispatch(string $action, array $in, bool $isPost, string $role): array   → ['ok'=>bool, ...]
 *   Throws BmApiError(message, http code) on refusal.
 */
declare(strict_types=1);

require_once __DIR__ . '/engine.php';
require_once __DIR__ . '/featured.php';   // the first picture becomes the featured image
require_once __DIR__ . '/thumbs.php';     // local card thumbnails (+ a local copy of a remote featured image)
require_once __DIR__ . '/localize.php';   // pictures from other sites copied to this site's store, captioned

final class BmApiError extends \RuntimeException {}

/** Reads (GET is allowed; nothing here writes). Everything else needs POST. */
function bm_api_reads(): array
{
    return ['status', 'list_posts', 'get_post', 'list_series', 'get_series', 'list_authors', 'export_native', 'export_markdown', 'import_jobs',
            'readers_list', 'readers_export', 'comments_list'];
}

/** Actions that need the admin role (the rest need staff). */
function bm_api_admin_only(): array
{
    return ['save_config', 'export_native', 'export_markdown', 'import_analyze', 'import_commit', 'import_jobs',
            'readers_list', 'readers_export', 'reader_remove', 'reader_ban', 'readers_sync', 'notify_run'];
}

function bm_api_fail(string $msg, int $code = 400): never
{
    throw new BmApiError($msg, $code);
}

/** Only the fields an editor may set; everything else on the stored post is kept as it is. */
function bm_api_post_fields(array $in): array
{
    $out = [];
    foreach (['title', 'excerpt', 'status', 'access_tier', 'category', 'author', 'featured_image'] as $k) {
        if (array_key_exists($k, $in)) $out[$k] = is_string($in[$k]) ? trim($in[$k]) : '';
    }
    if (array_key_exists('body_html', $in)) $out['body_html'] = (string) $in['body_html'];
    if (array_key_exists('author_id', $in)) $out['author_id'] = ($in['author_id'] ?? '') !== '' ? (string) $in['author_id'] : null;
    if (array_key_exists('series_key', $in)) {
        $sk = sb_slugify((string) ($in['series_key'] ?? ''));
        $out['series_key'] = $sk !== '' ? $sk : null;
    }
    if (array_key_exists('series_order', $in)) {
        $out['series_order'] = ($in['series_order'] === '' || $in['series_order'] === null) ? null : max(1, (int) $in['series_order']);
    }
    if (array_key_exists('tags', $in)) {
        $tags = is_array($in['tags']) ? $in['tags'] : explode(',', (string) $in['tags']);
        $clean = [];
        foreach ($tags as $t) { $t = sb_slugify((string) $t); if ($t !== '' && !in_array($t, $clean, true)) $clean[] = $t; }
        $out['tags'] = array_slice($clean, 0, 30);
    }
    if (array_key_exists('publish_at', $in)) {
        $raw = trim((string) ($in['publish_at'] ?? ''));
        if ($raw === '') $out['publish_at'] = null;
        else {
            $t = strtotime($raw);
            if ($t === false) bm_api_fail('The publish date is not a date.');
            $out['publish_at'] = gmdate('Y-m-d\TH:i:s\Z', $t);
        }
    }
    if (isset($in['seo']) && is_array($in['seo'])) {
        $seo = [];
        foreach (['meta_title', 'meta_description', 'og_image', 'canonical_url'] as $k) $seo[$k] = trim((string) ($in['seo'][$k] ?? ''));
        if ($seo['canonical_url'] !== '' && !preg_match('#^https://[^\s"<>]+$#i', $seo['canonical_url'])) bm_api_fail('The canonical address must start with https://');
        $out['seo'] = $seo;
    }
    foreach (['featured_image'] as $k) {
        if (isset($out[$k]) && $out[$k] !== '' && !preg_match('#^(https?://[^\s"<>]+|/[^\s"<>]*)$#i', $out[$k])) bm_api_fail('The image address must be https://… or /media/…');
    }
    if (array_key_exists('allow_comments', $in)) {   // null = the site setting
        $ac = $in['allow_comments'];
        $out['allow_comments'] = in_array($ac, ['open', 'closed', 'off'], true) ? $ac : null;
    }
    if (isset($out['status']) && !in_array($out['status'], ['draft', 'scheduled', 'published'], true)) $out['status'] = 'draft';
    if (isset($out['access_tier'])) $out['access_tier'] = sb_tier_save($out['access_tier']);   // open | free (no paid tier, round 2)
    if (isset($out['title'])) $out['title'] = mb_substr($out['title'], 0, 300);
    if (isset($out['excerpt'])) $out['excerpt'] = mb_substr($out['excerpt'], 0, 2000);
    return $out;
}

/** the autosave intervals offered in Settings (seconds). */
const BM_AUTOSAVE_INTERVALS = [30, 60, 120];

/** grid cards: approved / waiting comments per post slug. Read-only; only existing thread files. */
function bm_api_comment_counts(): array
{
    if (!bm_api_readers() || !function_exists('bmc_keys')) return [];
    $out = [];
    foreach (bmc_keys() as $k) {
        if (bmc_is_episode($k)) continue;
        $a = 0; $p = 0;
        foreach (bmc_load($k) as $c) { $st = $c['status'] ?? ''; if ($st === 'approved') $a++; elseif ($st === 'pending') $p++; }
        if ($a || $p) $out[$k] = ['approved' => $a, 'pending' => $p];
    }
    return $out;
}

/** The migrated-markup flag after a save (B3's rule when shipped; same rule built in otherwise). */
function bm_api_legacy_flag(array $stored, array $post): array
{
    if (function_exists('lm_legacy_flag_apply')) return lm_legacy_flag_apply($stored, $post);
    $f = dirname(__DIR__) . '/lib/legacy_flag.php';
    if (is_file($f)) { require_once $f; if (function_exists('lm_legacy_flag_apply')) return lm_legacy_flag_apply($stored, $post); }
    if (empty($stored['legacy_markup'])) { unset($post['legacy_markup']); return $post; }
    if ((string) ($post['body_html'] ?? '') !== (string) ($stored['body_html'] ?? '')) unset($post['legacy_markup']);
    else $post['legacy_markup'] = true;
    return $post;
}

/** Save a post from the editor. The stored record is the base; only editable fields overlay it. */
function bm_api_save_post(array $in): array
{
    $orig = sb_slugify((string) ($in['original_slug'] ?? ''));
    $stored = $orig !== '' ? sb_load_post($orig) : null;
    if ($orig !== '' && !$stored) bm_api_fail('That post no longer exists. Reload the list.', 404);
    $fields = bm_api_post_fields($in);
    /* autosave: only ever a draft. A post that is published or scheduled is never autosaved
       (there is no revision copy: its one file IS the live post), and whatever the Status box says, an
       autosave stores 'draft', so it can never publish a post or queue its new-post email. */
    $auto = !empty($in['autosave']);
    if ($auto) {
        if ($stored && (string) ($stored['status'] ?? 'draft') !== 'draft') bm_api_fail('Autosave is off for published and scheduled posts: press Save to update it.', 409);
        $fields['status'] = 'draft';
    }

    if ($stored) {
        $post = array_merge($stored, $fields);
        /* The address follows the title while a draft is unlocked;
           an explicit new address is accepted only while the post has never been published. */
        $want = sb_slugify((string) ($in['slug'] ?? ''));
        if ($want !== '' && $want !== $stored['slug']) {
            if (!empty($stored['slug_locked'])) bm_api_fail('A published post keeps its address. Duplicate it to use a new one.');
            if (is_file(sb_posts_dir() . '/' . $want . '.json')) bm_api_fail('Another post already uses /blog/' . $want . '.');
            $p = bm_slug_problem($want);
            if ($p !== '') bm_api_fail($p);
            $post['slug'] = $want;
            $post['original_slug'] = $stored['slug'];
            $post['slug_locked'] = true;   // chosen by hand: stop following the title
        }
        $post = bm_api_legacy_flag($stored, $post);
    } else {
        $post = $fields;
        unset($post['legacy_markup']);
        $want = sb_slugify((string) ($in['slug'] ?? ''));
        if ($want !== '') {
            if (is_file(sb_posts_dir() . '/' . $want . '.json')) bm_api_fail('Another post already uses /blog/' . $want . '.');
            $p = bm_slug_problem($want);
            if ($p !== '') bm_api_fail($p);
            $post['slug'] = $want;
            $post['slug_locked'] = true;
        } else {
            $post['slug'] = '';
        }
        if (!isset($post['access_tier'])) $post['access_tier'] = (string) (sb_get_config()['default_access_tier'] ?? 'open');
    }
    if (($post['series_key'] ?? null) !== null && !sb_get_series((string) $post['series_key'])) bm_api_fail('That series does not exist.');
    /* pictures from other sites → this site's store, captioned "Source: …" — on every save, body
       sent or not (an old-blog post's body is only sent once its text changes; the 12-05 post is one). Only the
       picture's address changes and a <figure> goes round it; the old-blog flag stays as it was. Pictures already
       looked at carry data-source-url, so a save never fetches the same one twice. Then featured image + thumbnail. */
    $loc = ['added' => [], 'failed' => [], 'changed' => false];
    if (trim((string) ($post['body_html'] ?? '')) !== '') {
        $loc = bm_localize_body((string) ($post['body_html'] ?? ''));
        if ($loc['changed']) $post['body_html'] = $loc['html'];
    }
    $post = bm_featured_apply($stored, $post, $in);
    $post = bm_thumb_apply($post);

    $oldFile = $stored && ($post['slug'] ?? '') !== $stored['slug'] ? sb_posts_dir() . '/' . $stored['slug'] . '.json' : '';
    $res = sb_save_post($post);
    if (empty($res['ok'])) bm_api_fail((string) ($res['error'] ?? 'Could not save.'));
    if ($oldFile !== '' && is_file($oldFile) && $res['post']['slug'] !== $stored['slug']) { @unlink($oldFile); sb_rebuild_post_index(); }
    /* this save made the post live → queue the new-post email (only when the site has it on). */
    $queued = null;
    if (bm_api_readers()) { try { $queued = bmn_after_save($stored, $res['post']); } catch (\Throwable $e) { error_log('[BlogManager notify] ' . $e->getMessage()); } }
    return ['ok' => true, 'post' => $res['post'], 'is_new' => !$stored, 'warning' => $res['warning'] ?? null,
            'url' => bm_post_url_for_admin($res['post']), 'notify_queued' => $queued, 'autosave' => $auto,
            'body_changed' => $loc['changed'], 'localized' => ['added' => count($loc['added']), 'failed' => count($loc['failed'])]];
}

function bm_post_url_for_admin(array $p): string
{
    $u = '/blog/' . rawurlencode((string) $p['slug']);
    if (!bm_post_is_live($p)) $u .= '?bp=' . rawurlencode((string) ($p['preview_token'] ?? ''));
    return $u;
}

/** A migrated post whose old file still exists cannot be deleted: the old file would come back. */
function bm_api_delete_post(string $slug): array
{
    $post = $slug !== '' ? sb_load_post($slug) : null;
    if (!$post) bm_api_fail('Post not found.', 404);
    if (!empty($post['legacy']['source']) && is_file(sb_site_root() . '/' . ltrim((string) $post['legacy']['source'], '/'))) {
        bm_api_fail('This post came from the old blog, whose copy is kept as the rollback. Set it to Draft to take it off the site.');
    }
    return ['ok' => sb_delete_post($slug)];
}

/** Store an uploaded image under media/images/blog/{posts,authors}/. */
function bm_api_upload_image(array $file, string $kind): array
{
    if (empty($file['tmp_name']) || !is_file($file['tmp_name']) || (!is_uploaded_file($file['tmp_name']) && empty($GLOBALS['BM_TEST_UPLOADS']))) bm_api_fail('No file received.');
    $max = $kind === 'author' ? 4 : 10;
    if ((int) ($file['size'] ?? filesize($file['tmp_name'])) > $max * 1024 * 1024) bm_api_fail('The image must be under ' . $max . ' MB.');
    $info = @getimagesize($file['tmp_name']);
    $ext = match ($info['mime'] ?? '') { 'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp', default => '' };
    if ($ext === '') bm_api_fail('Only JPG, PNG, GIF or WebP images are allowed.');
    $dir = sb_ensure_dir($kind === 'author' ? sb_avatars_dir() : sb_post_images_dir());
    $name = ($kind === 'author' ? 'author_' : 'post_') . date('Ymd') . '_' . bin2hex(random_bytes(6)) . '.' . $ext;
    $dest = $dir . '/' . $name;
    /* Re-encode through GD, which drops anything that is not pixels (image/PHP polyglots). An animated GIF
       would lose its frames, so it is kept as uploaded: the name and extension are ours, so it is never run. */
    $animated = $ext === 'gif' && sb_gif_is_animated($file['tmp_name']);
    $ok = false;
    if (!$animated && extension_loaded('gd')) {
        $src = match ($ext) {
            'jpg' => @imagecreatefromjpeg($file['tmp_name']), 'png' => @imagecreatefrompng($file['tmp_name']),
            'gif' => @imagecreatefromgif($file['tmp_name']), 'webp' => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($file['tmp_name']) : false,
        };
        if (!$src) bm_api_fail('The image could not be read.');
        if ($ext !== 'jpg') { imagealphablending($src, false); imagesavealpha($src, true); }
        $ok = match ($ext) {
            'jpg' => @imagejpeg($src, $dest, 88), 'png' => @imagepng($src, $dest, 6),
            'gif' => @imagegif($src, $dest), 'webp' => function_exists('imagewebp') ? @imagewebp($src, $dest, 88) : false,
        };
        imagedestroy($src);
    } elseif ($animated) {
        $ok = is_uploaded_file($file['tmp_name']) ? @move_uploaded_file($file['tmp_name'], $dest) : @copy($file['tmp_name'], $dest);
    }
    if (!$ok || !is_file($dest)) bm_api_fail('Could not store the image.');
    @chmod($dest, 0664);
    $kind === 'author' ? sb_downscale_image_file($dest, 512, 512) : sb_downscale_image_file($dest, 2000, 2000);
    $size = @getimagesize($dest) ?: [0, 0];
    return ['ok' => true, 'url' => sb_image_url($dest), 'width' => (int) $size[0], 'height' => (int) $size[1]];
}

function bm_api_save_config(array $in): array
{
    $cfg = sb_get_config();
    $out = $cfg;
    foreach (['blog_title' => 120, 'blog_tagline' => 200, 'blog_description' => 600, 'default_author' => 120] as $k => $len) {
        if (array_key_exists($k, $in)) $out[$k] = mb_substr(trim((string) $in[$k]), 0, $len);
    }
    if (array_key_exists('posts_per_page', $in)) $out['posts_per_page'] = max(1, min(60, (int) $in['posts_per_page']));
    if (array_key_exists('hero_count', $in)) $out['hero_count'] = max(1, min(12, (int) $in['hero_count']));
    if (array_key_exists('feed_items', $in)) $out['feed_items'] = max(1, min(100, (int) $in['feed_items']));
    if (array_key_exists('hero_carousel', $in)) $out['hero_carousel'] = !empty($in['hero_carousel']);
    if (array_key_exists('import_sideload_images', $in)) $out['import_sideload_images'] = !empty($in['import_sideload_images']);
    /* autosave drafts while editing (default off) and how often */
    if (array_key_exists('autosave_enabled', $in)) $out['autosave_enabled'] = !empty($in['autosave_enabled']) && $in['autosave_enabled'] !== 'false';
    if (array_key_exists('autosave_interval', $in)) {
        $iv = (int) $in['autosave_interval'];
        if (!in_array($iv, BM_AUTOSAVE_INTERVALS, true)) bm_api_fail('Pick one of the listed autosave intervals.');
        $out['autosave_interval'] = $iv;
    }
    if (array_key_exists('default_access_tier', $in) && in_array($in['default_access_tier'], ['open', 'free', 'paid'], true)) $out['default_access_tier'] = sb_tier_save($in['default_access_tier']);
    if (array_key_exists('engine', $in)) $out['engine'] = ($in['engine'] === 'off') ? 'off' : 'on';
    /* readers */
    foreach (['readers_enabled', 'signup_under_posts', 'newsletter_sync', 'comments_enabled', 'podcast_comments', 'article_comments', 'comment_notify_owner', 'publish_notify_enabled'] as $k) {
        if (array_key_exists($k, $in)) $out[$k] = !empty($in[$k]) && $in[$k] !== 'false';
    }
    if (array_key_exists('comment_moderation', $in) && in_array($in['comment_moderation'], ['first', 'all', 'none'], true)) $out['comment_moderation'] = $in['comment_moderation'];
    if (array_key_exists('signup_heading', $in)) $out['signup_heading'] = mb_substr(trim(strip_tags((string) $in['signup_heading'])), 0, 120);
    /* round 2: the member dashboard's ads/offers slot and marketplace section */
    if (array_intersect_key($in, ['dashboard_ad_slot' => 1, 'dashboard_market_shortcodes' => 1]) && !bm_api_readers()) bm_api_fail('The reader side is not installed.', 500);
    if (array_key_exists('dashboard_ad_slot', $in)) {
        $slot = (string) $in['dashboard_ad_slot'];
        if (!in_array($slot, BMR_DASH_SLOTS, true)) bm_api_fail('Pick one of the listed ad slots.');
        $out['dashboard_ad_slot'] = $slot;
    }
    if (array_key_exists('dashboard_market_heading', $in)) $out['dashboard_market_heading'] = mb_substr(trim(strip_tags((string) $in['dashboard_market_heading'])), 0, 80);
    if (array_key_exists('dashboard_market_text', $in)) $out['dashboard_market_text'] = mb_substr(trim(strip_tags((string) $in['dashboard_market_text'])), 0, 600);
    if (array_key_exists('dashboard_market_shortcodes', $in)) {
        $raw = trim((string) $in['dashboard_market_shortcodes']);
        $clean = bmr_dash_shortcodes_clean($raw);
        if ($raw !== '' && $clean === '') bm_api_fail('The marketplace takes only these shortcodes: ' . implode(', ', array_map(fn($n) => '[[' . $n . ' …]]', BMR_DASH_SHORTCODES)) . '.');
        $out['dashboard_market_shortcodes'] = $clean;
    }
    if (array_key_exists('comment_notify_email', $in)) {
        $e = strtolower(trim((string) $in['comment_notify_email']));
        if ($e !== '' && (!filter_var($e, FILTER_VALIDATE_EMAIL) || preg_match('/[\r\n<>"]/', $e))) bm_api_fail('The address for comment emails does not look right.');
        $out['comment_notify_email'] = $e;
    }
    if (!empty($out['comment_notify_owner']) && ($out['comment_notify_email'] ?? '') === '') bm_api_fail('Add the address that should get the comment emails, or turn them off.');
    /* the new-post email only ever covers posts that go live after it was switched on (never the back catalogue) */
    if (!empty($out['publish_notify_enabled']) && empty($cfg['publish_notify_enabled'])) $out['publish_notify_since'] = gmdate('Y-m-d\TH:i:s\Z');
    if (empty($out['publish_notify_enabled'])) $out['publish_notify_since'] = '';
    if ($out['blog_title'] === '') $out['blog_title'] = 'Blog';
    if (!sb_save_config($out)) bm_api_fail('Could not save the settings.', 500);
    return ['ok' => true, 'config' => $out];
}

/**
 * The dispatcher. $role is the signed-in user's normalised role ('admin' covers superadmin).
 * blog_api.php has already refused a POST without the right Origin and X-CSRF-Token.
 */
/** the reader side, when this install has it. */
function bm_api_readers(): bool
{
    if (function_exists('bmn_after_save')) return true;
    $f = __DIR__ . '/public.php';
    if (!is_file($f)) return false;
    require_once $f;
    return function_exists('bmn_after_save');
}

/** actions: Readers tab (admin), Comments tab (staff + admin; ban is admin), new-post email. */
function bm_api_readers_dispatch(string $action, array $in, string $role): ?array
{
    if (!bm_api_readers()) return null;
    switch ($action) {
        case 'readers_list': {
            return ['ok' => true, 'readers' => bmr_admin_list(), 'newsletter' => bmr_nl_info(), 'outbox' => bmn_status(), 'config' => bmr_config()];
        }
        case 'readers_export':
            $tmp = tempnam(sys_get_temp_dir(), 'bmr');
            file_put_contents($tmp, "\xEF\xBB\xBF" . bmr_export_csv());
            return ['__download' => ['path' => $tmp, 'name' => 'readers-' . bmr_host() . '-' . gmdate('Ymd') . '.csv', 'type' => 'text/csv; charset=utf-8']];
        case 'readers_sync':   return ['ok' => true, 'sync' => bmr_nl_reconcile(), 'readers' => bmr_admin_list()];
        case 'reader_remove': {
            if (!bmr_remove((string) ($in['id'] ?? ''))) bm_api_fail('That reader is not there any more.', 404);
            return ['ok' => true, 'readers' => bmr_admin_list()];
        }
        case 'reader_ban': {
            $rid = (string) ($in['id'] ?? '');
            $ban = ($in['ban'] ?? true) !== false;
            if (!bmr_set_ban($rid, $ban)) bm_api_fail('That reader is not there any more.', 404);
            $gone = ($ban && !empty($in['delete_pending'])) ? bmc_delete_by_reader($rid, true) : 0;
            return ['ok' => true, 'removed_comments' => $gone];
        }
        case 'comments_list': {
            $st = (string) ($in['status'] ?? '');
            $ty = (string) ($in['type'] ?? '');                                  // '' (all) | post | article | episode; | page
            return ['ok' => true, 'comments' => bmc_all(in_array($st, ['pending', 'approved'], true) ? $st : null, 500, in_array($ty, ['post', 'article', 'episode', 'page'], true) ? $ty : null), 'pending' => bmc_pending_count(), 'config' => bmr_config(), 'can_ban' => $role === 'admin'];
        }
        case 'comment_moderate': {
            $act = (string) ($in['act'] ?? '');
            if (!bmc_moderate((string) ($in['key'] ?? ''), (string) ($in['id'] ?? ''), $act)) bm_api_fail('That comment is not there any more.', 404);
            return ['ok' => true, 'pending' => bmc_pending_count()];
        }
        case 'notify_run':     return ['ok' => true, 'run' => bmn_tick(), 'outbox' => bmn_status()];
    }
    return null;
}

function bm_api_dispatch(string $action, array $in, bool $isPost, string $role, array $files = []): array
{
    if ($action === '') bm_api_fail('Unknown action.');
    if (!$isPost && !in_array($action, bm_api_reads(), true)) bm_api_fail('POST required.', 405);
    if (in_array($action, bm_api_admin_only(), true) && $role !== 'admin') bm_api_fail('Only an admin can do that.', 403);

    /* scheduled posts that went live since the last admin call get their new-post email queued here
       (a public read never writes or mails), and one batch goes out. Never in the way of the action itself. */
    if ($isPost && $action !== 'notify_run' && bm_api_readers()) { try { bmn_tick(); } catch (\Throwable $e) { error_log('[BlogManager notify] ' . $e->getMessage()); } }
    $rd = bm_api_readers_dispatch($action, $in, $role);
    if ($rd !== null) return $rd;

    switch ($action) {
        case 'status': {
            $all = sb_load_post_index();
            $count = ['draft' => 0, 'scheduled' => 0, 'published' => 0];
            foreach ($all as $p) $count[$p['status'] ?? 'draft'] = ($count[$p['status'] ?? 'draft'] ?? 0) + 1;
            $legacyDir = sb_site_root() . '/admin/data/articles';
            $rack = null;   // the header's counters and red badges, refreshed after each change
            $cf = dirname(__DIR__) . '/lib/counts.php';
            if (is_file($cf)) { require_once $cf; try { $rack = bm_counts_data(); } catch (\Throwable $e) { $rack = null; } }
            return ['ok' => true, 'config' => sb_get_config(), 'counts' => $count, 'role' => $role,
                    'legacy_files' => is_dir($legacyDir) ? count(glob($legacyDir . '/*.json') ?: []) : 0,
                    'reserved' => bm_reserved_slugs(), 'rack' => $rack];
        }
        case 'list_posts': {
            $rows = sb_list_posts([], true);
            $cm = bm_api_comment_counts();
            foreach ($rows as &$r) {
                $r['live'] = bm_post_is_live($r); $r['access_tier'] = sb_tier_norm($r['access_tier'] ?? 'open'); $r['effective_tier'] = sb_effective_access_tier($r);
                $r['comments'] = $cm[(string) $r['slug']] ?? ['approved' => 0, 'pending' => 0];   // grid cards
            } unset($r);
            usort($rows, fn($a, $b) => bm_ts($b['updated_at'] ?? '') <=> bm_ts($a['updated_at'] ?? ''));
            return ['ok' => true, 'posts' => $rows];
        }
        case 'get_post': {
            $p = sb_load_post((string) ($in['slug'] ?? ''));
            if (!$p) bm_api_fail('Post not found.', 404);
            unset($p['legacy']['record']);   // the original stays on disk; the editor does not need it
            $p['access_tier'] = sb_tier_norm($p['access_tier'] ?? 'open');   // a stored "paid" shows (and saves) as members (free)
            return ['ok' => true, 'post' => $p, 'url' => bm_post_url_for_admin($p), 'live' => bm_post_is_live($p)];
        }
        case 'save_post':      return bm_api_save_post($in);
        case 'delete_post':    return bm_api_delete_post(sb_slugify((string) ($in['slug'] ?? '')));
        case 'delete_posts': {   // bulk delete from the Posts list. Same rule per post as delete_post; one bad post never stops the rest.
            $slugs = array_values(array_unique(array_filter(array_map(fn($x) => sb_slugify((string) $x), (array) ($in['slugs'] ?? [])))));
            if (!$slugs) bm_api_fail('Select at least one post.');
            if (count($slugs) > 500) bm_api_fail('At most 500 posts at a time.');
            $deleted = []; $skipped = [];
            foreach ($slugs as $sl) {
                try { $r = bm_api_delete_post($sl); if (!empty($r['ok'])) $deleted[] = $sl; else $skipped[] = ['slug' => $sl, 'why' => 'Could not delete.']; }
                catch (BmApiError $e) { $skipped[] = ['slug' => $sl, 'why' => $e->getMessage()]; }
            }
            return ['ok' => true, 'deleted' => $deleted, 'skipped' => $skipped];
        }
        case 'duplicate_post': {
            $r = sb_duplicate_post((string) ($in['slug'] ?? ''));
            if (empty($r['ok'])) bm_api_fail((string) ($r['error'] ?? 'Could not duplicate.'));
            if (isset($r['post']['legacy'])) {   // the copy is a new post, not a migrated one
                unset($r['post']['legacy']);
                sb_write_json(sb_posts_dir() . '/' . $r['post']['slug'] . '.json', $r['post']);
            }
            return $r;
        }

        case 'list_series': {
            $out = [];
            foreach (sb_load_series_map() as $k => $s) { $s['count'] = count(sb_series_members((string) $k, true)); $out[] = $s; }
            return ['ok' => true, 'series' => $out];
        }
        case 'get_series': {
            $key = sb_slugify((string) ($in['key'] ?? ''));
            $s = sb_get_series($key);
            if (!$s) bm_api_fail('Series not found.', 404);
            if (!empty($s['access_tier_override'])) $s['access_tier_override'] = sb_tier_norm($s['access_tier_override']);
            return ['ok' => true, 'series' => $s, 'members' => sb_series_members($key, true), 'order' => sb_series_order_report($key)];
        }
        case 'save_series': {
            $s = ['title' => mb_substr(trim((string) ($in['title'] ?? '')), 0, 200), 'description' => mb_substr(trim((string) ($in['description'] ?? '')), 0, 2000),
                  'type' => (string) ($in['type'] ?? 'blog-series')];
            if (!empty($in['key'])) $s['key'] = (string) $in['key'];
            $ov = (string) ($in['access_tier_override'] ?? '');
            $s['access_tier_override'] = in_array($ov, ['free', 'paid'], true) ? 'free' : null;   // no paid tier
            $r = sb_save_series($s);
            if (empty($r['ok'])) bm_api_fail((string) ($r['error'] ?? 'Could not save.'));
            return $r;
        }
        case 'delete_series': {
            $key = sb_slugify((string) ($in['key'] ?? ''));
            if ($key === '' || !sb_get_series($key)) bm_api_fail('Series not found.', 404);
            foreach (sb_series_members($key, true) as $m) {      // members are kept, just unlinked
                $p = sb_load_post((string) $m['slug']);
                if ($p) { $p['series_key'] = null; $p['series_order'] = null; sb_write_json(sb_posts_dir() . '/' . $p['slug'] . '.json', $p); }
            }
            sb_delete_series($key);
            sb_rebuild_post_index();
            return ['ok' => true];
        }
        case 'reorder_series': {
            $key = sb_slugify((string) ($in['key'] ?? ''));
            $slugs = $in['slugs'] ?? null;
            if ($key === '' || !is_array($slugs) || !sb_get_series($key)) bm_api_fail('Missing series or order.');
            foreach (array_values($slugs) as $i => $slug) {
                $p = sb_load_post((string) $slug);
                if ($p && ($p['series_key'] ?? null) === $key) { $p['series_order'] = $i + 1; sb_write_json(sb_posts_dir() . '/' . $p['slug'] . '.json', $p); }
            }
            sb_rebuild_post_index();
            return ['ok' => true, 'order' => sb_series_order_report($key)];
        }

        case 'list_authors':   return ['ok' => true, 'authors' => sb_authors()];
        case 'save_author': {
            $a = [];
            foreach (['key', 'name', 'type', 'role', 'avatar', 'bio', 'location', 'email'] as $k) if (isset($in[$k])) $a[$k] = mb_substr(trim((string) $in[$k]), 0, $k === 'bio' ? 600 : 200);
            if (isset($in['about'])) $a['about'] = sb_sanitize_body_html((string) $in['about']);
            $a['use_site_logo'] = !empty($in['use_site_logo']);
            $links = [];
            foreach ((array) ($in['links'] ?? []) as $l) {
                $u = trim((string) ($l['url'] ?? ''));
                if ($u !== '' && !preg_match('#^(https?://|/|mailto:)#i', $u)) bm_api_fail('A link must start with https://, / or mailto:');
                $links[] = ['label' => mb_substr(trim((string) ($l['label'] ?? '')), 0, 80), 'url' => $u];
            }
            $a['links'] = $links;
            if (($a['avatar'] ?? '') !== '' && !preg_match('#^(https://[^\s"<>]+|/media/[^\s"<>]+)$#i', $a['avatar'])) bm_api_fail('The picture must be https://… or /media/…');
            $r = sb_save_author($a);
            if (empty($r['ok'])) bm_api_fail((string) ($r['error'] ?? 'Could not save.'));
            return $r;
        }
        case 'delete_author': {
            $key = sb_slugify((string) ($in['key'] ?? ''));
            if (!sb_delete_author($key)) bm_api_fail('Author not found.', 404);
            return ['ok' => true];
        }

        case 'upload_image':   return bm_api_upload_image((array) ($files['file'] ?? []), ($in['kind'] ?? '') === 'author' ? 'author' : 'post');
        case 'localize_image': {   // the editor's drop / paste of a picture from another site (POST, staff)
            $r = bm_localize_one((string) ($in['url'] ?? ''));
            return ['ok' => true, 'saved' => $r['ok'], 'url' => $r['url'], 'label' => $r['label'], 'error' => $r['error']];
        }
        case 'save_config':    return bm_api_save_config($in);

        case 'export_native':
        case 'export_markdown':
        case 'import_analyze':
        case 'import_commit':
        case 'import_jobs': {
            $f = __DIR__ . '/import_export.php';
            if (!is_file($f)) bm_api_fail('Import and export are not installed on this site.', 501);
            require_once $f;
            return bm_ie_dispatch($action, $in, $files);
        }
    }
    bm_api_fail('Unknown action.');
}
