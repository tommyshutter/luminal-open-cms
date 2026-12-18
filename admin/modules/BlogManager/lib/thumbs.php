<?php
/**
 * Luminal CMS — BlogManager 2.1: local card thumbnails for featured images
 * @file /admin/modules/BlogManager/lib/thumbs.php
 *
 * Developed for & licensed to Brightborn Group for Luminal CMS by Tim Morgan & Morphient AI
 *
 * When a post is saved with a featured image (chosen, or the first picture), a 640 px-wide thumbnail is made
 * under media/images/blog/thumbs/ (WebP when GD has it, else JPEG), so listing cards never hot-link a large remote
 * picture. A REMOTE featured image is first copied to the site by
 * the importer's own side-loader (sb_sideload_image: http/https only, every hop resolved once and pinned, private /
 * loopback / link-local / CGNAT addresses refused, size-capped, re-encoded through GD, never SVG); that local copy
 * (featured_local) also serves the post page's hero and share image. Fails soft: no thumbnail = the card uses the
 * original address. Fields on the post: featured_thumb, featured_local, featured_thumb_src (what they were made
 * from: a save with the same featured image does not fetch again).
 */
declare(strict_types=1);

const BM_THUMB_W = 640;

function bm_thumb_dir(): string { return dirname(sb_post_images_dir()) . '/thumbs'; }

/** The file behind a local /media/… address, inside the site's media folder only; '' otherwise. */
function bm_thumb_local_file(string $url): string
{
    if ($url === '' || $url[0] !== '/' || str_starts_with($url, '//')) return '';
    $path = rawurldecode((string) parse_url($url, PHP_URL_PATH));
    if (!str_starts_with($path, '/media/') || str_contains($path, '..')) return '';
    $root = realpath(sb_site_root() . '/media');
    $f = realpath(sb_site_root() . $path);
    return ($root && $f && str_starts_with($f, $root . '/') && is_file($f)) ? $f : '';
}

/** Resize a local picture to a ≤640 px-wide thumbnail named after its source. Web path, or '' (fail soft). */
function bm_thumb_from_file(string $file, string $key): string
{
    if (!extension_loaded('gd')) return '';
    $info = @getimagesize($file);
    $src = match ($info[2] ?? 0) {
        IMAGETYPE_JPEG => @imagecreatefromjpeg($file), IMAGETYPE_PNG => @imagecreatefrompng($file), IMAGETYPE_GIF => @imagecreatefromgif($file),
        IMAGETYPE_WEBP => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($file) : false, default => false,
    };
    if (!$src) return '';
    [$w, $h] = [imagesx($src), imagesy($src)];
    if ($w < 1 || $h < 1 || $w * $h > 50000000) { imagedestroy($src); return ''; }
    $tw = min(BM_THUMB_W, $w); $th = max(1, (int) round($h * $tw / $w));
    $dst = imagecreatetruecolor($tw, $th);
    $webp = function_exists('imagewebp');
    if ($webp) { imagealphablending($dst, false); imagesavealpha($dst, true); imagefill($dst, 0, 0, imagecolorallocatealpha($dst, 0, 0, 0, 127)); }
    else imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255));
    imagecopyresampled($dst, $src, 0, 0, 0, 0, $tw, $th, $w, $h);
    $dir = sb_ensure_dir(bm_thumb_dir());
    $out = $dir . '/thumb_' . substr(hash('sha256', $key), 0, 20) . ($webp ? '.webp' : '.jpg');
    $tmp = $out . '.tmp' . bin2hex(random_bytes(3));
    $ok = $webp ? @imagewebp($dst, $tmp, 82) : @imagejpeg($dst, $tmp, 82);
    imagedestroy($src); imagedestroy($dst);
    if (!$ok || !is_file($tmp) || !@rename($tmp, $out)) { @unlink($tmp); return ''; }
    @chmod($out, 0664);
    return sb_image_url($out);
}

/** Make the thumbnail (and, for a remote picture, the local copy). ['thumb' => …, 'local' => …]; '' parts on failure. */
function bm_thumb_make(string $src): array
{
    $out = ['thumb' => '', 'local' => '', 'error' => ''];
    $file = bm_thumb_local_file($src);
    if ($file === '' && preg_match('#^https?://#i', $src)) {
        if (!function_exists('bm_localize_one')) require_once __DIR__ . '/localize.php';
        $r = bm_localize_one($src);   // the same one-copy-per-address store as pictures copied into a body
        if (empty($r['ok'])) { $out['error'] = (string) ($r['error'] ?? 'fetch failed'); return $out; }
        $out['local'] = (string) $r['url'];
        $file = bm_thumb_local_file($out['local']);
    }
    if ($file === '') { if ($out['error'] === '') $out['error'] = 'not a local or http(s) picture'; return $out; }
    $out['thumb'] = bm_thumb_from_file($file, $src);
    if ($out['thumb'] === '') $out['error'] = 'could not make the thumbnail';
    return $out;
}

/** On save: (re)make the thumbnail when the featured image changed or its file went missing. */
function bm_thumb_apply(array $post, bool $retry = false): array
{
    $f = trim((string) ($post['featured_image'] ?? ''));
    if ($f === '') { unset($post['featured_thumb'], $post['featured_local'], $post['featured_thumb_src']); return $post; }
    $same = ($post['featured_thumb_src'] ?? null) === $f;
    $have = ($post['featured_thumb'] ?? '') !== '' && bm_thumb_local_file((string) $post['featured_thumb']) !== '';
    if ($same && ($have || !$retry)) return $post;   // made before (or tried and failed: the backfill retries)
    $r = bm_thumb_make($f);
    $post['featured_thumb_src'] = $f;
    if ($r['thumb'] !== '') $post['featured_thumb'] = $r['thumb']; else unset($post['featured_thumb']);
    if ($r['local'] !== '') $post['featured_local'] = $r['local']; else unset($post['featured_local']);
    return $post;
}

/** The picture a listing card shows: thumbnail → local copy → featured → first picture (unless removed). */
function bm_card_image(array $p): string
{
    foreach (['featured_thumb', 'featured_local', 'featured_image'] as $k) { $v = trim((string) ($p[$k] ?? '')); if ($v !== '') return $v; }
    return empty($p['featured_opt_out']) ? trim((string) ($p['first_image'] ?? '')) : '';
}

/** For the site operator, per site: thumbnails for posts with a featured image and none yet (dry run by default). */
function bm_thumbs_backfill(bool $apply = false): array
{
    $out = [];
    foreach (glob(sb_posts_dir() . '/*.json') ?: [] as $file) {
        if (basename($file) === 'index.json') continue;
        $p = json_decode((string) @file_get_contents($file), true);
        if (!is_array($p) || !isset($p['slug']) || trim((string) ($p['featured_image'] ?? '')) === '') continue;
        if (($p['featured_thumb'] ?? '') !== '' && bm_thumb_local_file((string) $p['featured_thumb']) !== '' && ($p['featured_thumb_src'] ?? '') === $p['featured_image']) continue;
        $row = ['slug' => (string) $p['slug'], 'image' => (string) $p['featured_image'], 'thumb' => ''];
        if ($apply) {
            $p = bm_thumb_apply($p, true);
            $row['thumb'] = (string) ($p['featured_thumb'] ?? '');
            sb_write_json($file, $p);
        }
        $out[] = $row;
    }
    if ($apply && $out) sb_rebuild_post_index();
    return $out;
}
