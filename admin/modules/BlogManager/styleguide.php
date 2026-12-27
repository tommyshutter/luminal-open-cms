<?php
/**
 * Luminal CMS — Blog (BlogManager 2.0): the Style Guide page
 * @file /admin/modules/BlogManager/styleguide.php
 *
 * Developed for & licensed to Brightborn Group for Luminal CMS by Tim Morgan & Morphient AI
 *
 * . Shown in an iframe on the Blog admin
 * page's "Style guide" tab, so the admin page's own CSS can never restyle it.
 *
 * Every sample goes through the same path as a public post: bm_post_body_html() (the render-time
 * sanitiser, then media markers) and apply_shortcodes(), as article.php does. The page is drawn with the
 * site's own head (header_core + document_head_assets: theme, fonts, custom CSS), the site's background,
 * and article.php's own post CSS, read from this site's article.php at request time so the guide cannot
 * drift from the real post page. The site menu bar is hidden; it is not part of a post.
 *
 * Staff and admins only, GET only, writes nothing, never indexed. Notes sit beside each sample
 * (below it on narrow screens) in their own fixed style.
 */
declare(strict_types=1);

if (!defined('SITE_ROOT')) {
    define('SITE_ROOT', realpath(__DIR__ . '/../../..') ?: dirname(__DIR__, 3));
}

require_once SITE_ROOT . '/admin/config/site_config.php';
require_once SITE_ROOT . '/admin/modules/UserManager/guard.php';
guard_require_auth();
$sgRole = (function_exists('hasRole') && hasRole('admin')) ? 'admin' : ((function_exists('hasRole') && hasRole('staff')) ? 'staff' : '');
if ($sgRole === '') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo "Not allowed.\n";
    exit;
}
$sgMethod = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
if ($sgMethod !== 'GET' && $sgMethod !== 'HEAD') {
    http_response_code(405);
    header('Allow: GET, HEAD');
    exit;
}
if (function_exists('session_write_close')) @session_write_close();   // read-only: release the session lock at once

require_once __DIR__ . '/lib/render.php';
@include_once SITE_ROOT . '/includes/shortcodes.php';

/* ── the site's own head, as article.php builds it ─────────────────────── */
ob_start();
@include_once SITE_ROOT . '/header/header_core.php';
$sgCoreHead = (string) ob_get_clean();
/* A staff view of the guide is not a visit: keep the stats pixel off for this one response (nothing saved). */
if (isset($GLOBALS['SITE_SETTINGS']) && is_array($GLOBALS['SITE_SETTINGS'])) $GLOBALS['SITE_SETTINGS']['stats_pixel_enabled'] = false;
else $GLOBALS['SITE_SETTINGS'] = ['stats_pixel_enabled' => false];
@include_once SITE_ROOT . '/includes/seo_head.php';
$sgSite = function_exists('seo_site_name') ? seo_site_name() : (string) ($GLOBALS['siteTitle'] ?? bm_site_host());
$GLOBALS['PAGE_OG_TITLE'] = 'Blog style guide — ' . $sgSite;
$GLOBALS['PAGE_OG_DESCRIPTION'] = '';
$GLOBALS['PAGE_OG_IMAGE'] = null;

/* These headers come after header_core, so they win over anything it set. */
if (!headers_sent()) {
    header('X-Robots-Tag: noindex, nofollow');
    header('Cache-Control: no-store, private');
    header('X-Frame-Options: SAMEORIGIN');
}

/* ── article.php's own post CSS, read from this site's article.php ─────── */
function sg_article_css(): string
{
    $src = (string) @file_get_contents(SITE_ROOT . '/article.php');
    if ($src === '' || !preg_match_all('#^[ \t]*<style>[ \t]*\R(.*?)</style>#ms', $src, $m)) return '';
    $out = '';
    foreach ($m[1] as $css) {
        if (strpos($css, '.blog-single') === false || strpos($css, '<?') !== false) continue;   // only plain CSS blocks for the post
        $out .= '<style data-from="article.php">' . str_ireplace('</style', '', $css) . "</style>\n";
    }
    return $out;
}
$sgArticleCss = sg_article_css();

/* ── sample pictures: this site's newest post picture when it is on disk, else the bundled one ─── */
$sgSample = '/admin/modules/BlogManager/css/styleguide-sample.svg';
$sgPic = $sgSample;
$sgPicNote = 'a sample picture';
foreach (bm_public_posts() as $p) {
    $img = (string) ($p['featured_image'] ?? '');
    if ($img !== '' && preg_match('#^/[A-Za-z0-9/_.\-]+\.(jpe?g|png|webp|gif)$#i', $img) && is_file(SITE_ROOT . $img)) {
        $sgPic = $img;
        $sgPicNote = 'the picture of your newest post';
        break;
    }
}

