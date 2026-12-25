<?php
/**
 * Luminal CMS — BlogManager 2.0: share resolution (YouTube, Vimeo, X, Facebook, Instagram, TikTok)
 * @file /admin/modules/BlogManager/siteblog/SiteBlogShare.php
 *
 * Developed for & licensed to Brightborn Group for Luminal CMS by Tim Morgan & Morphient AI
 *
 * a link to a video or a social post, placed in a post on a line of its own,
 * shows IN the post as the real player / post. Built on the original {{media:PROVIDER:REF[:PLACEMENT]}}
 * markers (SiteBlogFunctions.php, MEDIA DROPZONES): we store provider + id and render the embed
 * ourselves, so every post can be restyled or re-pointed centrally later.
 *
 *   sb_share_parse($url)          strict per-provider URL parser -> ['ok','provider','ref','url',...]
 *   sb_share_ref($provider,$ref)  re-validates a stored marker ref (markers can be hand-typed/imported)
 *   sb_share_marker($parsed,$pl)  the marker text for a parsed URL
 *   sb_share_render(...)          one embed (wrapper + player + a plain fallback link)
 *   sb_share_autoembed($html)     a supported bare URL alone in a TOP-LEVEL paragraph -> its marker;
 *                                 a top-level YouTube THUMBNAIL picture -> the YouTube marker
 *   sb_share_yt_thumb_id($src)    the video id of a YouTube thumbnail picture address, or ''
 *   sb_share_feed_html($html)     markers -> a plain linked line (RSS, email: no scripts, no iframes)
 *   sb_share_plain_text($text)    markers -> "Provider: URL" (excerpts, text contexts)
 *   sb_share_loader_tag($html)    the one deferred loader script, only when the HTML has an embed
 *
 * Nothing here fetches anything. Short links that only a fetch could
 * resolve (vm.tiktok.com, vt.tiktok.com, tiktok.com/t/…, facebook.com/share/…, fb.watch/…) are refused with
 * error 'short_link' so the editor can ask the author for the full link. Hosts are matched EXACTLY
 * (no suffix matching), userinfo / ports / non-http(s) schemes / percent-escapes in ids / extra
 * path segments are refused, ids are matched by anchored character-class patterns, and every value
 * written into HTML is escaped. Provider script URLs are constants in js/share-embeds.js, never
 * read from the page.
 *
 * js/siteblog-editor.js carries a JavaScript twin of sb_share_parse(); tests/share_cases.json is
 * the shared accept/reject table both are tested against (tests/share_test.php, tests/share_test.js).
 */
declare(strict_types=1);

