<?php
/**
 * Luminal CMS — BlogManager 2.1: pictures from other sites are kept in this site's own store
 * @file /admin/modules/BlogManager/lib/localize.php
 *
 * Developed for & licensed to Brightborn Group for Luminal CMS by Tim Morgan & Morphient AI
 *
 * The owner asked: "if we drag and drop an image from somewhere else … save the image locally in case it is removed from the
 * source; call out 'Image added to local store'; caption image with source". A picture in a post body whose address
 * is on another site is copied here by the importer's side-loader (sb_sideload_image: http/https only, each hop
 * resolved once and pinned, private / loopback / link-local / CGNAT refused, size-capped, type sniffed, re-encoded
 * through GD, never SVG), its src becomes the local copy, the original address is kept in data-source-url, and it is
 * wrapped in <figure> with a small, editable caption "Source: X" linked to the original (only a picture standing on
 * its own in the body or a top-level paragraph; one inside a link, list or an old caption box just gets the copy). One copy per source
 * address (media/images/blog/posts/src_<hash>.<ext>), so a second save or a second post reuses it.
 * A copy that cannot be made keeps the remote src and gets data-source-url = that same address ("still linked to
 * the source"; saves do not retry it, the backfill with retry does). YouTube thumbnails (drawn as the player) are
 * left alone. A post still in the old blog's markup (legacy_markup) keeps that markup: only the src and the <figure>.
 *   bm_localize_body($html, $retry)          → ['html', 'added' => [[src, local]], 'failed' => [[src, reason]], 'changed']
 *   bm_localize_one($url)                    → ['ok', 'url', 'label', 'error']   (the editor's drop / paste call)
 *   bm_source_label($url)                    → 'X' | 'Facebook' | 'Instagram' | 'YouTube' | 'example.com'
 */
declare(strict_types=1);

function bm_source_label(string $url): string
{
    $h = strtolower((string) parse_url($url, PHP_URL_HOST));
    $h = preg_replace('/^www\./', '', $h) ?? $h;
    $map = ['twimg.com' => 'X', 'x.com' => 'X', 'twitter.com' => 'X', 'fbcdn.net' => 'Facebook', 'facebook.com' => 'Facebook',
            'cdninstagram.com' => 'Instagram', 'instagram.com' => 'Instagram', 'ytimg.com' => 'YouTube', 'youtube.com' => 'YouTube',
            'tiktokcdn.com' => 'TikTok', 'tiktok.com' => 'TikTok', 'redd.it' => 'Reddit', 'redditmedia.com' => 'Reddit', 'reddit.com' => 'Reddit',
            'pinimg.com' => 'Pinterest', 'googleusercontent.com' => 'Google', 'media.giphy.com' => 'GIPHY', 'giphy.com' => 'GIPHY'];
    foreach ($map as $dom => $label) if ($h === $dom || str_ends_with($h, '.' . $dom)) return $label;
    return $h;
}

/** True for an address on another site that should be copied here. */
function bm_localize_wanted(string $src): bool
{
    if (!preg_match('#^https?://#i', $src)) return false;
    if (preg_match('#^https?://(?:i\.ytimg\.com|img\.youtube\.com)/#i', $src)) return false;   // the YouTube player's picture
    $me = strtolower((string) preg_replace('/:\d+$/', '', (string) ($_SERVER['HTTP_HOST'] ?? '')));
    $h = strtolower((string) parse_url($src, PHP_URL_HOST));
    return $h !== '' && $h !== $me && $h !== 'www.' . $me;
}