/** One sample through the public render path (sanitiser + media markers + shortcodes), as article.php shows it. */
function sg_render(string $html): string
{
    $out = bm_post_body_html(['body_html' => $html]);
    if ($out !== '' && function_exists('apply_shortcodes')) {
        try { $out = (string) apply_shortcodes($out); } catch (\Throwable $e) {}
    }
    return $out;
}

/* ── the samples: [id, label, sample HTML (rendered like a post), note HTML (ours, static)] ─────── */
$P = bm_h($sgPic);
$samples = [
    ['paragraph', 'Paragraphs', <<<HTML
<p>Most of a post is plain paragraphs. This is how body text looks on this site: its size, its line spacing and its colour against the page behind it.</p>
<p>A second paragraph starts after a gap like this one. Readers on phones see four or five lines at a time, so short paragraphs are easier to follow than long ones.</p>
HTML, <<<HTML
<p><b>Use for</b> everything that is not a heading, list, quote or picture.</p>
<p>Keep paragraphs short: two to four sentences. Put the point of the post in the first paragraph. The excerpt (Posts → Excerpt) is separate and is what listings show.</p>
HTML],
    ['h2', 'Heading 2 (H2)', <<<HTML
<h2>A main section of the post</h2>
<p>Text under a section heading.</p>
HTML, <<<HTML
<p><b>Use for</b> the main sections of a post. In the editor: the <b>H2</b> button.</p>
<p>The post title is already the page's top heading (H1), so headings inside a post start at H2. Never use a heading only to make text big or bold.</p>
HTML],
    ['h3', 'Heading 3 (H3)', <<<HTML
<h3>A smaller part inside that section</h3>
<p>Text under a sub-heading.</p>
HTML, <<<HTML
<p><b>Use for</b> a part inside an H2 section, such as one step, one product or one question. In the editor: the <b>H3</b> button.</p>
<p>Use an H3 only under an H2. Don't jump straight from the title to H3.</p>
HTML],
    ['h4', 'Heading 4 (H4)', <<<HTML
<h4>A fourth-level heading</h4>
<p>Text under it.</p>
HTML, <<<HTML
<p><b>Avoid.</b> The editor has no H4 button. H4s only arrive in imported posts, and this site's post style does not design them, so they may look the same as body text. If a post needs H4s, split it up or use an H3.</p>
HTML],
    ['inline', 'Bold, italic, links, inline code', <<<HTML
<p>Use <strong>bold</strong> for the few words a skimming reader must not miss, and <em>italic</em> for titles of books, films and shows. A <a href="#sg-inline">link looks like this</a> in a sentence. A short technical name, like <code>settings.json</code>, can be shown as inline code. <u>Underline</u> and <s>strike-through</s> are in the editor too.</p>
HTML, <<<HTML
<p><b>Bold</b>: a few words per section at most. If everything is bold, nothing stands out.</p>
<p><b>Links</b>: the linked words should say where they go ("read the growing guide"), never "click here".</p>
<p><b>Underline</b>: avoid. Readers take it for a link.</p>
<p><b>Inline code</b>: only for file names, commands or exact text a reader will type.</p>
HTML],
    ['lists', 'Bulleted and numbered lists', <<<HTML
<ul><li>A bulleted list, for items in no particular order</li><li>Each item short, ideally one line</li><li>Three to seven items read best</li></ul>
<ol><li>A numbered list, for steps that must happen in order</li><li>Or for a ranking, best first</li><li>The numbers are added for you</li></ol>
HTML, <<<HTML
<p><b>Bullets</b> when order does not matter. <b>Numbers</b> for steps or rankings.</p>
<p>Start every item the same way (all verbs, or all nouns). Don't put a heading or a long paragraph inside an item.</p>
HTML],
    ['quote', 'Quotation (blockquote)', <<<HTML
<blockquote><p>A good quotation is someone else's words, worth repeating exactly as they said them.</p></blockquote>
<p>— Name of the person quoted, where they said it</p>
HTML, <<<HTML
<p><b>Use only for quotations</b>: words someone said or wrote. Say who said it, in the line after.</p>
<p>Don't use the quote style to highlight your own sentences or as a box for tips. Use bold or a short paragraph instead.</p>
HTML],
    ['codeblock', 'Code block', <<<HTML
<pre><code>Text that must be copied exactly,
such as a command or a short snippet, keeps its spacing here.</code></pre>
HTML, <<<HTML
<p><b>Use for</b> code, commands or exact text a reader will copy. Never use it for ordinary text: on phones a long line scrolls sideways.</p>
<p>This site's post style does not design code blocks; this is how they look here.</p>
HTML],
    ['table', 'Table', <<<HTML
<table><thead><tr><th>Size</th><th>Width</th><th>Use</th></tr></thead><tbody><tr><td>Small</td><td>600 px</td><td>Beside text</td></tr><tr><td>Large</td><td>1600 px</td><td>Featured picture</td></tr></tbody></table>
HTML, <<<HTML
<p><b>Use only for data</b>: rows and columns a reader compares. Never use a table to lay out a page.</p>
<p>Keep it to three or four short columns so it fits a phone. The editor has no table button; tables come from imported posts. This site's post style does not design tables; this is how they look here.</p>
HTML],
    ['hr', 'Divider (horizontal line)', <<<HTML
<p>The end of one part of the story.</p>
<hr>
<p>The start of a different part, without a heading.</p>
HTML, <<<HTML
<p><b>Use for</b> a change of scene or topic where a heading would be too much. In the editor: the <b>—</b> button.</p>
<p>Don't put one before every heading: the heading already separates.</p>
HTML],
    ['figure', 'Picture with a caption', <<<HTML
<figure><img src="{$P}" alt="Describe what the picture shows here"><figcaption>A caption says what the picture is, or who took it.</figcaption></figure>
HTML, <<<HTML
<p><b>Size</b>: at least 1200 px wide; JPEG or WebP for photos. Uploads larger than 2000 px are scaled down for you. A picture is never taller than about two-thirds of the reader's screen.</p>
<p><b>Alt text</b> (the description): say what the picture shows for someone who cannot see it, in one sentence. Leave out "image of". The editor takes it from the file name and has no box to change it yet, so name the file for what it shows before you upload it (for example <i>hemp-field-at-sunrise.jpg</i>).</p>
<p><b>Caption</b>: optional. The editor has no caption button yet; captions come from imported posts.</p>
HTML],
    ['beside', 'Picture beside the text', <<<HTML
<p><img src="{$P}" alt="A smaller picture placed beside the text" data-align="left" width="320">A picture can sit to the left or right of a paragraph, with the text running beside it. Choose the side with the editor's picture controls after you click the picture. On a phone the picture moves above the text and uses the full width, so this paragraph wraps around it only on wider screens.</p>
HTML, <<<HTML
<p><b>Use for</b> a small, supporting picture: a product, a portrait, a cover. About 600 px wide is plenty.</p>
<p>Give it a paragraph long enough to run beside it. Never put two side pictures in a row.</p>
HTML],
    ['embed', 'Embedded video or post', '', <<<HTML
<p><b>Video and social posts</b> (YouTube, Vimeo and similar) appear at the full width of the text, in a 16:9 frame.</p>
<p>Add them with the editor's own embed tools. Don't paste "embed code" from another site: for safety the site removes it, and a pasted player becomes a plain link.</p>
HTML],
];

