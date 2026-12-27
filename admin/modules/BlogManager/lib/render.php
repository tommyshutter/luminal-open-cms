<?php
/**
 * Luminal CMS — BlogManager 2.0: public rendering (Luminal glue around the SiteBlog engine)
 * @file /admin/modules/BlogManager/lib/render.php
 *
 * Developed for & licensed to Brightborn Group for Luminal CMS by Tim Morgan & Morphient AI
 *
 * Phase 1. Blog pages render INSIDE the site's own header and footer (the article.php
 * pattern), never as a separate themed page: the original sb_r_layout() printed whole <!doctype> pages
 * with their own logo/background system, which would drift from the site around it.
 * The markup of the post body, teaser, series navigation, course position, author card and
 * gate follows SiteBlogRenderer.php (sb_render_post_body, sb_r_author_card, sb_render_feed)
 * and SiteBlogWidget.php (sb_render_latest / _post_embed / _series_embed).
 *
 *   bm_article_for_slug($slug)   article.php: a blog post in article.php's own shape, or null
 *   bm_post_is_unpublished($slug) article.php: a blog post exists here and is not live yet (draft/scheduled)
 *   bm_blog_shortcode($attrs)    [[blog]]: hero carousel + every post (+ category tabs)
 *   bm_latest_shortcode / bm_post_shortcode / bm_series_shortcode   the widgets
 *   bm_route($r, $k)             /blog/series|tag|author/<k>, /blog/feed(.xml); account/api/unsubscribe
 */
declare(strict_types=1);

require_once __DIR__ . '/engine.php';
require_once __DIR__ . '/featured.php';   // first picture = featured image; the page never draws it twice
require_once __DIR__ . '/thumbs.php';     // cards use the local thumbnail (bm_card_image)

function bm_h($s): string { return htmlspecialchars((string) $s, ENT_QUOTES | ENT_HTML5, 'UTF-8'); }
function bm_post_url(string $slug): string { return '/blog/' . rawurlencode($slug); }
function bm_site_host(): string
{
    $h = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
    return preg_match('/^[a-z0-9.-]+(:\d+)?$/', $h) ? $h : 'localhost';
}
function bm_base_url(): string { return 'https://' . bm_site_host(); }
function bm_date_label(string $iso, string $fmt = 'M j, Y'): string { $t = bm_ts($iso); return $t ? date($fmt, $t) : ''; }

/** The body a reader may see, sanitised at render, media markers resolved. */
function bm_post_body_html(array $post): string
{
    $raw = (string) ($post['body_html'] ?? '');
    if ($raw === '') return '';
    /* Migrated posts keep their Tailwind classes (same tag/attribute allowlist; script/on* still stripped). */
    $clean = !empty($post['legacy_markup'])
        ? sb_sanitize_body_html($raw, ['keep_classes' => true, 'allow_iframe_hosts' => ['www.youtube.com', 'youtube.com', 'www.youtube-nocookie.com', 'player.vimeo.com', 'w.soundcloud.com']])
        : sb_render_body_html($raw);
    /* a supported bare URL alone in its own paragraph (old and imported posts too) resolves like a marker. */
    return sb_resolve_media(sb_share_autoembed($clean), bm_site_host());
}

/** the excerpt as the post's standfirst (dek) under the title, like other blog software.
 *  Escaped; nothing when empty. A members post that is still locked already shows it ($lead in bm_gate_html). */
function bm_dek_html(array $post): string
{
    $x = trim((string) ($post['excerpt'] ?? ''));
    return $x === '' ? '' : '<p class="bm-dek">' . bm_h($x) . '</p>';
}

/** the original course "Lesson N of M" line (blog-series stay quiet). */
function bm_lesson_line(array $post): string
{
    if (empty($post['series_key'])) return '';
    $s = sb_get_series((string) $post['series_key']);
    if (!$s || ($s['type'] ?? '') !== 'course') return '';
    $pos = sb_series_position((string) $post['series_key'], (string) $post['slug']);
    if (!$pos) return '';
    return '<p class="bm-lesson-pos"><a href="/blog/series/' . bm_h($post['series_key']) . '">' . bm_h($s['title'] ?? '')
        . '</a> &middot; Lesson ' . (int) $pos['index'] . ' of ' . (int) $pos['total'] . '</p>';
}

function bm_series_nav_html(array $post): string
{
    if (empty($post['series_key'])) return '';
    $s = sb_get_series((string) $post['series_key']);
    if (!$s) return '';
    $nav = sb_series_nav((string) $post['series_key'], (string) $post['slug']);
    $label = ($s['type'] ?? '') === 'course' ? 'lesson' : 'post';
    return '<nav class="bm-series-nav" aria-label="' . bm_h($s['title'] ?? 'Series') . '">'
        . ($nav['prev'] ? '<a rel="prev" href="' . bm_h(bm_post_url($nav['prev']['slug'])) . '">&larr; Previous ' . $label . '</a>' : '<span></span>')
        . '<a href="/blog/series/' . bm_h($post['series_key']) . '">' . bm_h($s['title'] ?? 'Series') . '</a>'
        . ($nav['next'] ? '<a rel="next" href="' . bm_h(bm_post_url($nav['next']['slug'])) . '">Next ' . $label . ' &rarr;</a>' : '<span></span>')
        . '</nav>';
}