/** Copy one remote picture here (or find the copy made before). */
function bm_localize_one(string $url): array
{
    $url = trim($url);
    $fail = fn(string $e) => ['ok' => false, 'url' => '', 'label' => bm_source_label($url), 'error' => $e];
    if (!bm_localize_wanted($url)) return $fail('not a picture on another site');
    $key = 'src_' . substr(hash('sha256', $url), 0, 24);
    $dir = sb_post_images_dir();
    foreach (glob($dir . '/' . $key . '.*') ?: [] as $f) if (is_file($f) && !str_contains($f, '.tmp')) return ['ok' => true, 'url' => sb_image_url($f), 'label' => bm_source_label($url), 'error' => null];
    if (!function_exists('sb_sideload_image')) {
        $f = dirname(__DIR__) . '/siteblog/SiteBlogImport.php';
        if (is_file($f)) require_once $f;
    }
    if (!function_exists('sb_sideload_image')) return $fail('side-loader missing');
    $r = sb_sideload_image($url, ['timeout' => 8]);
    if (empty($r['ok'])) return $fail((string) ($r['error'] ?? 'fetch failed'));
    $got = sb_site_root() . (string) parse_url((string) $r['path'], PHP_URL_PATH);
    $ext = strtolower(pathinfo($got, PATHINFO_EXTENSION));
    $dest = $dir . '/' . $key . '.' . $ext;
    if (is_file($got) && @rename($got, $dest)) return ['ok' => true, 'url' => sb_image_url($dest), 'label' => bm_source_label($url), 'error' => null];
    return ['ok' => true, 'url' => (string) $r['path'], 'label' => bm_source_label($url), 'error' => null];
}

/** The caption element: "Source: <a href=original>label</a>" (escaped by DOM). */
function bm_localize_caption(DOMDocument $dom, string $src, string $label): DOMElement
{
    $cap = $dom->createElement('figcaption');
    $cap->appendChild($dom->createTextNode('Source: '));
    $a = $dom->createElement('a');
    $a->setAttribute('href', $src);
    $a->setAttribute('target', '_blank');
    $a->setAttribute('rel', 'noopener nofollow');
    $a->appendChild($dom->createTextNode($label));
    $cap->appendChild($a);
    return $cap;
}

/**
 * Copy every remote picture of a body here and caption it; also put any picture followed by its caption back
 * inside one <figure> (the editor has no figure box: it hands back <img><figcaption> side by side).
 * $retry = also try again pictures that failed before (src === data-source-url). $fetch = false: no network.
 */
