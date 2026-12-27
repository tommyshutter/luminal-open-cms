<?php
/**
 * /article.php — Single article page (Luminal CMS)
 *
 * Renders a published article. Checks three sources:
 *   1. ArticlesManager store: admin/data/ArticlesManager/articles.json (canonical)
 *   2. Blog (BlogManager 2.0, ): admin/data/BlogManager/posts/{slug}.json, public posts only
 *   3. Legacy per-file: admin/data/articles/{slug}.json (fallback)
 *
 * Routes: /blog/{slug} or /articles/{slug} → article.php?slug={slug}  (via .htaccess)
 *
 * Includes the ArticlesManager social share rack if available.
 * member comments under an article (BlogManager readers + comments) when that site turns them on.
 */
declare(strict_types=1);

if (!defined('SITE_ROOT')) {
    define('SITE_ROOT', realpath(__DIR__) ?: __DIR__);
}

/* Helpers */
function art_h($s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function art_json(string $path): array {
    if (!is_file($path)) return [];
    $raw = @file_get_contents($path);
    $j = json_decode($raw ?? '', true);
    return (json_last_error() === JSON_ERROR_NONE && is_array($j)) ? $j : [];
}

/* Resolve slug */
$slug = isset($_GET['slug']) ? preg_replace('/[^a-z0-9_-]/', '', strtolower(trim($_GET['slug']))) : '';
$__artSlug = $slug;   // the header include below reuses $slug (it came back as 'shop'), so the right column read the wrong page

$__artSlug = $slug;   // the header include below reuses $slug

/* Load article — try ArticlesManager store first, then legacy per-file */
$article = [];
$artPreview = false;   // set when a signed-in editor is shown an unpublished article or blog post
/* fix: a /blog/ address says "Blog post", an /articles/ address keeps "Article". */
$artIsBlogUrl = (bool)preg_match('#^/blog/#i', (string)parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH));
if ($slug) {
    $amStoreFile = SITE_ROOT . '/admin/modules/ArticlesManager/lib/ArticleStore.php';
    if (is_file($amStoreFile)) {
        require_once $amStoreFile;
        $amStore = new \ArticlesManager\ArticleStore(SITE_ROOT);
        $article = $amStore->get($slug) ?? [];
    }
    /* then the blog (BlogManager 2.0). A slug the blog holds never falls through to the
       legacy file, so unpublishing a migrated post really hides it. config.json "engine":"off" = as before. */
    if (empty($article)) {
        $bmLib = SITE_ROOT . '/admin/modules/BlogManager/lib/render.php';
        if (is_file($bmLib)) {
            require_once $bmLib;
            if (bm_owns_slug($slug)) {
                $article = bm_article_for_slug($slug) ?? [];
                /* fix: /blog/<slug>?preview=1 shows a draft or scheduled post to someone who may open the
                   admin, by the same guard and rules as /articles/<slug>?preview=1 (, ArticlesManager's
                   draft_preview.php: the parameter is forgotten first, so everyone else gets the 404 byte for byte).
                   No ArticlesManager on the site: fails closed (the ?bp= link still works). */
                $bmPreviewFile = SITE_ROOT . '/admin/modules/ArticlesManager/lib/draft_preview.php';
                if (empty($article) && isset($_GET['preview']) && is_file($bmPreviewFile) && bm_post_is_unpublished($slug)) {
                    require_once $bmPreviewFile;
                    if (am_preview_requested()) {
                        am_preview_forget_param();
                        if (am_preview_allowed()) {
                            $article = bm_article_for_slug($slug, true) ?? [];
                            if (!empty($article)) { $artPreview = true; am_preview_begin(); }
                        }
                    }
                }
                if (empty($article)) $article = ['__blog_hidden' => true];
            }
        }
    }
    if (empty($article)) {
        $articleFile = SITE_ROOT . '/admin/data/articles/' . $slug . '.json';
        $article = art_json($articleFile);
    }
    if (!empty($article['__blog_hidden'])) $article = [];
}

/* Moved articles: the article's page JSON may carry "redirect_to" (an article slug or a
   full https URL), the same field page.php honours, so one setting moves both /blog/{slug} and
   /?p={slug}. Used when a repeat article is retired in favour of the one we kept. */