/** the original byline card, linking to /blog/author/<key>. */
function bm_author_card(array $post): string
{
    $a = sb_post_author_profile($post);
    if (!$a) return '';
    $avatar = sb_author_avatar($a);
    $out = '<aside class="bm-author">';
    if ($avatar !== '') $out .= '<img class="bm-author-avatar" src="' . bm_h($avatar) . '" alt="" loading="lazy">';
    $out .= '<div><p class="bm-author-name"><a href="/blog/author/' . bm_h($a['key'] ?? '') . '">' . bm_h($a['name'] ?? '') . '</a></p>';
    if (!empty($a['bio'])) $out .= '<p class="bm-author-bio">' . bm_h($a['bio']) . '</p>';
    return $out . '</div></aside>';
}

/** The gate (fail closed). Members (free) posts: the sign-up box when readers are open on this site, else
 *  a note. There is no paid tier: a stored "paid" post reads as a members post. */
function bm_gate_html(array $post): string
{
    $tier = sb_effective_access_tier($post);
    $media = '';
    foreach (sb_extract_media((string) ($post['body_html'] ?? ''), bm_site_host()) as $m) $media .= $m;   // media is free on a gated post
    $media .= sb_share_loader_tag($media);   // the embed loader, only when a free player needs it
    $lead = '<p class="bm-dek">' . bm_h($post['excerpt'] ?? '') . '</p>' . $media;
    if ($tier === 'free' && bm_readers_lib() && bmr_enabled()) return $lead . bmr_free_gate_html($post);
    return $lead . '<div class="bm-gate"><p><strong>This post is for members (free).</strong> Reader sign-in is not open on this site yet.</p></div>';
}

/** load the reader side (sign-up, comments, new-post email) when this install has it. */
function bm_readers_lib(): bool
{
    if (function_exists('bmr_post_footer_html')) return true;
    $f = __DIR__ . '/public.php';
    if (!is_file($f)) return false;
    require_once $f;
    return function_exists('bmr_post_footer_html');
}

/** fix: a post this blog holds that is not live yet (draft, or scheduled for later). */
function bm_post_is_unpublished(string $slug): bool
{
    if (!bm_owns_slug($slug)) return false;
    $post = sb_load_post($slug);
    return $post && ($post['slug'] ?? '') === $slug && !bm_post_is_live($post);
}

/** Preview of a draft/scheduled post by its token (?bp=), for the editor. Never indexed. */
function bm_preview_ok(array $post): bool
{
    $tok = (string) ($_GET['bp'] ?? '');
    return $tok !== '' && (string) ($post['preview_token'] ?? '') !== '' && hash_equals((string) $post['preview_token'], $tok);
}

/** typeset: the post-body stylesheet (css/post-body.css), inlined so it lands after
 *  article.php's own <style> and wins ties; scoped to .sb-post-body, no !important. */
function bm_post_body_css(): string
{
    $css = @file_get_contents(dirname(__DIR__) . '/css/post-body.css');
    return $css ? '<style id="sb-post-body-css">' . $css . '</style>' : '';
}