function bm_localize_body(string $html, bool $retry = false, bool $fetch = true): array
{
    $out = ['html' => $html, 'added' => [], 'failed' => [], 'changed' => false];
    if ($html === '' || (stripos($html, '<img') === false)) return $out;
    if (!preg_match('#<img\b[^>]*\bsrc\s*=\s*["\']?https?://#i', $html) && stripos($html, '<figcaption') === false) return $out;

    $dom = new DOMDocument();
    $prev = libxml_use_internal_errors(true);
    $dom->loadHTML('<?xml encoding="UTF-8"><div id="bm-loc-root">' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NOERROR | LIBXML_NOWARNING);
    libxml_clear_errors(); libxml_use_internal_errors($prev);
    $root = $dom->getElementById('bm-loc-root') ?: (new DOMXPath($dom))->query('//*[@id="bm-loc-root"]')->item(0);
    if (!$root instanceof DOMElement) return $out;
    $changed = false;

    foreach (iterator_to_array($dom->getElementsByTagName('img')) as $img) {
        /** @var DOMElement $img */
        $src = trim($img->getAttribute('src'));
        $known = trim($img->getAttribute('data-source-url'));
        $todo = bm_localize_wanted($src) && ($known === '' || ($retry && $known === $src));
        $label = '';
        if ($todo && $fetch) {
            $r = bm_localize_one($src);
            $label = $r['label'];
            $img->setAttribute('data-source-url', $src);
            if ($r['ok']) { $img->setAttribute('src', $r['url']); $out['added'][] = [$src, $r['url']]; }
            else $out['failed'][] = [$src, (string) $r['error']];
            $changed = true;
            $known = $src;
        }
        /* the figure: around the picture and its caption (a new caption for a picture just copied) */
        $parent = $img->parentNode;
        $next = $img->nextSibling;
        while ($next && $next->nodeType === XML_TEXT_NODE && trim($next->nodeValue) === '') $next = $next->nextSibling;
        $hasCap = $next instanceof DOMElement && strtolower($next->nodeName) === 'figcaption';
        if ($parent instanceof DOMElement && strtolower($parent->nodeName) === 'figure') {
            if ($label !== '' && $parent->getElementsByTagName('figcaption')->length === 0) { $parent->appendChild(bm_localize_caption($dom, $known, $label)); $changed = true; }
            continue;
        }
        if (!$hasCap && $label === '') continue;
        /* only a picture standing on its own (in the body, or alone-ish in a paragraph) gets a figure + caption; one
           inside a link, a list, an old blog's caption box etc. keeps its place: just the copy + data-source-url */
        $pTag = $parent instanceof DOMElement ? strtolower($parent->nodeName) : '';
        if (!($parent === $root || ($pTag === 'p' && $parent->parentNode === $root))) continue;
        $fig = $dom->createElement('figure');
        /* a picture inside a paragraph: the figure goes where the paragraph is (a figure cannot sit in a <p>) */
        $anchor = $img;
        if ($parent instanceof DOMElement && strtolower($parent->nodeName) === 'p') $anchor = $parent;
        $anchor->parentNode->insertBefore($fig, $anchor);
        $fig->appendChild($img);
        if ($hasCap) $fig->appendChild($next);
        elseif ($label !== '') $fig->appendChild(bm_localize_caption($dom, $known, $label));
        if ($anchor !== $img && trim($anchor->textContent) === '' && $anchor->getElementsByTagName('img')->length === 0) $anchor->parentNode->removeChild($anchor);
        $changed = true;
    }
    if (!$changed) return $out;
    $h = '';
    foreach (iterator_to_array($root->childNodes) as $n) $h .= $dom->saveHTML($n);
    $out['html'] = $h;
    $out['changed'] = $h !== $html;
    return $out;
}

/** For the site operator, per site: copy pictures from other sites in existing posts here (dry run by default: lists). */
function bm_localize_backfill(bool $apply = false): array
{
    $out = [];
    foreach (glob(sb_posts_dir() . '/*.json') ?: [] as $file) {
        if (basename($file) === 'index.json') continue;
        $p = json_decode((string) @file_get_contents($file), true);
        if (!is_array($p) || !isset($p['slug'])) continue;
        $body = (string) ($p['body_html'] ?? '');
        $remote = [];
        if (preg_match_all('#<img\b[^>]*>#i', $body, $m)) foreach ($m[0] as $tag) {
            if (!preg_match('#\bsrc\s*=\s*"([^"]*)"#i', $tag, $s)) continue;
            $src = html_entity_decode($s[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $known = preg_match('#\bdata-source-url\s*=\s*"([^"]*)"#i', $tag, $k) ? html_entity_decode($k[1], ENT_QUOTES | ENT_HTML5, 'UTF-8') : '';
            if (bm_localize_wanted($src) && ($known === '' || $known === $src)) $remote[] = $src;
        }
        if (!$remote) continue;
        $row = ['slug' => (string) $p['slug'], 'images' => $remote, 'added' => 0, 'failed' => 0];
        if ($apply) {
            $r = bm_localize_body($body, true);
            $row['added'] = count($r['added']); $row['failed'] = count($r['failed']);
            if ($r['changed']) {
                $p['body_html'] = $r['html'];
                if (function_exists('bm_featured_apply')) $p = bm_featured_apply($p, $p, []);   // an automatic featured image follows the copy
                if (function_exists('bm_thumb_apply')) $p = bm_thumb_apply($p, true);
                sb_write_json($file, $p);
            }
        }
        $out[] = $row;
    }
    if ($apply && $out) sb_rebuild_post_index();
    return $out;
}
