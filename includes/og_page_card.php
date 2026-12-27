<?php
/**
 * Per-page share card — "Generate share card" in Page Manager.
 *
 * A 1200x630 picture drawn from ONE page's title (and short description) in the site's own look: the same logo,
 * luminance-picked light/dark background, accent bar and system font as the site-wide automatic card of
 * (includes/og_card.php, whose drawing helpers this file reuses). Pure PHP GD, no network, no paid API.
 *
 * Stored as ONE flat file  admin/data/site-assets/share-<slug>.png  — the only place under admin/data the web
 * server may serve (.htaccess allows flat image files there; robots.txt allows the folder for crawlers).
 * The page head (page.php) uses it ONLY when the page has no share picture of its own. A picture set by hand
 * (the page's og_image / hero_image / featured_image / image, a ?product= or ?ep= share link) ALWAYS wins.
 * Nothing is generated on a visit: the card exists only after someone presses the button.
 *
 * @file    /includes/og_page_card.php
 * @version 2026.12.17.page-card
 */

if (!function_exists('lm_page_card_make')) {

    // The four drawing helpers are this file's own copies (not from og_card.php, , which most sites do not have and whose
    // presence alone switches on the automatic site share card).
    /** First TrueType font that exists on this server (bold sans preferred), or null. */
    function lm_page_card_draw_font(): ?string {
        foreach ([
            '/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf',
            '/usr/share/fonts/truetype/liberation/LiberationSans-Bold.ttf',
            '/usr/share/fonts/truetype/noto/NotoSans-Bold.ttf',
            '/usr/share/fonts/truetype/freefont/FreeSansBold.ttf',
            '/usr/share/fonts/dejavu/DejaVuSans-Bold.ttf',
            '/usr/share/fonts/TTF/DejaVuSans-Bold.ttf',
            '/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf',
        ] as $f) {
            if (@is_file($f) && @is_readable($f)) return $f;
        }
        return null;
    }

    /** Same-site logo file inside SITE_ROOT (png/jpg/gif/webp), or null. */
    function lm_page_card_draw_logo(string $logoPath, string $root): ?string {
        $logoPath = trim($logoPath);
        if ($logoPath === '' || preg_match('~^[a-z]+://~i', $logoPath) || strpos($logoPath, "\0") !== false) return null;
        $real = @realpath($root . '/' . ltrim($logoPath, '/'));
        if ($real === false || strpos($real, $root . '/') !== 0 || !is_file($real)) return null;
        if (stripos(substr($real, strlen($root)), '/admin/') === 0) return null;
        $sz = @filesize($real);
        if ($sz === false || $sz <= 0 || $sz > 15 * 1024 * 1024) return null;
        $info = @getimagesize($real);
        if (!$info || !in_array($info[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_GIF, IMAGETYPE_WEBP], true)) return null;
        if ($info[0] * $info[1] > 40000000) return null;
        return $real;
    }

    /** Wrap $text to at most $maxLines lines of at most $width px at $size, shrinking the size until it fits. */
    function lm_page_card_draw_wrap(string $text, string $font, int $size, int $minSize, int $width, int $maxLines): array {
        for ($s = $size; $s >= $minSize; $s -= 2) {
            $lines = []; $cur = '';
            foreach (preg_split('/\s+/u', trim($text)) ?: [] as $w) {
                $try = $cur === '' ? $w : $cur . ' ' . $w;
                $b = @imagettfbbox($s, 0, $font, $try);
                if ($b !== false && ($b[2] - $b[0]) <= $width) { $cur = $try; continue; }
                if ($cur !== '') $lines[] = $cur;
                $cur = $w;
            }
            if ($cur !== '') $lines[] = $cur;
            $ok = count($lines) <= $maxLines;
            foreach ($lines as $l) {
                $b = @imagettfbbox($s, 0, $font, $l);
                if ($b === false || ($b[2] - $b[0]) > $width) { $ok = false; break; }
            }
            if ($ok) return [$s, $lines];
        }
        // still too long: cut the last allowed line with an ellipsis at the smallest size
        $lines = array_slice($lines ?? [], 0, $maxLines);
        if ($lines) {
            $i = count($lines) - 1;
            $l = $lines[$i];
            while ($l !== '' && ($b = @imagettfbbox($minSize, 0, $font, $l . '…')) !== false && ($b[2] - $b[0]) > $width) {
                $l = mb_substr($l, 0, -1);
            }
            $lines[$i] = rtrim($l) . '…';
        }
        return [$minSize, $lines];
    }

    /** Draw $lines centred on x=600 starting at $top; returns the y below the block. */
    function lm_page_card_draw_text($img, array $lines, string $font, int $size, int $color, int $top, float $lead): int {
        $y = $top;
        foreach ($lines as $l) {
            $b = @imagettfbbox($size, 0, $font, $l);
            if ($b === false) continue;
            $w = $b[2] - $b[0];
            @imagettftext($img, $size, 0, (int)round(600 - $w / 2 - $b[0]), (int)round($y + $size), $color, $font, $l);
            $y += (int)round($size * $lead);
        }
        return $y;
    }

    /** A slug the Page Manager can hold: lower-case letters, digits, - and _ (also what the .htaccess rule serves). */
    function lm_page_card_slug_ok(string $slug): bool {
        return preg_match('/\A[a-z0-9][a-z0-9_-]{0,80}\z/', $slug) === 1;
    }

    function lm_page_card_file(string $slug): string {
        return rtrim((string)SITE_ROOT, '/') . '/admin/data/site-assets/share-' . $slug . '.png';
    }

    /**
     * The page's generated card as a site-relative URL (with a cache-busting ?v=), or '' when there is none or the
     * public cannot fetch site-assets here (never advertise a 403).
     */
    function lm_page_card_url(string $slug): string {
        if (!defined('SITE_ROOT') || !lm_page_card_slug_ok($slug)) return '';
        $f = lm_page_card_file($slug);
        if (!is_file($f)) return '';
        if (function_exists('seo_site_assets_public') && !seo_site_assets_public()) return '';
        return '/admin/data/site-assets/share-' . $slug . '.png?v=' . (int)@filemtime($f);
    }

    /** Plain one-line text from page title / description (tags and entities removed). */
    function lm_page_card_text(string $s, int $max): string {
        $s = html_entity_decode(strip_tags($s), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $s = trim((string)preg_replace('/\s+/u', ' ', $s));
        if (function_exists('mb_strlen') && mb_strlen($s) > $max) $s = rtrim(mb_substr($s, 0, $max - 1)) . '…';
        return $s;
    }

    /**
     * Draw the card for $slug and store it. $site = ['name'=>, 'logo'=>relative path, 'accent'=>'#rrggbb', 'host'=>].
     * Returns ['ok'=>bool, 'error'=>string, 'url'=>string].
     */
    function lm_page_card_make(string $slug, string $title, string $desc, array $site): array {
        try {
            if (!defined('SITE_ROOT') || !lm_page_card_slug_ok($slug)) return ['ok' => false, 'error' => 'That page name cannot have a share card.'];
            if (!function_exists('imagecreatetruecolor') || !function_exists('imagettftext')) {
                return ['ok' => false, 'error' => 'This server cannot draw pictures (the PHP GD library with text support is missing).'];
            }
            $root = @realpath(SITE_ROOT);
            if ($root === false) return ['ok' => false, 'error' => 'Site folder not found.'];
            $title = lm_page_card_text($title, 120);
            $desc  = lm_page_card_text($desc, 150);
            if ($title === '') return ['ok' => false, 'error' => 'The page has no title yet. Give it a title first.'];
            $font = lm_page_card_draw_font();
            if ($font === null) return ['ok' => false, 'error' => 'No usable font on this server.'];
            $dir = $root . '/admin/data/site-assets';
            if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) return ['ok' => false, 'error' => 'The site-assets folder could not be created.'];
            if (!is_writable($dir)) return ['ok' => false, 'error' => 'The site-assets folder is not writable.'];

            $name   = lm_page_card_text((string)($site['name'] ?? ''), 60);
            $accent = (string)($site['accent'] ?? '');
            $accent = preg_match('/\A#[0-9a-fA-F]{6}\z/', $accent) ? $accent : '';
            $host   = strtolower((string)preg_replace('~^www\.~i', '', (string)($site['host'] ?? '')));

            // the logo, if the site has one (same rules as the site card: same-site, not under /admin/, real image)
            $logo = lm_page_card_draw_logo((string)($site['logo'] ?? ''), $root);
            $src = null; $sw = $sh = 0;
            if ($logo !== null) {
                $t = @getimagesize($logo)[2] ?? 0;
                $src = $t === IMAGETYPE_PNG ? @imagecreatefrompng($logo)
                     : ($t === IMAGETYPE_JPEG ? @imagecreatefromjpeg($logo)
                     : ($t === IMAGETYPE_GIF ? @imagecreatefromgif($logo)
                     : (function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($logo) : false)));
                if (!$src) $src = null; else { $sw = imagesx($src); $sh = imagesy($src); }
            }

            // dark logo (or none) -> light card; light logo -> dark card (mean luminance of its visible pixels)
            $dark = true;
            if ($src !== null) {
                $sum = 0.0; $n = 0;
                $step = max(1, (int)floor(max($sw, $sh) / 60));
                for ($yy = 0; $yy < $sh; $yy += $step) for ($xx = 0; $xx < $sw; $xx += $step) {
                    $c = imagecolorat($src, $xx, $yy);
                    if ((($c >> 24) & 0x7F) > 100) continue;
                    $sum += 0.299 * (($c >> 16) & 255) + 0.587 * (($c >> 8) & 255) + 0.114 * ($c & 255); $n++;
                }
                $dark = !($n > 0 && ($sum / $n) < 110);
            }
            $bgRGB  = $dark ? [18, 18, 22]    : [244, 243, 240];
            $fgRGB  = $dark ? [255, 255, 255] : [20, 20, 24];
            $mutRGB = $dark ? [190, 190, 198] : [85, 85, 92];
            $accRGB = $accent !== '' ? [hexdec(substr($accent, 1, 2)), hexdec(substr($accent, 3, 2)), hexdec(substr($accent, 5, 2))]
                                     : ($dark ? [255, 255, 255] : [20, 20, 24]);

            $img = imagecreatetruecolor(1200, 630);
            if (!$img) return ['ok' => false, 'error' => 'Could not start the picture.'];
            $bg  = imagecolorallocate($img, ...$bgRGB);
            $fg  = imagecolorallocate($img, ...$fgRGB);
            $mut = imagecolorallocate($img, ...$mutRGB);
            $acc = imagecolorallocate($img, ...$accRGB);
            imagefilledrectangle($img, 0, 0, 1199, 629, $bg);
            imagefilledrectangle($img, 0, 0, 1199, 14, $acc);

            // small logo on top (the page title is the headline here), title, description, site name + host at the foot
            $logoH = 0; $nw = 0;
            if ($src !== null) {
                $r = min(420 / $sw, 96 / $sh);
                $nw = max(1, (int)round($sw * $r)); $logoH = max(1, (int)round($sh * $r));
            }
            [$tSize, $tLines] = lm_page_card_draw_wrap($title, $font, 88, 40, 1040, 3);
            $dLines = []; $dSize = 0;
            if ($desc !== '') [$dSize, $dLines] = lm_page_card_draw_wrap($desc, $font, 30, 22, 1000, 2);
            $tH = (int)round(count($tLines) * $tSize * 1.2);
            $dH = $dLines ? (int)round(count($dLines) * $dSize * 1.4) : 0;
            $gap1 = $logoH ? 40 : 0;
            $gap2 = $dH ? 34 : 0;
            $total = $logoH + $gap1 + $tH + $gap2 + $dH;
            $y = (int)max(40, round(300 - $total / 2));
            if ($src !== null) {
                imagealphablending($img, true);
                imagecopyresampled($img, $src, (int)round(600 - $nw / 2), $y, 0, 0, $nw, $logoH, $sw, $sh);
                $y += $logoH + $gap1;
            }
            $y = lm_page_card_draw_text($img, $tLines, $font, $tSize, $fg, $y, 1.2) + $gap2;
            if ($dLines) lm_page_card_draw_text($img, $dLines, $font, $dSize, $mut, $y, 1.4);
            $footParts = array_values(array_filter([$name, ($host !== '' && strcasecmp($name, $host) !== 0) ? $host : ''], 'strlen'));
            $foot = implode('  ·  ', $footParts);
            if ($foot !== '') lm_page_card_draw_text($img, [$foot], $font, 24, $mut, 570, 1.0);

            $tmp = $dir . '/.share-' . bin2hex(random_bytes(4)) . '.tmp';
            $ok = @imagepng($img, $tmp, 9);
            if ($src) imagedestroy($src);
            imagedestroy($img);
            $final = lm_page_card_file($slug);
            if (!$ok || !@rename($tmp, $final)) { @unlink($tmp); return ['ok' => false, 'error' => 'The picture could not be saved.']; }
            @chmod($final, 0644);
            $u = lm_page_card_url($slug);
            return ['ok' => true, 'error' => '', 'url' => $u !== '' ? $u : ('/admin/data/site-assets/share-' . $slug . '.png?v=' . time()), 'public' => $u !== ''];
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => 'The card could not be made.'];
        }
    }
}
