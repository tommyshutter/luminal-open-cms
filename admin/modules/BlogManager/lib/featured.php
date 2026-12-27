<?php
/**
 * Luminal CMS — BlogManager 2.1: the first picture in a post becomes its featured image
 * @file /admin/modules/BlogManager/lib/featured.php
 *
 * Developed for & licensed to Brightborn Group for Luminal CMS by Tim Morgan & Morphient AI
 *
 * Like other blog software: a post saved without a featured image takes the first picture in its body (a real
 * <img src>; a YouTube thumbnail picture only when the body has no other picture, the way [[article-showcase]]
 * already reads "first <img>"). Stored exactly like a chosen one (featured_image), so listings, cards, the
 * carousel, the new-post email and the share image (og) all read it with no extra code. Two flags on the post:
 *   featured_auto     the address this file set (absent once the author picks their own). While it is set, the
 *                     featured image follows the body's first picture (changed or removed picture → follows).
 *   featured_opt_out  true once the author REMOVES a featured image (the editor sends featured_cleared with the
 *                     empty field; an empty field without it keeps the stored picture): it is never silently re-added. Picking a
 *                     picture again (by hand, or the editor's "Use the first picture" button) clears it.
 * Never overwrites a picture the author chose. Pure functions, no I/O, except bm_featured_backfill().
 */
declare(strict_types=1);

/** The same address rule bm_api_post_fields() applies to a featured image typed into the editor. */
function bm_featured_url_ok(string $u): bool
{
    return $u !== '' && strlen($u) <= 2048 && preg_match('#^(https?://[^\s"<>]+|/[^\s"<>]*)$#i', $u) === 1 && !str_starts_with($u, '//');
}

function bm_featured_is_yt_thumb(string $u): bool
{
    return (bool) preg_match('#^https?://(?:i\.ytimg\.com|img\.youtube\.com)/#i', $u);
}

/** The first usable picture address in a body ('' = none). Entity-decoded (&amp; in a stored src). */
function bm_featured_first_image(string $html): string
{
    if ($html === '' || stripos($html, '<img') === false) return '';
    if (!preg_match_all('#<img\b[^>]*?\ssrc\s*=\s*("([^"]*)"|\'([^\']*)\'|([^\s>]+))#i', $html, $m, PREG_SET_ORDER)) return '';
    $yt = '';
    foreach ($m as $x) {
        $raw = $x[2] !== '' ? $x[2] : (($x[3] ?? '') !== '' ? $x[3] : ($x[4] ?? ''));
        $u = trim(html_entity_decode($raw, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if (!bm_featured_url_ok($u)) continue;            // data:, javascript:, protocol-relative, spaces … never
        if (bm_featured_is_yt_thumb($u)) { if ($yt === '') $yt = $u; continue; }
        return $u;
    }
    return $yt;
}

/**
 * Apply the rule to a post about to be saved. $stored = the file before this save (null for a new post);
 * $post = the merged record; $in = the editor's request (to tell "removed" from "not sent").
 */
function bm_featured_apply(?array $stored, array $post, array $in): array
{
    $cur = trim((string) ($post['featured_image'] ?? ''));
    $was = trim((string) ($stored['featured_image'] ?? ''));
    $auto = (string) ($stored['featured_auto'] ?? '');
    $opt = !empty($stored['featured_opt_out']);
    unset($post['featured_auto'], $post['featured_opt_out']);   // only this function sets them (never the client)
    $sent = array_key_exists('featured_image', $in);

    if ($sent && $cur === '' && $was !== '' && empty($in['featured_cleared'])) {
        $cur = $was;                                           // '' without the editor's "I emptied it" flag: keep it
    }
    if ($sent && $cur === '' && $was !== '') {
        $opt = true;                                           // the author cleared it: remember, never re-add
        $auto = '';
    } elseif ($cur !== '' && $cur !== $auto) {
        $opt = false;                                          // a picture the author chose
        $auto = '';
    }
    if (!empty($in['featured_use_first'])) { $opt = false; $cur = ''; $auto = ''; }   // "Use the first picture": automatic again

    $first = bm_featured_first_image((string) ($post['body_html'] ?? ''));
    if (!$opt && ($cur === '' || ($auto !== '' && $cur === $auto))) {
        $cur = $first;                                         // set, or follow the body's first picture
        $auto = $first;
    }
    $post['featured_image'] = $cur;
    if ($auto !== '' && $auto === $cur) $post['featured_auto'] = $auto;
    if ($opt) $post['featured_opt_out'] = true;
    return $post;
}

/**
 * For the site operator, per site: posts with no featured image and no opt-out get their first picture.
 * Dry run by default (nothing written). The post file is rewritten in place (updated_at, slug and status are
 * not touched), then the index is rebuilt once. Returns [['slug','image'], …] of what was (or would be) set.
 */
function bm_featured_backfill(bool $apply = false): array
{
    $out = [];
    foreach (glob(sb_posts_dir() . '/*.json') ?: [] as $file) {
        if (basename($file) === 'index.json') continue;
        $p = json_decode((string) @file_get_contents($file), true);
        if (!is_array($p) || !isset($p['slug'])) continue;
        if (trim((string) ($p['featured_image'] ?? '')) !== '' || !empty($p['featured_opt_out'])) continue;
        $img = bm_featured_first_image((string) ($p['body_html'] ?? ''));
        if ($img === '') continue;
        $out[] = ['slug' => (string) $p['slug'], 'image' => $img];
        if ($apply) {
            $p['featured_image'] = $img;
            $p['featured_auto'] = $img;
            sb_write_json($file, $p);
        }
    }
    if ($apply && $out) sb_rebuild_post_index();
    return $out;
}

/**
 * The body as the post PAGE draws it. article.php shows the featured image as the hero above the title; when
 * that picture was taken automatically from the body and is also the very first thing in the body, the page
 * would show it twice, one under the other. Only then is that one <img> left out of the PAGE (the stored post
 * is never changed; listings, the feed and the editor still have it). A picture further down the body, a
 * picture the author chose as featured, and a YouTube thumbnail (drawn as the player) always stay.
 */
function bm_featured_page_body(array $post): string
{
    $html = (string) ($post['body_html'] ?? '');
    $auto = (string) ($post['featured_auto'] ?? '');
    if ($auto === '' || $auto !== (string) ($post['featured_image'] ?? '') || bm_featured_is_yt_thumb($auto)) return $html;
    if (!preg_match('#<img\b[^>]*>#i', $html, $m, PREG_OFFSET_CAPTURE)) return $html;
    if (bm_featured_first_image($m[0][0]) !== $auto) return $html;
    $before = substr($html, 0, (int) $m[0][1]);
    /* a picture copied from another site sits in <figure> with its "Source:" caption; the opening tag right
       before it is not "content before the picture" (the caption stays, under the hero, as its credit) */
    $before = (string) preg_replace('#<figure\b[^>]*>\s*$#i', '', $before);
    $text = trim(str_replace(["\xC2\xA0", '&nbsp;'], ' ', html_entity_decode(strip_tags($before), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    if ($text !== '' || preg_match('#<(?:iframe|video|audio|figure|table|hr)\b|\{\{\s*media#i', $before)) return $html;
    return substr($html, 0, (int) $m[0][1]) . substr($html, (int) $m[0][1] + strlen($m[0][0]));
}