/* The featured image + title + meta line, as article.php draws them. */
$sgToday = date('F j, Y');
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<?= $sgCoreHead ?>
<title><?= bm_h('Blog style guide — ' . $sgSite) ?></title>
<?php if (is_file(SITE_ROOT . '/header/document_head_assets.php')) include SITE_ROOT . '/header/document_head_assets.php'; ?>
<meta name="robots" content="noindex, nofollow">
<?= $sgArticleCss ?>
<?= bm_blog_css() ?>
<style id="bm-sg">
/* The guide's own parts: the site menu bar hidden, notes in a fixed style of their own. */
#dhb-header,#lum-menu-bar,.lum-pin-spacer{display:none!important}
.content-wrapper{padding-top:24px}
.bm-sg-intro{max-width:none;margin:0 0 28px;padding:14px 16px;border-radius:10px;background:rgba(0,0,0,.55);color:#e6ebf2;font:14px/1.55 system-ui,-apple-system,"Segoe UI",Roboto,sans-serif}
.bm-sg-intro b{color:#fff}
.bm-sg-intro .bm-sg-facts{display:block;margin-top:6px;color:#b9c3cf;font-size:13px}
.blog-single .bm-sg-row{display:grid;grid-template-columns:minmax(0,1fr) 280px;gap:28px;align-items:start;padding:22px 0;border-top:1px dashed rgba(255,255,255,.16)}
.blog-single .bm-sg-row:first-of-type{border-top:0}
.blog-single .bm-sg-row > .blog-single__body{min-width:0}
.blog-single .bm-sg-row > .blog-single__body > :last-child{margin-bottom:0}
.blog-single .bm-sg-note{position:sticky;top:12px;margin:0;padding:12px 14px;border-radius:8px;border-left:3px solid #f4b942;background:rgba(8,10,16,.82);color:#d7dee8;
  font:13px/1.5 system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;letter-spacing:normal;text-transform:none;font-style:normal;text-align:left}
.blog-single .bm-sg-note .bm-sg-label{display:block;margin:0 0 6px;color:#f4b942;font:700 11px/1.3 system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;letter-spacing:.08em;text-transform:uppercase}
.blog-single .bm-sg-note p{margin:0 0 6px;padding:0;font:inherit;color:inherit;line-height:1.5}
.blog-single .bm-sg-note p:last-child{margin-bottom:0}
.blog-single .bm-sg-note b{color:#fff;font-weight:700}
.blog-single .bm-sg-embed{display:flex;align-items:center;justify-content:center;aspect-ratio:16/9;border:2px dashed rgba(255,255,255,.3);border-radius:8px;background:rgba(0,0,0,.35);
  color:#cfd6e0;font:600 14px/1.4 system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;text-align:center;padding:12px}
.blog-single .bm-sg-hero-note{margin:0 0 26px}
.bm-sg-warn{margin:0 0 18px;padding:10px 14px;border-radius:8px;background:#5a1d1d;color:#fff;font:14px/1.5 system-ui,sans-serif}
html.bm-sg-plain .bm-sg-note,html.bm-sg-plain .bm-sg-intro{display:none!important}
html.bm-sg-plain .blog-single .bm-sg-row{grid-template-columns:minmax(0,1fr);border-top:0;padding:0}
@media (max-width:860px){
  .blog-single .bm-sg-row{grid-template-columns:minmax(0,1fr);gap:12px}
  .blog-single .bm-sg-note{position:static}
}
</style>
</head>
<body class="ri-site bm-sg-page">
<?php if (is_file(SITE_ROOT . '/header/document_header_body.php')) include SITE_ROOT . '/header/document_header_body.php'; ?>
<main id="content" class="content-wrapper">
<div class="content-inner">
<div class="blog-layout blog-layout--no-aside">
<article class="blog-single" aria-label="Blog style guide">
<?php if ($sgArticleCss === ''): ?>
  <p class="bm-sg-warn" role="alert">This site's article page could not be read, so the post styling below may not match the real post page. Tell the site's developer.</p>
<?php endif; ?>
  <div class="bm-sg-intro">
    <b>How a blog post looks on <?= bm_h($sgSite) ?>.</b> Every sample below is drawn the way a published post is, with this site's own fonts, colours and background. The notes say when to use each part.
    <span class="bm-sg-facts" id="bm-sg-facts"></span>
  </div>

  <div class="bm-sg-row" id="sg-featured">
    <div>
      <div class="blog-single__hero">
        <img src="<?= $P ?>" alt="Post title" class="blog-single__hero-img">
      </div>
      <header>
        <span class="blog-single__cat">Category</span>
        <h1 class="blog-single__title">The post title is the page's main heading</h1>
        <div class="blog-single__meta"><span><?= bm_h($sgToday) ?></span><span>4 min read</span><span>By Author Name</span></div>
      </header>
    </div>
    <aside class="bm-sg-note"><span class="bm-sg-label">Featured picture, title, category</span>
      <p><b>Featured picture</b> (Posts → Picture): 1600 × 900 px (16:9), JPEG or WebP, under about 400 KB. Listings and the carousel crop it to 16:9, so keep the subject in the middle. It is also the picture shown when the post is shared.</p>
      <p><b>Title</b>: the only H1 on the page. Under about 70 characters so it fits search results.</p>
      <p>This sample uses <?= bm_h($sgPicNote) ?>.</p>
    </aside>
  </div>

<?php foreach ($samples as [$id, $label, $html, $note]): ?>
  <div class="bm-sg-row" id="sg-<?= bm_h($id) ?>">
    <div class="blog-single__body">
<?php if ($id === 'embed'): ?>
      <div class="bm-sg-embed">Video or social post<br>(shown here at full text width, 16:9)</div>
<?php else: ?>
      <?= sg_render($html) ?>
<?php endif; ?>
    </div>
    <aside class="bm-sg-note"><span class="bm-sg-label"><?= bm_h($label) ?></span><?= $note ?></aside>
  </div>
<?php endforeach; ?>
</article>
</div>
</div>
</main>
<script>
(function () {
  /* The fonts this site really uses for post text and headings, as the browser resolved them. */
  var body = document.querySelector('#sg-paragraph .blog-single__body p'), h2 = document.querySelector('#sg-h2 h2'), out = document.getElementById('bm-sg-facts');
  if (!body || !out || !window.getComputedStyle) return;
  var first = function (f) { return String(f || '').split(',')[0].replace(/["']/g, '').trim(); };
  var b = getComputedStyle(body), h = h2 ? getComputedStyle(h2) : null;
  out.textContent = 'Text: ' + first(b.fontFamily) + ', ' + Math.round(parseFloat(b.fontSize)) + ' px'
    + (h ? ' · Headings: ' + first(h.fontFamily) + ', H2 ' + Math.round(parseFloat(h.fontSize)) + ' px' : '');
})();
</script>
<script src="/js/main.js"></script>
</body>
</html>