function bm_blog_css(): string
{
    static $done = false;
    if ($done) return '';
    $done = true;
    return '<style id="bm-blog-css">
.bm-lesson-pos{font-size:.8rem;letter-spacing:.04em;opacity:.8;margin:0 0 18px}
.sb-post-body figure{margin:1.4em 0}.sb-post-body figure img{display:block;max-width:100%;height:auto}.sb-post-body figcaption,.blog-single figcaption{font-size:.82em;line-height:1.45;margin:.45em 0 0;opacity:.85}.sb-post-body figcaption a{color:inherit;text-decoration:underline}
.bm-dek{font-size:1.2em;line-height:1.55;margin:0 0 26px;padding:0 0 18px;border-bottom:1px solid color-mix(in srgb,currentColor 22%,transparent);opacity:.92;max-width:65ch}
.bm-series-nav{display:flex;justify-content:space-between;gap:12px;flex-wrap:wrap;margin:36px 0 0;padding-top:18px;border-top:1px solid rgba(255,255,255,.1);font-size:.9rem}
.bm-series-nav a{color:inherit;opacity:.8;text-decoration:none}.bm-series-nav a:hover{opacity:1}
.bm-author{display:flex;gap:14px;align-items:flex-start;margin:36px 0 0;padding:16px;border:1px solid rgba(255,255,255,.1);border-radius:10px}
.bm-author-avatar{width:56px;height:56px;border-radius:50%;object-fit:cover;flex:0 0 56px}
.bm-author-name{margin:0 0 4px;font-weight:700}.bm-author-name a{color:inherit;text-decoration:none}.bm-author-bio{margin:0;opacity:.75;font-size:.9rem}
.bm-gate{margin:24px 0;padding:18px;border:1px dashed rgba(255,255,255,.25);border-radius:10px}
.bm-page{max-width:var(--article-max-width,var(--page-max-width,1100px));margin:0 auto;padding:24px 16px 60px;box-sizing:border-box}
.bm-page h1{font-size:clamp(1.5rem,3.5vw,2.2rem);margin:6px 0 10px}
.bm-page .bm-lede{opacity:.8;max-width:760px;margin:0 0 24px;line-height:1.6}
.bm-eyebrow{font-size:.7rem;letter-spacing:.18em;text-transform:uppercase;opacity:.7}
.bm-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(260px,1fr));gap:18px;margin:18px 0}
.bm-card{display:flex;flex-direction:column;text-decoration:none;color:inherit;border:1px solid rgba(255,255,255,.1);border-radius:10px;overflow:hidden;background:rgba(255,255,255,.04);transition:border-color .2s,transform .2s}
.bm-card:hover{border-color:rgba(255,255,255,.25);transform:translateY(-2px)}
.bm-card-pic{position:relative;display:block;width:100%;aspect-ratio:16/9;overflow:hidden;--bm-acc:var(--site-accent,var(--accent,#4f46e5))}
.bm-card-pic img{position:absolute;inset:0;width:100%;height:100%;object-fit:cover;display:block}
.bm-card-ph{position:absolute;inset:0;display:flex;align-items:center;justify-content:center;font:700 clamp(1.6rem,5vw,2.6rem)/1 system-ui,-apple-system,"Segoe UI",sans-serif;letter-spacing:.06em;color:#fff;text-shadow:0 1px 2px rgba(0,0,0,.35);background:linear-gradient(135deg,color-mix(in srgb,var(--bm-acc) 70%,#0b0b12),color-mix(in srgb,var(--bm-acc) 35%,#0b0b12))}
.bm-card-body{padding:14px 16px 16px;display:flex;flex-direction:column;gap:6px}
.bm-card-title{font-size:1.05rem;line-height:1.3;font-weight:600}
.bm-card-meta{font-size:.78rem;opacity:.82}.bm-card-excerpt{font-size:.88rem;opacity:.88;line-height:1.5}
.bm-card-lock{font-size:.72rem;letter-spacing:.08em;text-transform:uppercase;opacity:.85}
.bm-tabs{display:flex;flex-wrap:wrap;gap:8px;margin:8px 0 4px}
.bm-tabs a{font-size:.78rem;padding:5px 12px;border:1px solid rgba(255,255,255,.15);border-radius:999px;color:inherit;text-decoration:none;opacity:.8}
.bm-tabs a[aria-current]{opacity:1;border-color:currentColor}
.bm-pager{display:flex;justify-content:center;gap:12px;margin:20px 0;font-size:.9rem}.bm-pager a{color:inherit}
.bm-series-list{padding-left:1.4em;line-height:1.9}.bm-series-list a{color:inherit}
.bm-author-hero{display:flex;gap:18px;align-items:center;margin-bottom:12px}.bm-author-hero img{width:96px;height:96px;border-radius:50%;object-fit:cover}
.bm-author-links a{margin-right:12px;color:inherit}
.bm-w-latest{display:grid;grid-template-columns:repeat(auto-fill,minmax(220px,1fr));gap:14px}
img[data-align=left]{float:left;margin:.3em 1.2em .8em 0;max-width:50%}
img[data-align=right]{float:right;margin:.3em 0 .8em 1.2em;max-width:50%}
img[data-align=center]{display:block;margin:1em auto}
img[data-align=full]{display:block;width:100%;height:auto}
.sb-media{margin:1.4em 0;max-width:100%;box-sizing:border-box}.sb-media-left{float:left;width:45%;margin:.3em 1.2em .8em 0}.sb-media-right{float:right;width:45%;margin:.3em 0 .8em 1.2em}
.sb-yt{position:relative;aspect-ratio:16/9;background:#000;border-radius:8px;overflow:hidden;cursor:pointer}.sb-yt img{width:100%;height:100%;object-fit:cover}
.sb-yt-play{position:absolute;inset:0;margin:auto;width:68px;height:48px;border:0;border-radius:12px;background:rgba(255,0,0,.85);cursor:pointer}
.sb-embed{position:relative;aspect-ratio:16/9}.sb-embed iframe{position:absolute;inset:0;width:100%;height:100%;border:0;border-radius:8px}
.sb-yt-link{display:block;position:absolute;inset:0}.sb-yt-play::after{content:"";position:absolute;left:50%;top:50%;margin:-9px 0 0 -6px;border-style:solid;border-width:9px 0 9px 15px;border-color:transparent transparent transparent #fff}
.sb-yt-short{aspect-ratio:9/16;max-width:360px;margin:0 auto}
.sb-media-wide{width:100%}@media(min-width:1000px){.sb-media-wide{--sbw:min(116%,calc(100vw - 48px));width:var(--sbw);margin-left:calc((100% - var(--sbw))/2);margin-right:0}}
.sb-fb iframe{display:block;width:100%;border:0;border-radius:8px;overflow:hidden;margin:0 auto}.sb-fb-post iframe{max-width:500px;height:640px}.sb-fb-video iframe{aspect-ratio:16/9;height:auto}.sb-fb-reel iframe{max-width:320px;aspect-ratio:9/16;height:auto}
.sb-social{margin:0 auto!important;max-width:550px;min-width:0!important;width:100%;box-sizing:border-box;padding:14px 16px;border:1px solid rgba(127,127,127,.35);border-radius:10px;font-size:.95rem}
.sb-social iframe{max-width:100%!important}
.sb-tt{margin:0 auto;max-width:325px}.sb-tt iframe{display:block;width:100%;aspect-ratio:9/16;height:auto;border:0;border-radius:10px}
.sb-media-src{margin:.45em 0 0;font-size:.8rem;opacity:.75;text-align:center}.sb-media-src a{color:inherit}
.sb-media-x.sb-media-left,.sb-media-x.sb-media-right,.sb-media-instagram.sb-media-left,.sb-media-instagram.sb-media-right,.sb-media-tiktok.sb-media-left,.sb-media-tiktok.sb-media-right,.sb-media-facebook.sb-media-left,.sb-media-facebook.sb-media-right{min-width:330px}
@media(max-width:760px){.sb-media-x,.sb-media-instagram,.sb-media-tiktok,.sb-media-facebook{float:none!important;width:100%!important;min-width:0!important;margin:1.2em 0!important}}
@media(max-width:600px){.bm-grid{grid-template-columns:1fr}.bm-page{padding:16px 12px 40px}img[data-align=left],img[data-align=right],.sb-media-left,.sb-media-right,.sb-media-wide{float:none;max-width:100%;width:100%;margin:1em 0}}
</style>' . bm_post_body_css();
}

/** One listing card (any live post; a non-open post is marked and links to its teaser page). */
function bm_card(array $p): string
{
    $open = sb_effective_access_tier($p) === 'open';
    $img = bm_card_image($p);   // thumbnail → local copy → featured → first picture → placeholder
    $date = bm_date_label(bm_effective_date($p));
    $meta = trim(($p['category'] ?? '') !== '' ? ucwords(str_replace(['-', '_'], ' ', (string) $p['category'])) . ($date ? ' · ' . $date : '') : $date);
    $title = (string) ($p['title'] ?? '');
    return '<a class="bm-card" href="' . bm_h(bm_post_url((string) $p['slug'])) . '">'
        . '<span class="bm-card-pic"><span class="bm-card-ph" aria-hidden="true">' . bm_h(bm_card_initials($title)) . '</span>'
        . ($img !== '' ? '<img src="' . bm_h($img) . '" alt="' . bm_h($title) . '" width="640" height="360" loading="lazy" decoding="async" onerror="this.remove()">' : '')
        . '</span>'
        . '<span class="bm-card-body">'
        . ($meta !== '' ? '<span class="bm-card-meta">' . bm_h($meta) . '</span>' : '')
        . '<span class="bm-card-title">' . bm_h($title) . '</span>'
        . (!empty($p['excerpt']) ? '<span class="bm-card-excerpt">' . bm_h($p['excerpt']) . '</span>' : '')
        . (!$open ? '<span class="bm-card-lock">Members</span>' : '')
        . '</span></a>';
}

/** the placeholder's letters: the first letter of the title's first two words ("Test Post" → "TP"). */
function bm_card_initials(string $title): string
{
    $w = preg_split('/[^\p{L}\p{N}]+/u', $title, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $i = '';
    foreach (array_slice($w, 0, 2) as $x) $i .= mb_strtoupper(mb_substr($x, 0, 1));
    return $i !== '' ? $i : 'B';
}

function bm_grid(array $rows): string
{
    if (!$rows) return '<p class="blog-empty">No posts yet.</p>';
    $h = '<div class="bm-grid">';
    foreach ($rows as $p) $h .= bm_card($p);
    return $h . '</div>';
}

/* ══════════════════════════════════════════════════════════════════════
 * article.php bridge: /blog/<slug> when ArticleStore has no such article
 * ═══════════════════════════════════════════════════════════════════ */

/**
 * A blog post in the shape article.php already renders (title, meta_description, category, tags,
 * published_date, hero_image_url, body_html, author, read_time, is_published), or null.
 * A migrated post maps back onto its own legacy values, so the page is the same as before.
 *
 * $adminPreview: article.php passes true ONLY after it has checked that the visitor may
 * open the admin (ArticlesManager's draft-preview guard, the same one /articles/<slug>?preview=1 uses), so a
 * signed-in editor sees a draft at /blog/<slug>?preview=1. This file never reads ?preview itself.
 */
function bm_article_for_slug(string $slug, bool $adminPreview = false): ?array
{
    if ($slug === '' || !bm_engine_on() || !preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug)) return null;
    $post = sb_load_post($slug);
    if (!$post || ($post['slug'] ?? '') !== $slug) return null;
    $preview = false;
    if (!bm_post_is_live($post)) {
        if (!$adminPreview && !bm_preview_ok($post)) return null;
        $preview = true;
        if (!headers_sent()) { header('X-Robots-Tag: noindex, nofollow'); header('Cache-Control: no-store'); }
    }
    $legacy = is_array($post['legacy']['record'] ?? null) ? $post['legacy']['record'] : [];
    $tier = sb_effective_access_tier($post);
    $entitled = sb_is_entitled($tier);

    /* a non-open post differs per visitor (signed-in readers see a free post's body): never cache it shared. */
    if ($tier !== 'open' && !headers_sent()) { header('Cache-Control: private, no-store'); header('Vary: Cookie'); }
    $readers = (!$preview && bm_readers_lib()) ? ($entitled ? bmr_post_footer_html($post) : '') : '';
    $body = bm_blog_css() . bm_lesson_line($post)
        . ($entitled ? bm_dek_html($post) . '<div class="sb-post-body">' . bm_post_body_html(['body_html' => bm_featured_page_body($post)] + $post) . '</div>' : bm_gate_html($post))
        /* single spacing (the theme wires it): add ' sb-spacing-single' to that class when ($post['body_spacing'] ?? 'normal') === 'single' */
        . bm_author_card($post) . bm_series_nav_html($post);   // the sign-up box + thread ($readers) go last: see '_blog_readers'

    $dateIso = bm_effective_date($post);
    $desc = trim((string) ($post['seo']['meta_description'] ?? '')) ?: (string) ($post['excerpt'] ?? '');
    return [
        'slug'             => $slug,
        'title'            => (string) ($post['title'] ?? ''),
        'meta_description' => $desc,
        'excerpt'          => (string) ($post['excerpt'] ?? ''),
        'category'         => (string) ($post['category'] ?? ''),
        'tags'             => is_array($post['tags'] ?? null) ? $post['tags'] : [],
        'published_date'   => (string) ($legacy['published_date'] ?? ($dateIso !== '' ? date('Y-m-d', bm_ts($dateIso)) : '')),
        /* the local copy of a remote featured picture first (no hot-link; a /media/ path makes a whole share URL) */
        'hero_image_url'   => (string) (($post['featured_local'] ?? '') !== '' ? $post['featured_local'] : (($post['featured_image'] ?? '') !== '' ? $post['featured_image'] : ($post['seo']['og_image'] ?? ''))),
        'body_html'        => $body,
        '_blog_readers'    => $readers,   // article.php prints this after the share rack, ad and tags (like an article's thread)
        'author'           => sb_post_author_display($post),
        'read_time'        => (string) ($legacy['read_time'] ?? bm_read_minutes((string) ($post['body_html'] ?? ''))),
        'is_published'     => true,
        '_blog'            => true,
        '_blog_preview'    => $preview,
        '_blog_gated'      => !$entitled,
    ];
}

/* ══════════════════════════════════════════════════════════════════════
 * [[blog]] and the widgets
 * ═══════════════════════════════════════════════════════════════════ */

/** Items for [[article-showcase source="blog"]] (ArticlesManager hook): public posts only. */
function bm_showcase_items(array $filters = []): array
{
    $out = [];
    foreach (bm_public_posts($filters) as $p) {
        $out[] = [
            'slug'         => (string) $p['slug'],
            'title'        => (string) ($p['title'] ?? ''),
            'excerpt'      => (string) ($p['excerpt'] ?? ''),
            'date'         => bm_effective_date($p),
            'hero_image'   => (string) (($p['featured_local'] ?? '') !== '' ? $p['featured_local'] : (($p['featured_image'] ?? '') !== '' ? $p['featured_image'] : (empty($p['featured_opt_out']) ? ($p['first_image'] ?? '') : ''))),
            'eyebrow'      => ($p['category'] ?? '') !== '' ? ucwords(str_replace(['-', '_'], ' ', (string) $p['category'])) : '',
            'category'     => (string) ($p['category'] ?? ''),
            '__asx_store'  => true,   // links to /blog/<slug>
        ];
    }
    return $out;
}

/**
 * [[blog limit="" category=""]]: the hero carousel on top (the rule for every article listing,
 * via [[article-showcase source="blog" hero="carousel"]] when ArticlesManager has the hook),
 * category tabs (BlogManager 1.0), then every post as cards. ?category= filters, ?a=<slug> 301s.
 */
function bm_blog_shortcode(array $attrs = []): string
{
    /* BlogManager 1.0 single view was /blog?a=<slug>: send it to the post's own address. */
    $a = isset($_GET['a']) ? strtolower(trim((string) $_GET['a'])) : '';
    if ($a !== '' && preg_match('/^[a-z0-9_-]{1,120}$/', $a)) {
        if (!headers_sent()) { header('Location: /blog/' . $a, true, 301); exit; }
        return '<p><a href="/blog/' . bm_h($a) . '">Continue to the post &rarr;</a></p>';
    }
    $cfg = sb_get_config();
    $catAttr = trim((string) ($attrs['category'] ?? ''));
    $catGet  = isset($_GET['category']) ? trim((string) $_GET['category']) : '';
    $cat = $catAttr !== '' ? $catAttr : (preg_match('/^[\w -]{1,60}$/u', $catGet) ? $catGet : '');
    $all = bm_live_posts();
    $rows = $cat !== '' ? array_values(array_filter($all, fn($p) => strcasecmp((string) ($p['category'] ?? ''), $cat) === 0)) : $all;
    $limit = isset($attrs['limit']) ? max(1, (int) $attrs['limit']) : 0;

    $out = bm_blog_css() . '<section class="bm-blog" aria-label="' . bm_h($cfg['blog_title']) . '">';

    /* Hero carousel (newest first). */
    if (!empty($cfg['hero_carousel']) && $rows) {
        if (defined('ASX_SOURCE_BLOG') && function_exists('render_article_showcase')) {
            $out .= render_article_showcase(['source' => 'blog', 'hero' => 'carousel', 'grid' => '0',
                'featured' => (string) max(1, (int) $cfg['hero_count']), 'title' => (string) $cfg['blog_title'], 'eyebrow' => 'Blog',
                'category' => $cat]);
        } else {
            $out .= '<div class="bm-grid bm-hero">' . bm_card($rows[0]) . '</div>';   // fallback until the hook ships
        }
    }

    /* Category tabs, only when there are two or more categories. */
    $cats = [];
    foreach ($all as $p) { $c = trim((string) ($p['category'] ?? '')); if ($c !== '') $cats[strtolower($c)] = $c; }
    if (count($cats) > 1 && $catAttr === '') {
        $out .= '<nav class="bm-tabs" aria-label="Categories"><a href="?"' . ($cat === '' ? ' aria-current="page"' : '') . '>All</a>';
        foreach ($cats as $c) {
            $out .= '<a href="?category=' . rawurlencode($c) . '"' . (strcasecmp($c, $cat) === 0 ? ' aria-current="page"' : '') . '>'
                . bm_h(ucwords(str_replace(['-', '_'], ' ', $c))) . '</a>';
        }
        $out .= '</nav>';
    }

    /* Every post (an archive: nothing reachable only through the slider). */
    if ($limit) $rows = array_slice($rows, 0, $limit);
    $per = max(1, (int) $cfg['posts_per_page']);
    $page = max(1, (int) ($_GET['page'] ?? 1));
    $pages = max(1, (int) ceil(count($rows) / $per));
    $page = min($page, $pages);
    $out .= bm_grid(array_slice($rows, ($page - 1) * $per, $per));
    if ($pages > 1) {
        $q = $cat !== '' ? 'category=' . rawurlencode($cat) . '&' : '';
        $out .= '<nav class="bm-pager">'
            . ($page > 1 ? '<a href="?' . $q . 'page=' . ($page - 1) . '">&larr; Newer</a>' : '')
            . '<span>Page ' . $page . ' of ' . $pages . '</span>'
            . ($page < $pages ? '<a href="?' . $q . 'page=' . ($page + 1) . '">Older &rarr;</a>' : '')
            . '</nav>';
    }
    return $out . '</section>';
}

/** [[blog-latest count="3"]]. */
function bm_latest_shortcode(array $attrs = []): string
{
    if (!bm_engine_on()) return '';
    $rows = array_slice(bm_public_posts(), 0, max(1, min(24, (int) ($attrs['count'] ?? 3))));
    if (!$rows) return '<!-- blog-latest: no posts yet -->';
    $h = bm_blog_css() . '<div class="bm-w-latest">';
    foreach ($rows as $p) $h .= bm_card($p);
    return $h . '</div>';
}

/** [[blog-post slug="…"]]: a teaser card, respecting the gate. */
function bm_post_shortcode(array $attrs = []): string
{
    if (!bm_engine_on()) return '';
    $slug = sb_slugify((string) ($attrs['slug'] ?? ''));
    $post = $slug !== '' ? sb_load_post($slug) : null;
    if (!$post || !bm_post_is_live($post)) return '<!-- blog-post: "' . bm_h($slug) . '" not found -->';
    return bm_blog_css() . '<div class="bm-w-latest">' . bm_card($post) . '</div>';
}

/** [[blog-series key="…"]]: the ordered list of a series/course. */
function bm_series_shortcode(array $attrs = []): string
{
    if (!bm_engine_on()) return '';
    $key = sb_slugify((string) ($attrs['key'] ?? ''));
    $s = $key !== '' ? sb_get_series($key) : null;
    if (!$s) return '<!-- blog-series: "' . bm_h($key) . '" not found -->';
    $label = ($s['type'] ?? '') === 'course' ? 'Lesson' : 'Part';
    $h = bm_blog_css() . '<div class="bm-w-series"><h3><a href="/blog/series/' . bm_h($key) . '">' . bm_h($s['title'] ?? '') . '</a></h3>';
    if (!empty($s['description'])) $h .= '<p>' . bm_h($s['description']) . '</p>';
    $h .= '<ol class="bm-series-list">';
    foreach (sb_series_members($key) as $i => $m) {
        $h .= '<li><a href="' . bm_h(bm_post_url((string) $m['slug'])) . '">' . bm_h($label) . ' ' . ($i + 1) . ': ' . bm_h($m['title'] ?? '') . '</a></li>';
    }
    return $h . '</ol></div>';
}

/** [[blog-signup]]: the free sign-up box; nothing while readers are off on this site. */
function bm_signup_shortcode(array $attrs = []): string
{
    if (!bm_engine_on() || !bm_readers_lib() || !bmr_enabled()) return '';
    return bm_blog_css() . bmr_signup_box_html(array_intersect_key($attrs, ['heading' => 1, 'text' => 1, 'button' => 1]));
}

/* ══════════════════════════════════════════════════════════════════════
 * /blog/series|tag|author/<k>, /blog/feed — panels/blog.php calls bm_route()
 * ═══════════════════════════════════════════════════════════════════ */

/** Print a page inside the site's own header/footer (article.php's shell). */
function bm_shell(string $title, string $desc, string $canonicalPath, string $bodyHtml, int $status = 200): void
{
    if ($status !== 200) http_response_code($status);
    $root = sb_site_root();
    ob_start();
    @include_once $root . '/header/header_core.php';
    $coreHead = (string) ob_get_clean();
    @include_once $root . '/includes/seo_head.php';
    $site = function_exists('seo_site_name') ? seo_site_name() : (string) ($GLOBALS['siteTitle'] ?? bm_site_host());
    $GLOBALS['PAGE_OG_TITLE'] = $title . ' — ' . $site;
    $GLOBALS['PAGE_OG_DESCRIPTION'] = $desc;
    $GLOBALS['PAGE_OG_IMAGE'] = null;
    $head = $root . '/header/document_head_assets.php';
    $bodyHeader = $root . '/header/document_header_body.php';
    $footer = $root . '/footer.php';
    echo "<!DOCTYPE html>\n<html lang=\"en\">\n<head>\n<meta charset=\"utf-8\">\n" . $coreHead;
    echo '<title>' . bm_h($title . ' — ' . $site) . "</title>\n";
    if (is_file($head)) include $head;
    if ($status === 200 && $canonicalPath !== '') echo '<link rel="canonical" href="' . bm_h(bm_base_url() . $canonicalPath) . "\">\n";
    if ($status !== 200) echo "<meta name=\"robots\" content=\"noindex\">\n";
    echo '<link rel="alternate" type="application/rss+xml" title="' . bm_h(sb_get_config()['blog_title']) . '" href="/blog/feed.xml">' . "\n";
    echo "</head>\n<body class=\"ri-site\">\n";
    if (is_file($bodyHeader)) include $bodyHeader;
    echo '<main id="content" class="content-wrapper"><div class="content-inner">' . bm_blog_css() . '<div class="bm-page">' . $bodyHtml . '</div></div></main>';
    if (is_file($footer)) include $footer;
    echo "\n</body>\n</html>";
}

function bm_not_found(): void
{
    bm_shell('Not found', '', '', '<h1>Not found</h1><p><a href="/blog">&larr; Blog</a></p>', 404);
}

/** RSS 2.0 of public posts. */
function bm_feed_xml(): string
{
    $cfg = sb_get_config();
    $base = bm_base_url();
    $x = '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<rss version="2.0" xmlns:atom="http://www.w3.org/2005/Atom" xmlns:media="http://search.yahoo.com/mrss/"><channel>';
    $x .= '<title>' . bm_h($cfg['blog_title']) . '</title><link>' . bm_h($base . '/blog') . '</link>';
    $x .= '<atom:link href="' . bm_h($base . '/blog/feed.xml') . '" rel="self" type="application/rss+xml"/>';
    $x .= '<description>' . bm_h($cfg['blog_description'] !== '' ? $cfg['blog_description'] : $cfg['blog_title']) . '</description>';
    foreach (array_slice(bm_public_posts(), 0, max(1, (int) $cfg['feed_items'])) as $row) {
        $post = sb_load_post((string) $row['slug']);
        if (!$post || !bm_post_is_public($post)) continue;
        /* Markers not resolved: a feed reader can't run the player script. each embed (marker or
           bare-URL paragraph) becomes one plain linked line instead of vanishing -- never a script or an iframe. */
        $clean = !empty($post['legacy_markup']) ? sb_sanitize_body_html((string) $post['body_html'], ['keep_classes' => true]) : sb_render_body_html((string) $post['body_html']);
        $content = str_replace(']]>', ']]]]><![CDATA[>', sb_share_feed_html(sb_share_autoembed($clean)));
        $url = $base . bm_post_url((string) $post['slug']);
        $x .= '<item><title>' . bm_h($post['title']) . '</title><link>' . bm_h($url) . '</link><guid isPermaLink="true">' . bm_h($url) . '</guid>';
        $x .= '<pubDate>' . date(DATE_RSS, bm_ts(bm_effective_date($post)) ?: time()) . '</pubDate>';
        if (!empty($post['excerpt'])) $x .= '<description>' . bm_h($post['excerpt']) . '</description>';
        /* the featured picture for feed readers (media RSS), as a whole address; the thumbnail beside it */
        $abs = fn(string $u): string => $u === '' ? '' : (str_starts_with($u, '/') && !str_starts_with($u, '//') ? $base . $u : $u);
        $big = $abs((string) (($post['featured_local'] ?? '') !== '' ? $post['featured_local'] : ($post['featured_image'] ?? '')));
        if ($big !== '' && preg_match('#^https?://#i', $big)) {
            $x .= '<media:content url="' . bm_h($big) . '" medium="image"/>';
            $th = $abs((string) ($post['featured_thumb'] ?? ''));
            if ($th !== '') $x .= '<media:thumbnail url="' . bm_h($th) . '"/>';
        }
        $x .= '<content:encoded xmlns:content="http://purl.org/rss/1.0/modules/content/"><![CDATA[' . $content . ']]></content:encoded>';
        $x .= '</item>';
    }
    return $x . '</channel></rss>';
}

/** Route a /blog/<r>[/<k>] request. Returns nothing; prints the response. */
function bm_route(string $r, string $k = ''): void
{
    $r = strtolower($r);
    $k = strtolower($k);
    if (!bm_engine_on() || !preg_match('/^[a-z0-9-]{0,120}$/', $k)) { bm_not_found(); return; }
    switch ($r) {
        case 'feed':
        case 'feed.xml':
            header('Content-Type: application/rss+xml; charset=UTF-8');
            header('X-Content-Type-Options: nosniff');
            echo bm_feed_xml();
            return;

        case 'series':
            $s = $k !== '' ? sb_get_series($k) : null;
            if (!$s) { bm_not_found(); return; }
            $label = ($s['type'] ?? '') === 'course' ? 'Course' : 'Series';
            $body = '<p class="bm-eyebrow">' . $label . '</p><h1>' . bm_h($s['title'] ?? '') . '</h1>';
            if (!empty($s['description'])) $body .= '<p class="bm-lede">' . bm_h($s['description']) . '</p>';
            $members = sb_series_members($k);
            $body .= '<ol class="bm-series-list">';
            foreach ($members as $m) $body .= '<li><a href="' . bm_h(bm_post_url((string) $m['slug'])) . '">' . bm_h($m['title'] ?? '') . '</a></li>';
            $body .= '</ol>' . ($members ? '' : '<p>No posts in this ' . strtolower($label) . ' yet.</p>');
            bm_shell((string) ($s['title'] ?? $label), (string) ($s['description'] ?? ''), '/blog/series/' . $k, $body);
            return;

        case 'tag':
            $rows = $k !== '' ? bm_live_posts(['tag' => $k]) : [];
            if (!$rows) { bm_not_found(); return; }
            $body = '<p class="bm-eyebrow">Tag</p><h1>' . bm_h($k) . '</h1>' . bm_grid($rows) . '<p><a href="/blog">&larr; All posts</a></p>';
            bm_shell('Posts tagged ' . $k, 'Posts tagged ' . $k, '/blog/tag/' . $k, $body);
            return;

        case 'author':
            $author = null;
            foreach (sb_authors() as $a) if (($a['key'] ?? '') === $k && $k !== '') { $author = $a; break; }
            if (!$author) { bm_not_found(); return; }
            $avatar = sb_author_avatar($author);
            $body = '<div class="bm-author-hero">' . ($avatar !== '' ? '<img src="' . bm_h($avatar) . '" alt="">' : '')
                . '<div><p class="bm-eyebrow">Author</p><h1>' . bm_h($author['name'] ?? '') . '</h1>'
                . (!empty($author['role']) ? '<p>' . bm_h($author['role']) . '</p>' : '') . '</div></div>';
            if (!empty($author['bio'])) $body .= '<p class="bm-lede">' . bm_h($author['bio']) . '</p>';
            if (!empty($author['about'])) $body .= '<div class="bm-author-about">' . sb_render_body_html((string) $author['about']) . '</div>';
            $links = '';
            foreach ((array) ($author['links'] ?? []) as $l) {
                $u = (string) ($l['url'] ?? '');
                if (preg_match('#^(https?://|/)#i', $u)) $links .= '<a href="' . bm_h($u) . '" rel="noopener">' . bm_h($l['label'] ?? $u) . '</a>';
            }
            if ($links !== '') $body .= '<p class="bm-author-links">' . $links . '</p>';
            $posts = array_values(array_filter(sb_author_posts($author), 'bm_post_is_live'));
            if ($posts) $body .= '<h2>Posts</h2>' . bm_grid($posts);
            bm_shell((string) ($author['name'] ?? 'Author'), (string) ($author['bio'] ?? ''), '/blog/author/' . $k, $body);
            return;

        /* readers (sign-up, sign-in links, comments API, unsubscribe). 404 while readers are off.
           also open while the Comments module is on (its threads need member sign-in), readers or not. */
        case 'account':
        case 'api':
        case 'unsubscribe':
            if (!bm_readers_lib() || !bmr_identity_on()) { if ($r === 'api') { http_response_code(404); header('Content-Type: application/json'); echo '{"ok":false}'; return; } bm_not_found(); return; }
            bmr_route($r);
            return;

        default:
            bm_not_found();
    }
}