if ($slug !== '' && !headers_sent()) {
    $__pj = art_json(SITE_ROOT . '/admin/data/pages/' . $slug . '/' . $slug . '.json');
    $__to = trim((string)($__pj['redirect_to'] ?? ''));
    if ($__to !== '') {
        if (preg_match('#^[a-z0-9][a-z0-9_-]*$#i', $__to)) $__to = '/blog/' . $__to;
        elseif (!preg_match('#^https://[^\s"<>]+$#i', $__to)) $__to = '';
        if ($__to !== '' && $__to !== '/blog/' . $slug) { header('Location: ' . $__to, true, 301); exit; }
    }
}

/* 404 early when the article is missing, unpublished, or has no body content.
 * The empty-body case catches half-finished pipeline runs (e.g. Gemini rate-limited
 * mid-generation) so the URL doesn't render a content-less shell to visitors. */
$artIsPublished = !empty($article['is_published']) || !empty($article['published']);
$artHasBody     = trim((string)($article['body_html'] ?? '')) !== '';
$artMissing     = empty($article) || !$artIsPublished || !$artHasBody;
/* ?preview=1 on an article that is not published: shown only to someone who may open the Articles Manager.
   Everybody else gets the same 404 as without the parameter. */
$artPreview = false;
$amPreviewFile = SITE_ROOT . '/admin/modules/ArticlesManager/lib/draft_preview.php';
if ($artMissing && isset($_GET['preview']) && is_file($amPreviewFile)) {
    require_once $amPreviewFile;
    if (am_preview_requested()) {
        am_preview_forget_param();
        if (!empty($article) && !$artIsPublished && $artHasBody && am_preview_allowed()) {
            $artPreview = true;
            $artMissing = false;
            am_preview_begin();
        }
    }
}
if ($artMissing) {
    http_response_code(404);
    $article = [];
}

/* Load site header core (provides $siteTitle, $artistName, etc.) */
/* header_core prints its font <style> (and a debug toast) - capture it so it lands inside <head>, not before <!DOCTYPE> (pages rendered in quirks mode). */
ob_start();
@include_once SITE_ROOT . '/header/header_core.php';
$LUM_CORE_HEAD = (string)ob_get_clean();

/* Site identity — dynamic, never hardcoded */
$siteHost   = $_SERVER['HTTP_HOST'] ?? 'localhost';
$siteTitle  = isset($GLOBALS['siteTitle'])  ? (string)$GLOBALS['siteTitle']  : $siteHost;
$artistName = isset($GLOBALS['artistName']) ? (string)$GLOBALS['artistName'] : $siteTitle;

$ssFile = SITE_ROOT . '/admin/data/site-settings.json';
$ss = is_file($ssFile) ? (json_decode((string)@file_get_contents($ssFile), true) ?: []) : [];

/* Right-column injection — unified with the /?p= route (page_renderer) via the
 * content_injection resolver: Affiliate + UCS providers, site default per content-type
 * with per-item overrides. inject_* live in the PAGE JSON (not the ArticleStore), same as
 * page_renderer reads them, so both routes render identically. */
@include_once SITE_ROOT . '/includes/content_injection.inc.php';
@include_once SITE_ROOT . '/includes/shortcodes.php';
$ciHtml = '';
if (function_exists('ci_resolve') && function_exists('ci_build_html')) {
    $pjFile = SITE_ROOT . '/admin/data/pages/' . $__artSlug . '/' . $__artSlug . '.json';
    $pjData = (!$artMissing && is_file($pjFile)) ? (json_decode((string)@file_get_contents($pjFile), true) ?: []) : [];
    $ciHtml = ci_build_html(ci_resolve($pjData, true));   // always an article on this route
    if ($ciHtml !== '' && function_exists('apply_shortcodes')) {
        $ciHtml = apply_shortcodes($ciHtml);
    }
}
$showAside = trim($ciHtml) !== '';

/* Article meta */
/* a title or excerpt can carry inline markup (film titles
   as <em>…</em>) and it was being printed with the tags showing — in the heading,
   the browser tab, the search description and the image text. Plain words go
   everywhere an attribute or <title> is; only the visible heading keeps the italics. */