if (!function_exists('sb_share_parse')) {

/** Display names (also the fallback-link wording). */
function sb_share_provider_label(string $provider): string
{
    return [
        'youtube' => 'YouTube', 'vimeo' => 'Vimeo', 'x' => 'X', 'facebook' => 'Facebook',
        'instagram' => 'Instagram', 'tiktok' => 'TikTok',
    ][$provider] ?? '';
}

/** Marker provider names accepted on read (aliases fold to the canonical name). */
function sb_share_provider_name(string $p): string
{
    $p = strtolower(trim($p));
    return ['yt' => 'youtube', 'twitter' => 'x'][$p] ?? $p;
}

/** Exact host -> provider. No suffix matching: "evil-youtube.com", "youtube.com.evil.io" never match. */
function sb_share_hosts(): array
{
    return [
        'youtube.com' => 'youtube', 'www.youtube.com' => 'youtube', 'm.youtube.com' => 'youtube',
        'music.youtube.com' => 'youtube', 'youtu.be' => 'youtube',
        'youtube-nocookie.com' => 'youtube', 'www.youtube-nocookie.com' => 'youtube',
        'vimeo.com' => 'vimeo', 'www.vimeo.com' => 'vimeo', 'player.vimeo.com' => 'vimeo',
        'x.com' => 'x', 'www.x.com' => 'x', 'mobile.x.com' => 'x',
        'twitter.com' => 'x', 'www.twitter.com' => 'x', 'mobile.twitter.com' => 'x',
        'facebook.com' => 'facebook', 'www.facebook.com' => 'facebook', 'm.facebook.com' => 'facebook',
        'web.facebook.com' => 'facebook', 'fb.watch' => 'facebook',
        'instagram.com' => 'instagram', 'www.instagram.com' => 'instagram',
        'tiktok.com' => 'tiktok', 'www.tiktok.com' => 'tiktok', 'm.tiktok.com' => 'tiktok',
        'vm.tiktok.com' => 'tiktok', 'vt.tiktok.com' => 'tiktok',
    ];
}

function sb_share_fail(string $error, string $provider = ''): array
{
    return ['ok' => false, 'error' => $error, 'provider' => $provider];
}

/**
 * Parse one author-supplied URL. Returns
 *   ['ok'=>true, 'provider'=>…, 'ref'=>…, 'url'=>canonical public URL, 'kind'=>…]
 * or ['ok'=>false, 'error'=>'invalid'|'unsupported'|'short_link', 'provider'=>…].
 * Pure string work: never resolves or fetches.
 */
function sb_share_parse(string $url): array
{
    $url = trim($url);
    if ($url === '' || strlen($url) > 2048) return sb_share_fail('invalid');
    // Whitespace, controls, backslashes, quotes and angle brackets never belong in a share link.
    if (preg_match('/[\x00-\x20\x7f\\\\"\'<>`]/', $url)) return sb_share_fail('invalid');
    if (!preg_match('#^(https?)://([^/?\#]+)(/[^?\#]*)?(\?[^\#]*)?(\#.*)?$#i', $url, $m)) return sb_share_fail('invalid');
    $authority = strtolower($m[2]);
    // userinfo (a@b), ports, IP literals: refused outright.
    if (str_contains($authority, '@') || str_contains($authority, ':') || str_contains($authority, '[')) return sb_share_fail('invalid');
    $host = $authority;
    $path = $m[3] ?? '';
    if ($path === '') $path = '/';
    $query = [];
    if (($m[4] ?? '') !== '') parse_str(substr($m[4], 1), $query);
    $q = function (string $k) use ($query): string { return is_string($query[$k] ?? null) ? $query[$k] : ''; };

    $hosts = sb_share_hosts();
    if (!isset($hosts[$host])) return sb_share_fail('unsupported');
    $provider = $hosts[$host];
    $ok = function (string $ref) use ($provider): array {
        $r = sb_share_ref($provider, $ref);
        return $r ?? sb_share_fail('unsupported', $provider);
    };

    switch ($provider) {
        case 'youtube':
            $id = '[A-Za-z0-9_-]{11}';
            if ($host === 'youtu.be') {
                return preg_match("#^/($id)/?$#", $path, $p) ? $ok($p[1]) : sb_share_fail('unsupported', $provider);
            }
            if ($host === 'youtube-nocookie.com' || $host === 'www.youtube-nocookie.com') {
                return preg_match("#^/embed/($id)/?$#", $path, $p) ? $ok($p[1]) : sb_share_fail('unsupported', $provider);
            }
            if ($path === '/watch' || $path === '/watch/') {
                return preg_match("#^$id$#", $q('v')) ? $ok($q('v')) : sb_share_fail('unsupported', $provider);
            }
            if (preg_match("#^/shorts/($id)/?$#", $path, $p)) return $ok('shorts/' . $p[1]);
            if (preg_match("#^/(?:embed|live)/($id)/?$#", $path, $p)) return $ok($p[1]);
            return sb_share_fail('unsupported', $provider);

        case 'vimeo':
            if ($host === 'player.vimeo.com') {
                if (!preg_match('#^/video/(\d{6,12})/?$#', $path, $p)) return sb_share_fail('unsupported', $provider);
                $h = $q('h');
                return $ok($p[1] . ($h !== '' && preg_match('/^[0-9a-f]{8,20}$/', $h) ? '/' . $h : ''));
            }
            if (preg_match('#^/(\d{6,12})(?:/([0-9a-f]{8,20}))?/?$#', $path, $p)) return $ok($p[1] . (isset($p[2]) && $p[2] !== '' ? '/' . $p[2] : ''));
            return sb_share_fail('unsupported', $provider);

        case 'x':
            if (preg_match('#^/([A-Za-z0-9_]{1,15})/status(?:es)?/(\d{1,20})(?:/(?:photo|video)/[1-4])?/?$#', $path, $p)) return $ok($p[1] . '/' . $p[2]);
            if (preg_match('#^/i/web/status/(\d{1,20})/?$#', $path, $p)) return $ok('i/' . $p[1]);
            return sb_share_fail('unsupported', $provider);

        case 'facebook':
            if ($host === 'fb.watch') {
                // fb.watch is a short link only a fetch can resolve: refused like the others.
                return sb_share_fail('short_link', $provider);
            }
            $fid = '(?:pfbid[A-Za-z0-9]{10,80}|\d{5,25})';
            if (preg_match('#^/share/(?:p|v|r)/[A-Za-z0-9_-]{4,40}/?$#', $path)) return sb_share_fail('short_link', $provider);
            if (preg_match('#^/groups/([A-Za-z0-9.-]{1,80})/posts/(\d{5,25})/?$#', $path, $p)) return $ok('gpost/' . $p[1] . '/' . $p[2]);
            if (preg_match("#^/([A-Za-z0-9.-]{1,80})/posts/($fid)/?$#", $path, $p)) return $ok('post/' . $p[1] . '/' . $p[2]);
            if (preg_match('#^/[A-Za-z0-9.-]{1,80}/videos/(?:[A-Za-z0-9-]{1,120}/)?(\d{5,25})/?$#', $path, $p)) return $ok('video/' . $p[1]);
            if ($path === '/watch' || $path === '/watch/' || $path === '/video.php') {
                return preg_match('/^\d{5,25}$/', $q('v')) ? $ok('video/' . $q('v')) : sb_share_fail('unsupported', $provider);
            }
            if (preg_match('#^/reel/(\d{5,25})/?$#', $path, $p)) return $ok('reel/' . $p[1]);
            if ($path === '/permalink.php' || $path === '/story.php') {
                $s = $q('story_fbid'); $i = $q('id');
                return preg_match("/^$fid$/", $s) && preg_match('/^\d{3,25}$/', $i) ? $ok('permalink/' . $s . '/' . $i) : sb_share_fail('unsupported', $provider);
            }
            return sb_share_fail('unsupported', $provider);

        case 'instagram':
            if (preg_match('#^/(?:[A-Za-z0-9._]{1,30}/)?(p|reels?|tv)/([A-Za-z0-9_-]{5,40})/?$#', $path, $p)) {
                return $ok(($p[1] === 'reels' ? 'reel' : $p[1]) . '/' . $p[2]);
            }
            return sb_share_fail('unsupported', $provider);

        case 'tiktok':
            if ($host === 'vm.tiktok.com' || $host === 'vt.tiktok.com' || preg_match('#^/t/[A-Za-z0-9]+/?$#', $path)) {
                return sb_share_fail('short_link', $provider);
            }
            if (preg_match('#^/@([A-Za-z0-9_.]{1,24})/video/(\d{8,25})/?$#', $path, $p)) return $ok($p[1] . '/' . $p[2]);
            return sb_share_fail('unsupported', $provider);
    }
    return sb_share_fail('unsupported');
}

/**
 * Validate a stored ref (anchored, per provider) and describe it. null = not a ref we render.
 * Returns ['ok'=>true,'provider','ref','url' (canonical public URL),'kind', plus provider fields].
 */
function sb_share_ref(string $provider, string $ref): ?array
{
    $provider = sb_share_provider_name($provider);
    $r = ['ok' => true, 'provider' => $provider, 'ref' => $ref];
    switch ($provider) {
        case 'youtube':
            if (!preg_match('#^(shorts/)?([A-Za-z0-9_-]{11})$#', $ref, $m)) return null;
            return $r + ['id' => $m[2], 'kind' => $m[1] !== '' ? 'short' : 'video',
                'url' => $m[1] !== '' ? 'https://www.youtube.com/shorts/' . $m[2] : 'https://www.youtube.com/watch?v=' . $m[2]];
        case 'vimeo':
            if (!preg_match('#^(\d{6,12})(?:/([0-9a-f]{8,20}))?$#', $ref, $m)) return null;
            $hash = $m[2] ?? '';
            return $r + ['id' => $m[1], 'hash' => $hash, 'kind' => 'video',
                'url' => 'https://vimeo.com/' . $m[1] . ($hash !== '' ? '/' . $hash : '')];
        case 'x':
            if (!preg_match('#^([A-Za-z0-9_]{1,15})/(\d{1,20})$#', $ref, $m)) return null;
            return $r + ['user' => $m[1], 'id' => $m[2], 'kind' => 'post',
                'url' => 'https://x.com/' . $m[1] . '/status/' . $m[2],
                'embed_href' => 'https://twitter.com/' . $m[1] . '/status/' . $m[2]];
        case 'facebook':
            $fid = '(?:pfbid[A-Za-z0-9]{10,80}|\d{5,25})';
            if (preg_match("#^post/([A-Za-z0-9.-]{1,80})/($fid)$#", $ref, $m)) return $r + ['kind' => 'post', 'url' => 'https://www.facebook.com/' . $m[1] . '/posts/' . $m[2]];
            if (preg_match('#^gpost/([A-Za-z0-9.-]{1,80})/(\d{5,25})$#', $ref, $m)) return $r + ['kind' => 'post', 'url' => 'https://www.facebook.com/groups/' . $m[1] . '/posts/' . $m[2]];
            if (preg_match("#^permalink/($fid)/(\d{3,25})$#", $ref, $m)) return $r + ['kind' => 'post', 'url' => 'https://www.facebook.com/permalink.php?story_fbid=' . $m[1] . '&id=' . $m[2]];
            if (preg_match('#^video/(\d{5,25})$#', $ref, $m)) return $r + ['kind' => 'video', 'url' => 'https://www.facebook.com/watch/?v=' . $m[1]];
            if (preg_match('#^reel/(\d{5,25})$#', $ref, $m)) return $r + ['kind' => 'reel', 'url' => 'https://www.facebook.com/reel/' . $m[1]];
            if (preg_match('#^fbwatch/([A-Za-z0-9_-]{5,20})$#', $ref, $m)) return $r + ['kind' => 'video', 'url' => 'https://fb.watch/' . $m[1] . '/'];
            return null;
        case 'instagram':
            if (!preg_match('#^(p|reel|tv)/([A-Za-z0-9_-]{5,40})$#', $ref, $m)) return null;
            return $r + ['kind' => $m[1], 'url' => 'https://www.instagram.com/' . $m[1] . '/' . $m[2] . '/'];
        case 'tiktok':
            if (!preg_match('#^([A-Za-z0-9_.]{1,24})/(\d{8,25})$#', $ref, $m)) return null;
            return $r + ['user' => $m[1], 'id' => $m[2], 'kind' => 'video',
                'url' => 'https://www.tiktok.com/@' . $m[1] . '/video/' . $m[2]];
    }
    return null;
}

/**
 * A stored ref, tolerating the forms the original original markers allowed for youtube/vimeo
 * (schemeless "youtu.be/ID", "watch?v=ID", "vimeo.com/ID") by re-parsing them strictly.
 */
function sb_share_ref_lenient(string $provider, string $ref): ?array
{
    $provider = sb_share_provider_name($provider);
    $d = sb_share_ref($provider, $ref);
    if ($d !== null || !in_array($provider, ['youtube', 'vimeo'], true)) return $d;
    $html = html_entity_decode($ref, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $try = $provider === 'youtube' && preg_match('#^(watch\?|shorts/|embed/|live/)#', $html)
        ? 'https://www.youtube.com/' . $html : 'https://' . $html;
    $p = sb_share_parse($try);
    return !empty($p['ok']) && $p['provider'] === $provider ? $p : null;
}

/** The marker text for a parsed URL (placement optional, closed vocabulary). */
function sb_share_marker(array $parsed, string $placement = ''): string
{
    if (empty($parsed['ok'])) return '';
    $pl = strtolower(trim($placement));
    $pl = in_array($pl, ['full', 'wide', 'left', 'right'], true) && $pl !== 'full' ? ':' . $pl : '';
    return '{{media:' . $parsed['provider'] . ':' . $parsed['ref'] . $pl . '}}';
}

function sb_share_h(string $s): string { return htmlspecialchars($s, ENT_QUOTES | ENT_HTML5, 'UTF-8'); }

/** The plain fallback link every embed carries (works with scripts blocked, in RSS, in email). */
function sb_share_link_label(array $d): string
{
    $label = sb_share_provider_label($d['provider']);
    switch ($d['provider']) {
        case 'youtube': case 'vimeo': return 'Watch on ' . $label;
        case 'x':       return ($d['user'] ?? '') !== '' && $d['user'] !== 'i' ? 'View @' . $d['user'] . '’s post on X' : 'View the post on X';
        case 'tiktok':  return 'Watch @' . ($d['user'] ?? '') . ' on TikTok';
        case 'instagram': return 'View on Instagram';
        case 'facebook': return $d['kind'] === 'post' ? 'View the post on Facebook' : 'Watch on Facebook';
    }
    return 'Open link';
}

function sb_share_fallback(array $d): string
{
    return '<p class="sb-media-src"><a href="' . sb_share_h($d['url']) . '" target="_blank" rel="noopener nofollow">'
        . sb_share_h(sb_share_link_label($d)) . '</a></p>';
}

/* iframe permissions: as tight as each provider still works with. allow-same-origin is needed by every
   one of these players (their own cookies/storage); it applies to THEIR origin, never ours. */
if (!defined('SB_SHARE_SANDBOX')) define('SB_SHARE_SANDBOX', 'allow-scripts allow-same-origin allow-presentation allow-popups allow-popups-to-escape-sandbox');

/**
 * Render one embed, wrapper included. $d is a validated ref (sb_share_ref / sb_share_ref_lenient).
 * The wrapper carries data-sb-embed="<provider>" for js/share-embeds.js (which only ever maps
 * known provider names to its own constant script URLs).
 */
function sb_share_render(array $d, string $placement): string
{
    $pl = in_array($placement, ['full', 'wide', 'left', 'right'], true) ? $placement : 'full';
    $prov = $d['provider'];
    $url = sb_share_h($d['url']);
    $inner = '';
    switch ($prov) {
        case 'youtube':
            /* the original facade: a thumbnail link to YouTube; js/share-embeds.js swaps in the youtube-nocookie
               iframe on click (no third-party player or cookies until the reader asks). Blocked scripts:
               the thumbnail is a plain link to the video. */
            $e = sb_share_h($d['id']);
            $inner = '<div class="sb-yt' . ($d['kind'] === 'short' ? ' sb-yt-short' : '') . '" data-yt="' . $e . '">'
                . '<a class="sb-yt-link" data-inline-player="sb-facade" href="' . $url . '" target="_blank" rel="noopener nofollow" aria-label="Play video (YouTube)">'
                . '<img class="sb-yt-thumb" src="https://i.ytimg.com/vi/' . $e . '/hqdefault.jpg" alt="" loading="lazy" decoding="async">'
                . '<span class="sb-yt-play" aria-hidden="true"></span></a></div>';
            break;
        case 'vimeo':
            $src = 'https://player.vimeo.com/video/' . $d['id'] . '?dnt=1' . ($d['hash'] !== '' ? '&h=' . $d['hash'] : '');
            $inner = '<div class="sb-embed"><iframe src="' . sb_share_h($src) . '" title="Vimeo video" loading="lazy"'
                . ' allow="autoplay; fullscreen; picture-in-picture" allowfullscreen'
                . ' sandbox="' . SB_SHARE_SANDBOX . '" referrerpolicy="strict-origin-when-cross-origin"></iframe></div>';
            break;
        case 'facebook':
            // Legacy stored fb.watch markers: no iframe (the short link can't be embedded) -> the plain fallback link only.
            if (str_starts_with($d['ref'], 'fbwatch/')) { $inner = ''; break; }
            $isPost = $d['kind'] === 'post';
            $isReel = $d['kind'] === 'reel';
            $src = 'https://www.facebook.com/plugins/' . ($isPost ? 'post' : 'video') . '.php?href=' . rawurlencode($d['url'])
                . ($isPost ? '&show_text=true&width=500' : '&show_text=false&width=' . ($isReel ? '267' : '560') . '&t=0');
            $inner = '<div class="sb-fb sb-fb-' . ($isPost ? 'post' : ($isReel ? 'reel' : 'video')) . '"><iframe src="' . sb_share_h($src) . '"'
                . ' title="Facebook ' . ($isPost ? 'post' : 'video') . '" loading="lazy" scrolling="no"'
                . ' allow="autoplay; clipboard-write; encrypted-media; picture-in-picture; web-share" allowfullscreen'
                . ' sandbox="' . SB_SHARE_SANDBOX . '" referrerpolicy="strict-origin-when-cross-origin"></iframe></div>';
            break;
        case 'x':
            $inner = '<blockquote class="twitter-tweet sb-social" data-dnt="true"><a href="' . sb_share_h($d['embed_href']) . '">'
                . sb_share_h(sb_share_link_label($d)) . '</a></blockquote>';
            break;
        case 'instagram':
            $inner = '<blockquote class="instagram-media sb-social" data-instgrm-permalink="' . $url . '" data-instgrm-version="14">'
                . '<a href="' . $url . '" target="_blank" rel="noopener nofollow">View this post on Instagram</a></blockquote>';
            break;
        case 'tiktok':
            /* TikTok's own iframe player (vertical 9:16): no third-party script is loaded for it. */
            $src = 'https://www.tiktok.com/player/v1/' . $d['id'];
            $inner = '<div class="sb-tt"><iframe src="' . sb_share_h($src) . '" title="TikTok video" loading="lazy"'
                . ' allow="fullscreen; encrypted-media; picture-in-picture" allowfullscreen'
                . ' sandbox="' . SB_SHARE_SANDBOX . '" referrerpolicy="strict-origin-when-cross-origin"></iframe></div>';
            break;
        default:
            return '';
    }
    return '<div class="sb-media sb-media-' . $pl . ' sb-media-' . $prov . '" data-sb-embed="' . $prov . '">'
        . $inner . sb_share_fallback($d) . '</div>';
}

/**
 * fix: dragging a video from YouTube into the editor drops its THUMBNAIL picture
 * (https://i.ytimg.com/vi/<id>/hq720.jpg?…), not its link. The video id of such an address, or ''.
 * Strict: exact host (i.ytimg.com, img.youtube.com), https/http only, no userinfo or port,
 * path exactly /vi/<id>/<file> or /vi_webp/<id>/<file>, id [A-Za-z0-9_-]{11}. JS twin: SBShare.ytThumb.
 */
function sb_share_yt_thumb_id(string $src): string
{
    $src = trim($src);
    if ($src === '' || strlen($src) > 2048 || preg_match('/[\x00-\x20\x7f\\\\"\'<>`]/', $src)) return '';
    return preg_match('#^https?://(?:i\.ytimg\.com|img\.youtube\.com)/vi(?:_webp)?/([A-Za-z0-9_-]{11})/[A-Za-z0-9_-]{1,64}\.(?:jpe?g|webp|png)(?:\?[^\#]*)?$#i', $src, $m)
        ? $m[1] : '';
}

/** The <img> a top-level element stands for when it is only a YouTube thumbnail (alone, or alone in a link). */
function sb_share_thumb_img(DOMElement $el): ?DOMElement
{
    if (strtolower($el->nodeName) === 'img') return $el;
    $only = null;
    foreach ($el->childNodes as $c) {
        if ($c instanceof DOMText) { if (trim(str_replace("\u{00A0}", ' ', $c->nodeValue ?? '')) !== '') return null; continue; }
        if ($c instanceof DOMComment) continue;
        if (!$c instanceof DOMElement) return null;
        $tag = strtolower($c->nodeName);
        if ($tag === 'br') continue;
        if ($only !== null) return null;
        if ($tag === 'img') { $only = $c; continue; }
        if ($tag === 'a') { $inner = sb_share_thumb_img($c); if ($inner === null || $inner === $c) return null; $only = $inner; continue; }
        return null;
    }
    return $only;
}

/** True when a <p>/<figure> holds nothing but one URL (bare text, or a link whose text is its own href). */
function sb_share_bare_url(DOMElement $el): string
{
    $url = '';
    foreach ($el->childNodes as $c) {
        if ($c instanceof DOMText || $c instanceof DOMCdataSection) {
            $t = trim(str_replace("\u{00A0}", ' ', $c->nodeValue ?? ''));
            if ($t === '') continue;
            if ($url !== '') return '';
            $url = $t;
        } elseif ($c instanceof DOMElement) {
            $tag = strtolower($c->nodeName);
            if ($tag === 'br') continue;
            if ($tag !== 'a' || $url !== '') return '';
            foreach ($c->childNodes as $cc) if (!$cc instanceof DOMText) return '';
            $href = trim($c->getAttribute('href'));
            $text = trim(str_replace("\u{00A0}", ' ', $c->textContent ?? ''));
            // A link with its own words ("watch this") is a normal link; only a URL-as-text link embeds.
            if ($href === '' || rtrim($text, '/') !== rtrim($href, '/')) return '';
            $url = $href;
        } elseif (!$c instanceof DOMComment) {
            return '';
        }
    }
    return $url;
}

/**
 * Render-time rule: a supported URL that is alone in its own TOP-LEVEL paragraph becomes its marker
 * paragraph; a URL inside a sentence, a list item or a quote stays a normal link. Runs on sanitised
 * HTML (sb_render_body_html / the legacy branch), so old and imported posts resolve the same way.
 */
function sb_share_autoembed(string $html): string
{
    // Cheap gate: no supported host anywhere -> nothing to do (most posts).
    if (!preg_match('#https?://(?:[a-z0-9-]+\.)?(?:youtube\.com|youtu\.be|youtube-nocookie\.com|vimeo\.com|x\.com|twitter\.com|facebook\.com|fb\.watch|instagram\.com|tiktok\.com|ytimg\.com)/#i', $html)) return $html;
    static $memo = [];
    $key = md5($html);
    if (isset($memo[$key])) return $memo[$key];

    $dom = new DOMDocument();
    $prev = libxml_use_internal_errors(true);
    $dom->loadHTML('<?xml encoding="UTF-8"><div id="sb-share-root">' . $html . '</div>',
        LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
    libxml_clear_errors();
    libxml_use_internal_errors($prev);
    $root = (new DOMXPath($dom))->query('//*[@id="sb-share-root"]')->item(0);
    if (!$root instanceof DOMElement) return $memo[$key] = $html;

    $changed = false;
    foreach (iterator_to_array($root->childNodes) as $el) {
        if (!$el instanceof DOMElement || !in_array(strtolower($el->nodeName), ['p', 'figure', 'img'], true)) continue;
        /* fix: a YouTube thumbnail picture standing alone (top level, or alone in its <p>/<figure>,
           with or without a link around it) is the video the author dragged in: render the player. */
        $img = sb_share_thumb_img($el);
        $tid = $img ? sb_share_yt_thumb_id($img->getAttribute('src')) : '';
        if ($tid !== '') {
            $al = strtolower($img->getAttribute('data-align'));
            $np = $dom->createElement('p');
            $np->appendChild($dom->createTextNode(sb_share_marker(sb_share_ref('youtube', $tid) ?? [], in_array($al, ['left', 'right'], true) ? $al : '')));
            $root->replaceChild($np, $el);
            $changed = true;
            continue;
        }
        if (strtolower($el->nodeName) === 'img') continue;
        $url = sb_share_bare_url($el);
        if ($url === '') continue;
        $p = sb_share_parse($url);
        if (empty($p['ok'])) continue;
        $np = $dom->createElement('p');
        $np->appendChild($dom->createTextNode(sb_share_marker($p)));
        $root->replaceChild($np, $el);
        $changed = true;
    }
    if (!$changed) return $memo[$key] = $html;
    $out = '';
    foreach ($root->childNodes as $child) $out .= $dom->saveHTML($child);
    return $memo[$key] = trim($out);
}

/** A marker alone in its own paragraph (the stored form), so the whole <p> can be replaced. */
function sb_share_marker_para_regex(): string
{
    $re = sb_media_marker_regex();
    $inner = substr($re, 1, strrpos($re, '/') - 1);
    return '#<p(?:\s[^>]*)?>\s*' . str_replace('#', '\#', $inner) . '\s*(?:<br\s*/?>\s*)*</p>#i';
}

/** Feed / email form: each marker becomes one plain linked line. Never a script or an iframe. */
function sb_share_feed_html(string $html): string
{
    $re = sb_media_marker_regex();
    $line = function (array $m): string {
        $d = sb_share_ref_lenient($m[1], $m[2]);
        if ($d === null) return '';
        return '<a href="' . sb_share_h($d['url']) . '">' . sb_share_h(sb_share_provider_label($d['provider']) . ': ' . $d['url']) . '</a>';
    };
    // A marker alone in its paragraph -> that paragraph becomes the linked line (no nested <p>).
    $html = (string) preg_replace_callback(sb_share_marker_para_regex(), function (array $m) use ($line) {
        $a = $line($m);
        return $a === '' ? '' : '<p>' . $a . '</p>';
    }, $html);
    return (string) preg_replace_callback($re, $line, $html);
}

/** Text form (excerpts, descriptions): "YouTube: https://…". */
function sb_share_plain_text(string $text): string
{
    return (string) preg_replace_callback(sb_media_marker_regex(), function (array $m) {
        $d = sb_share_ref_lenient($m[1], $m[2]);
        return $d === null ? '' : sb_share_provider_label($d['provider']) . ': ' . $d['url'];
    }, $text);
}

/** The deferred loader, once per call site, only when the HTML holds an embed that needs it. */
function sb_share_loader_tag(string $html): string
{
    if (!str_contains($html, 'data-sb-embed="')) return '';
    if (!preg_match('/data-sb-embed="(youtube|x|instagram)"/', $html)) return '';
    $rel = '/admin/modules/BlogManager/js/share-embeds.js';
    $f = dirname(__DIR__) . '/js/share-embeds.js';
    $src = function_exists('sc_asset') ? (string) sc_asset($rel) : $rel . '?v=' . (is_file($f) ? (int) filemtime($f) : 1);
    return '<script src="' . sb_share_h($src) . '" defer></script>';
}

}