function art_plain($s): string {
    return trim(html_entity_decode(strip_tags((string)$s), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
}
function art_inline($s): string {
    return (string)preg_replace('~&lt;(/?)(em|i|strong|b)&gt;~i', '<$1$2>', art_h($s));
}
$artTitleRaw = !empty($article['title']) ? (string)$article['title'] : ($artIsBlogUrl ? 'Blog Post Not Found' : 'Article Not Found');
$artTitle    = art_plain($artTitleRaw);
$artDesc     = art_plain($article['meta_description'] ?? ($article['excerpt'] ?? ''));
$artImage   = $article['hero_image_url'] ?? ($article['hero_image'] ?? '');
$artDate    = $article['published_date'] ?? ($article['date'] ?? '');
$fullTitle  = $artTitle . ' — ' . $siteTitle;
@include_once SITE_ROOT . '/includes/seo_head.php';                 // plain site name in the tab
if (function_exists('seo_site_name')) $fullTitle = $artTitle . ' — ' . seo_site_name();

/* Inject OG for document_head_assets.php */
$GLOBALS['PAGE_OG_TITLE']       = $fullTitle;
$GLOBALS['PAGE_OG_DESCRIPTION'] = $artDesc;
$GLOBALS['PAGE_OG_IMAGE']       = $artImage ?: null;

/* Partials */
$HEAD_ASSETS = SITE_ROOT . '/header/document_head_assets.php';
$BODY_HEADER = SITE_ROOT . '/header/document_header_body.php';
$FOOTER_FILE = SITE_ROOT . '/footer.php';
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <?php if ($artPreview) echo am_preview_head(); echo $LUM_CORE_HEAD ?? ''; ?>
  <title><?php echo art_h($fullTitle); ?></title>
  <?php if (is_file($HEAD_ASSETS)) include $HEAD_ASSETS; /* it prints the description (PAGE_OG_DESCRIPTION) once */ ?>
  <?php if (!empty($article['slug'])): ?>
  <link rel="canonical" href="https://<?php echo art_h($siteHost); ?>/blog/<?php echo art_h($article['slug']); ?>">
  <?php endif; ?>
  <?php /* the article's own CSS box (saved by the article editor, cleaned on save like page CSS, guards here too) */
  $artOwnCss = is_array($article ?? null) ? trim((string)($article['css'] ?? '')) : '';
  if ($artOwnCss !== '') { $artOwnCss = preg_replace('~</?style\b[^>]*>~i', '', $artOwnCss); echo "\n  <style id=\"article-css\">\n" . str_ireplace('</style', '<\\/style', $artOwnCss) . "\n  </style>\n"; } ?>
</head>
<body class="ri-site">

<?php if ($artPreview) echo am_preview_bar(); if (is_file($BODY_HEADER)) include $BODY_HEADER; ?>

<?php
  /* Article width: articles match the page that lists them (the page holding
     [[article-showcase]]). That page's PageManager "Page Width" wins; else the site's page width;
     else the wide default in the CSS below. Article pages are not PageManager pages, which is why
     setting Page Width on a page never reached them. */
  $artPwStyle = '';
  foreach (glob(SITE_ROOT . '/admin/data/pages/*/*.json') ?: [] as $__pf) {
      if (basename($__pf) !== basename(dirname($__pf)) . '.json') continue;   // the page itself, not revisions/backups
      $__raw = (string)@file_get_contents($__pf);
      if (strpos($__raw, 'article-showcase') === false) continue;
      $__pw = (json_decode($__raw, true) ?: [])['page_max_width'] ?? '';
      if ($__pw === 'fluid' || $__pw === 'full') { $artPwStyle = '--article-max-width:min(1800px,96vw);'; break; }
      if (is_numeric($__pw) && (int)$__pw >= 480) { $artPwStyle = '--article-max-width:' . (int)$__pw . 'px;'; break; }
  }
  unset($__pf, $__raw, $__pw);
?>
<main id="content" class="content-wrapper"<?php echo $artPwStyle !== '' ? ' style="' . htmlspecialchars($artPwStyle, ENT_QUOTES) . '"' : ''; ?>>
<div class="content-inner">

<?php
if ($artMissing) {
    echo '<div style="max-width:680px;margin:60px auto;padding:0 20px;text-align:center;color:#888">';
    if ($artIsBlogUrl) {   // fix
        echo '<h2 style="color:#ccc">Blog post not found</h2>';
        echo '<p><a href="/blog" style="color:#888;text-decoration:none">← Back to Blog</a></p>';
    } else {
        echo '<h2 style="color:#ccc">Article not found</h2>';
        echo '<p><a href="/" style="color:#888;text-decoration:none">← Home</a></p>';
    }
    echo '</div>';
} else {
    $cat      = $article['category'] ?? '';
    $catLabel = ucwords(str_replace(['-', '_'], ' ', $cat));
    $hero     = $artImage;
    $dateFmt  = $artDate ? date('F j, Y', strtotime($artDate)) : '';
    $readTime = (int)($article['read_time'] ?? 4);
    $bodyHtml = $article['body_html'] ?? '';
    // Article bodies bypass page.php, so run them through the shortcode engine here too —
    // otherwise [[...]] (podcast-feed, stacks, galleries, ads) render as literal text.
    @include_once SITE_ROOT . '/includes/shortcodes.php';
    if ($bodyHtml !== '' && function_exists('apply_shortcodes')) {
        try { $bodyHtml = apply_shortcodes($bodyHtml); } catch (\Throwable $e) {}
    }
    // paid-link disclosure, optional auto-links, partner reach (AffiliateProducts; absent = nothing).
    if ($bodyHtml !== '' && function_exists('afp_pt_article_pass')) {
        try { $bodyHtml = afp_pt_article_pass($bodyHtml, (string)$__artSlug); } catch (\Throwable $e) {}
    }
    // film facts box (top) and "Films in this article" table (bottom), when the
    // article carries film_facts. Drawn here, never stored in the body.
    $filmTable = '';
    $amFilmBox = SITE_ROOT . '/admin/modules/ArticlesManager/lib/film_box.php';
    $amFilmFile = SITE_ROOT . '/admin/data/ArticlesManager/film_facts/' . preg_replace('/[^a-z0-9_-]/', '', (string)($article['slug'] ?? '')) . '.json';
    if (empty($article['film_facts']) && is_file($amFilmFile)) {
        $article['film_facts'] = json_decode((string)@file_get_contents($amFilmFile), true) ?: [];
    }
    if (!empty($article['film_facts']['films']) && is_file($amFilmBox)) {
        require_once $amFilmBox;
        $bodyHtml  = am_film_box_place($bodyHtml, am_film_box($article));
        $filmTable = am_film_table($article);
    }
    // Right-column injection ($ciHtml + $showAside) resolved above via the content_injection
    // resolver — same providers/config as the /?p= route. No per-route affiliate logic here.
    // members comment on articles by the blog's own process (BlogManager readers + comments:
    // one account, one moderation queue). Only for an article that is not a blog post (a post carries its own
    // thread in its body) and never on a draft preview; '' when BlogManager is absent or "Comments on articles" is off.
    $artComments = '';
    $bmRenderLib = SITE_ROOT . '/admin/modules/BlogManager/lib/render.php';
    if (empty($article['_blog']) && !$artPreview && is_file($bmRenderLib)) {
        try {
            require_once $bmRenderLib;
            if (function_exists('bm_readers_lib') && bm_readers_lib() && function_exists('bmr_article_comments_html')) {
                $artComments = bmr_article_comments_html((string)$__artSlug);
                if ($artComments !== '') $artComments = '<div class="blog-single__body blog-single__comments">' . $artComments . '</div>';
            }
        } catch (\Throwable $e) { error_log('article comments: ' . $e->getMessage()); $artComments = ''; }
    }
    // Like / Dislike under the article, for confirmed newsletter subscribers, when the owner turned "Like and Dislike under every
    // article" on (PodcastManager's Under the players settings; OFF by default). '' otherwise, so the page is byte for byte as before.
    $artReact = '';
    $artReactLib = SITE_ROOT . '/admin/modules/PodcastManager/includes/episode_social.php';
    if (!$artPreview && !empty($article) && is_file($artReactLib)) {
        try {
            require_once $artReactLib;
            if (function_exists('pfs_article_html')) {
                $artReact = pfs_article_html((string)$__artSlug);
                if ($artReact !== '') $artReact = '<div class="blog-single__body blog-single__react">' . $artReact . '</div>';
            }
        } catch (\Throwable $e) { error_log('article reactions: ' . $e->getMessage()); $artReact = ''; }
    }
    // a blog post keeps its sign-up box + thread out of its body (BlogManager's bm_article_for_slug
    // returns them as '_blog_readers') so they sit in the same place as an article's thread: the very bottom.
    if (!empty($article['_blog']) && trim((string)($article['_blog_readers'] ?? '')) !== '') {
        $artComments = '<div class="blog-single__body blog-single__comments">' . $article['_blog_readers'] . '</div>';
    }
    $author   = $article['author'] ?? $artistName;
    $tags     = $article['tags'] ?? [];
    // automatic display-ad slots, drawn by AffiliateProducts when it is
    // installed and holds an eligible ad; otherwise '' and the page is exactly as before.
    //   article-top = a "sponsored by" strip whose scope is this article's category (or "this site")
    //   article-end = a banner (else a half card) after the article body and share row
    $artAdSlot = function (string $slot, array $ctx = []): string {
        if (!function_exists('afp_render_slot')) return '';
        try { return (string)afp_render_slot($slot, $ctx); }
        catch (\Throwable $e) { error_log('article ad slot ' . $slot . ': ' . $e->getMessage()); return ''; }
    };
?>
<style>
.blog-single { max-width: 780px; margin: 0 auto; padding: 32px 36px 60px; background: rgba(10,12,18,0.55); backdrop-filter: blur(20px) saturate(1.3); -webkit-backdrop-filter: blur(20px) saturate(1.3); border: 1px solid rgba(255,255,255,0.07); border-radius: 16px; box-shadow: 0 8px 40px rgba(0,0,0,0.35); }
@media(max-width:600px){ .blog-single { padding: 20px 16px 40px; border-radius: 10px; } }
.blog-single__back { margin-bottom: 24px; }
.blog-single__back a { color: #888; font-size: 0.85rem; text-decoration: none; }
.blog-single__back a:hover { color: #ccc; }
.blog-single__hero { border-radius: 12px; overflow: hidden; margin-bottom: 32px; max-height: 720px; display: flex; justify-content: center; align-items: center; background: rgba(0,0,0,0.35); }
.blog-single__hero-img { max-width: 100%; max-height: 720px; width: auto; height: auto; object-fit: contain; display: block; }
/* A hero that fails twice collapses but stays in the DOM (data-failed), so the failure shows in devtools. */
.blog-single__hero--failed { display: none; }
.blog-single__cat { display: inline-block; font-size: 0.7rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.08em; color: rgba(255,255,255,0.6); background: rgba(255,255,255,0.06); border: 1px solid rgba(255,255,255,0.12); border-radius: 4px; padding: 2px 8px; margin-bottom: 10px; }
.blog-single__title { font-size: clamp(1.6rem,4vw,2.4rem); line-height: 1.25; margin: 10px 0 16px; color: #fff; }
.blog-single__meta { display: flex; flex-wrap: wrap; gap: 16px; font-size: 0.8rem; color: #777; margin-bottom: 32px; }
.blog-single__body { font-size: 1.02rem; line-height: 1.75; color: #c8d0dc; }
.blog-single__body h2 { font-size: 1.45rem; color: #fff; margin: 40px 0 14px; }
.blog-single__body h3 { font-size: 1.15rem; color: #e0e0e0; margin: 30px 0 10px; }
.blog-single__body p { margin: 0 0 18px; }
.blog-single__body ul, .blog-single__body ol { margin: 0 0 18px 22px; }
.blog-single__body li { margin-bottom: 6px; }
.blog-single__body a { color: rgba(255,255,255,0.65); }
.blog-single__body a:hover { color: #fff; }
.blog-single__body strong { color: #e8e8e8; }
.blog-single__body img { max-width: 100%; height: auto; max-height: 70vh; object-fit: contain; border-radius: 8px; display: block; }
.blog-single__body figure { margin: 24px 0; max-width: 100%; }
.blog-single__body figcaption { font-size: 0.78rem; color: #777; margin-top: 6px; line-height: 1.4; }
.blog-single__body iframe { max-width: 100%; border-radius: 8px; }
.blog-single__body .cd-glass { overflow: hidden; }
.blog-single__body .cd-hero-fig,
.blog-single__body .cd-secondary-fig { margin: 24px 0; max-width: 100%; }
.blog-single__body .cd-hero-img,
.blog-single__body .cd-secondary-img { width: 100%; height: auto; border-radius: 10px; display: block; object-fit: cover; }
.blog-single__body .cd-trailer-wrap { max-width: 100%; overflow: hidden; margin: 24px 0; }
.blog-single__body .cd-trailer { width: 100%; aspect-ratio: 16/9; border-radius: 8px; }
.blog-single__body .cinema-article-hero-fig,
.blog-single__body .cinema-article-hero-img,
.blog-single__body .miami-article-hero-fig,
.blog-single__body .miami-article-hero-img { max-width: 100%; }
.blog-single__body .cinema-article-hero-img,
.blog-single__body .miami-article-hero-img { width: 100%; height: auto; border-radius: 10px; display: block; object-fit: cover; }
.blog-single__body .cinema-article-figcaption,
.blog-single__body .miami-article-figcaption,
.blog-single__body .cd-figcaption { font-size: 0.78rem; color: #777; margin-top: 6px; line-height: 1.4; }
.blog-single__body .miami-article-glass,
.blog-single__body .cinema-article-glass,
.blog-single__body .cd-glass { overflow: hidden; max-width: 100%; }

.blog-single__body .cinema-article-hero-fig,
.blog-single__body .miami-article-hero-fig,
.blog-single__body .cd-hero-fig:first-of-type { display: none !important; }
.blog-single__body blockquote { border-left: 3px solid rgba(255,255,255,0.15); padding-left: 16px; color: #aaa; font-style: italic; margin: 24px 0; }
.blog-single__afp { margin-top: 48px; padding-top: 32px; border-top: 1px solid rgba(255,255,255,0.08); }
.blog-single__afp-heading { font-size: 0.72rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.12em; color: rgba(255,255,255,0.5); margin-bottom: 18px; }
.blog-single__tags { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 32px; }
.blog-single__tag { font-size: 0.72rem; color: #666; background: rgba(255,255,255,0.05); border: 1px solid rgba(255,255,255,0.1); border-radius: 4px; padding: 3px 10px; }

.blog-layout { display: grid; grid-template-columns: minmax(0, 1fr) 320px; gap: 32px; max-width: var(--article-max-width, var(--page-max-width, 1320px)); margin: 0 auto; padding: 0 16px; align-items: start; }
.blog-layout--no-aside { grid-template-columns: minmax(0, 1fr); max-width: var(--article-max-width, var(--page-max-width, 1320px)); }
.blog-layout .blog-single { max-width: none; margin: 0; }
.blog-aside { position: sticky; top: 20px; padding-top: 32px; align-self: start; }
.blog-single__gstack { margin: 30px 0; }
.blog-single__gstack--top { margin-top: 0; }
.blog-aside__gstack { margin-bottom: 28px; }
.blog-aside__afp-heading { font-size: 0.72rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.12em; color: rgba(255,255,255,0.5); margin: 0 0 16px; }
.blog-aside .afp-grid { display: grid; grid-template-columns: 1fr; gap: 12px; }
.blog-aside .afp-card { background: rgba(255,255,255,0.03); border: 1px solid rgba(255,255,255,0.08); border-radius: 8px; padding: 10px; }
.blog-aside .ci-inject { margin-bottom: 24px; }
.blog-aside .ci-inject__heading { font-size: 0.72rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.12em; color: rgba(255,255,255,0.5); margin: 0 0 16px; }
@media (max-width: 980px) {
  .blog-layout { grid-template-columns: 1fr; }
  .blog-aside { position: static; max-height: none; margin-top: 32px; padding-top: 0; border-top: 1px solid rgba(255,255,255,0.08); }
}

.blog-single__footer { margin-top: 48px; padding-top: 24px; border-top: 1px solid rgba(255,255,255,0.08); }
</style>

<div class="blog-layout<?php echo $showAside ? '' : ' blog-layout--no-aside'; ?>">
<article class="blog-single" itemscope itemtype="https://schema.org/Article">
  <div class="blog-single__back"><a href="/">← Home</a></div>

  <?php if ($hero): ?>
  <div class="blog-single__hero">
    <img src="<?php echo art_h($hero); ?>" alt="<?php echo art_h($artTitle); ?>" class="blog-single__hero-img" itemprop="image" onerror="if(!this.dataset.retry){this.dataset.retry='1';this.src+=(this.src.indexOf('?')<0?'?':'&')+'r='+Date.now();}else{this.dataset.failed='1';this.parentNode&&this.parentNode.classList.add('blog-single__hero--failed');}">
  </div>
  <?php endif; ?>

  <header>
    <?php if ($cat): ?>
    <span class="blog-single__cat"><?php echo art_h($catLabel); ?></span>
    <?php endif; ?>
    <h1 class="blog-single__title" itemprop="headline"><?php echo art_inline($artTitleRaw); ?></h1>
    <div class="blog-single__meta">
      <?php if ($dateFmt): ?>
      <span itemprop="datePublished" content="<?php echo art_h($artDate); ?>"><?php echo $dateFmt; ?></span>
      <?php endif; ?>
      <span><?php echo $readTime; ?> min read</span>
      <?php if ($author): ?>
      <span itemprop="author">By <?php echo art_h($author); ?></span>
      <?php endif; ?>
    </div>
<?php echo $artAdSlot('article-top', ['category' => (string)$cat, 'category_label' => $catLabel]); /* ; column 0 so an empty slot adds no bytes */ ?>
  </header>
<?php /* the episode made from this article, near the top so it is seen */
  if (is_file(SITE_ROOT . '/includes/podcast_episode_article.php')) { require_once SITE_ROOT . '/includes/podcast_episode_article.php';
      if (function_exists('pm_article_episode_html')) echo pm_article_episode_html((string)$__artSlug); } ?>

  <?php /* compact share rack at the top too, so sharing needs no scroll. Same function, size=compact; follows the bottom rack's code path. */
  $amRendererTop = SITE_ROOT . '/admin/modules/ArticlesManager/lib/renderers.php';
  if (is_file($amRendererTop)) {
      require_once $amRendererTop;
      if (function_exists('am_render_share_rack') && function_exists('am_share_top_enabled') && am_share_top_enabled($article)) {
          echo am_render_share_rack($article, ['size' => 'compact']);
      }
  } ?>
  <div class="blog-single__body" itemprop="articleBody">
    <?php echo $bodyHtml; ?>
  </div>
  <?php echo $filmTable; ?>
  <?php /* Inline film posters (cd-show-cover, injected by the article pipelines): small beside the text,
           click opens the site lightbox at a larger size.  2026-10-29. */ ?>
  <style>
  .blog-single .cd-show-cover{float:right;clear:right;width:150px;max-width:36%;margin:.35rem 0 .9rem 1.3rem}
  .blog-single .cd-show-cover img{display:block;width:100%;height:auto;border-radius:6px;cursor:zoom-in;box-shadow:0 4px 14px rgba(0,0,0,.35)}
  .blog-single .cd-show-cover figcaption{font-size:.72rem;line-height:1.3;margin-top:.35rem;text-align:center;opacity:.75}
  @media(max-width:600px){.blog-single .cd-show-cover{width:110px;max-width:34%;margin:.25rem 0 .7rem .9rem;float:right}}
  #lightbox-content img{max-height:calc(100vh - 170px);width:auto;max-width:92vw;object-fit:contain}   /* clear the podcast player bar */
  /* A run of 2+ posters becomes one compact grid */
  .blog-single .cd-cover-grid{float:right;clear:right;display:grid;grid-template-columns:repeat(var(--cols,2),64px);gap:6px;margin:.35rem 0 .9rem 1.3rem}
  .blog-single .cd-cover-grid .cd-show-cover{float:none;clear:none;width:auto;max-width:none;margin:0}
  .blog-single .cd-cover-grid .cd-show-cover img{border-radius:4px;box-shadow:0 2px 8px rgba(0,0,0,.35)}
  .blog-single .cd-cover-grid figcaption{display:none}
  @media(max-width:600px){.blog-single .cd-cover-grid{float:none;margin:.4rem 0 1rem;grid-template-columns:repeat(auto-fill,minmax(56px,1fr))}}
  </style>
  <script>
  document.addEventListener('DOMContentLoaded', function () {
    // Group each run of neighbouring posters (blank text between them is ignored) into one grid
    document.querySelectorAll('.blog-single .cd-show-cover').forEach(function (fig) {
      if (fig.parentNode.classList.contains('cd-cover-grid')) return;
      var run = [fig], n = fig.nextSibling;
      while (n) {
        if (n.nodeType === 3 && !n.textContent.trim()) { n = n.nextSibling; continue; }
        if (n.nodeType === 1 && n.classList.contains('cd-show-cover')) { run.push(n); n = n.nextSibling; continue; }
        break;
      }
      // Posters are injected after the paragraph that names them; float them beside that paragraph instead
      var lift = function (el) {
        var prev = el.previousElementSibling;
        if (prev && prev.tagName === 'P') prev.parentNode.insertBefore(el, prev);
      };
      if (run.length < 2) { lift(fig); return; }
      var g = document.createElement('div');
      g.className = 'cd-cover-grid';
      g.style.setProperty('--cols', run.length >= 5 ? 3 : 2);
      fig.parentNode.insertBefore(g, fig);
      run.forEach(function (f) {
        var im = f.querySelector('img'); if (im && im.alt) im.setAttribute('title', im.alt);
        g.appendChild(f);
      });
      lift(g);
    });
    if (!document.getElementById('lightbox')) return;   // the site lightbox lives in the footer
    document.querySelectorAll('.blog-single .cd-show-cover img').forEach(function (img) {
      var big = (img.getAttribute('src') || '').replace(/\/t\/p\/w\d+\//, '/t/p/w780/');
      img.setAttribute('data-lightbox', 'image');
      img.setAttribute('data-href', big);
      if (!img.hasAttribute('title')) img.setAttribute('title', 'Click to enlarge');
    });
  });
  </script>

  <?php
  /* ── ArticlesManager social share rack ──────────────────────────── */
  $amRenderer = SITE_ROOT . '/admin/modules/ArticlesManager/lib/renderers.php';
  if (is_file($amRenderer)) {
      require_once $amRenderer;
      if (function_exists('am_render_share_rack')) {
          echo am_render_share_rack($article);
      }
  }
  echo $artAdSlot('article-end');
  ?>

  <?php if (!empty($tags)): ?>
  <div class="blog-single__tags">
    <?php foreach ($tags as $tag): ?>
    <?php if (!empty($article['_blog']) && preg_match('/^[a-z0-9-]+$/', (string)$tag)): /* blog tags link to /blog/tag/<tag> */ ?>
    <a class="blog-single__tag" href="/blog/tag/<?php echo art_h($tag); ?>"><?php echo art_h($tag); ?></a>
    <?php else: ?>
    <span class="blog-single__tag"><?php echo art_h($tag); ?></span>
    <?php endif; ?>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>

  <?php echo $artReact; /* Like / Dislike row ('' when off), above the comments */ ?>

  <?php echo $artComments; /* the thread (articles with comments on, and a blog post's sign-up box + thread) comes last, after the share rack, the ad and the tags, just above the footer. '' when off. */ ?>

  <div class="blog-single__footer">
    <a href="/" style="color:rgba(255,255,255,0.5);font-weight:700;text-decoration:none;font-size:0.85rem">← Home</a>
  </div>
</article>
<?php if ($showAside): ?>
<aside class="blog-aside">
  <?php echo $ciHtml;   // UCS + Affiliate providers, resolved by content_injection (same as /?p=) ?>
</aside>
<?php endif; ?>
</div><!-- /blog-layout -->
<?php
// phones show at most 2 ads on an article (footer not counted; sold > gratis > house).
// Only on a page that holds a new-kind ad; a page with today's ads only gets nothing here.
if (function_exists('afp_phone_cap_css')) { try { echo afp_phone_cap_css(); } catch (\Throwable $e) {} }
?>

<script type="application/ld+json">
<?php echo json_encode([
    '@context' => 'https://schema.org',
    '@type' => 'Article',
    'headline' => art_plain($article['title'] ?? ''),
    'description' => $artDesc,
    'image' => $artImage ? 'https://' . $siteHost . $artImage : '',
    'datePublished' => $artDate ?: date('Y-m-d'),
    'author' => ['@type' => 'Organization', 'name' => $siteTitle],
    'publisher' => ['@type' => 'Organization', 'name' => $siteTitle, 'url' => 'https://' . $siteHost],
    'mainEntityOfPage' => ['@type' => 'WebPage', '@id' => 'https://' . $siteHost . '/blog/' . ($article['slug'] ?? '')],
] + (function_exists('am_film_jsonld') && ($amAbout = am_film_jsonld($article)) ? ['about' => $amAbout] : []), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE); ?>
</script>

<?php } // end article check ?>

</div>
</main>

<?php if (is_file($FOOTER_FILE)) include $FOOTER_FILE; ?>
<?php /* the article's own JS box, after the footer like page JS */
$artOwnJs = is_array($article ?? null) ? trim((string)($article['js'] ?? '')) : '';
if ($artOwnJs !== '') { $artOwnJs = preg_replace(['~^\s*<script\b[^>]*>~i', '~</script\s*>\s*$~i'], '', $artOwnJs); echo "\n<script id=\"article-js\">\n" . str_ireplace('</script', '<\\/script', $artOwnJs) . "\n</script>\n"; } ?>
</body>
</html>
