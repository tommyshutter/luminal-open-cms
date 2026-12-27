<?php
/**
 * Auto share card — a 1200x630 picture for sites that have no share image of their own.
 *
 * A site with no media/images/og/og-facebook-1200x630.* (and no wide logo) sent a small or blank
 * share card. header/document_head_assets.php now calls lm_og_auto_card() ONLY when no share image was found:
 * the site's logo (when it has one), its name and its description are drawn on a 1200x630 card.
 *
 *  - Pure PHP GD + a system TrueType font. No network, no paid API.
 *  - Cached as PUBLIC media/images/og/og-auto-1200x630.png (never under /admin/, which answers 403) with a
 *    sidecar og-auto-1200x630.json holding a hash of name + description + logo (path, size, mtime) + version.
 *    Made once; made again only when the hash changes (new site title, new logo).
 *  - Never throws, never warns: any failure (no GD, no FreeType, no usable font, unwritable folder) returns
 *    null and the caller keeps its old behaviour (the logo itself, or no image).
 *  - A page's own image, a designed card or any og file the site has always wins: this is only the last resort.
 *
 * @file    /includes/og_card.php
 * @version 2026.12.07.auto-card
 */

if (!function_exists('lm_og_auto_card')) {
    define('LM_OG_AUTO_VER', 1);
    define('LM_OG_AUTO_FILE', 'og-auto-1200x630.png');

    /** First TrueType font that exists on this server (bold sans preferred), or null. */
    function lm_og_auto_font(): ?string {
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
    function lm_og_auto_logo(string $logoPath, string $root): ?string {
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
    function lm_og_auto_wrap(string $text, string $font, int $size, int $minSize, int $width, int $maxLines): array {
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
    function lm_og_auto_text($img, array $lines, string $font, int $size, int $color, int $top, float $lead): int {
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

    /**
     * The URL of this site's auto share card, making it first if needed; null when it cannot be made.
     * $logoPath = site-settings logo_path (relative to the site root); $accent = optional '#rrggbb'.
     */
    function lm_og_auto_card(string $baseUrl, string $name, string $desc = '', string $logoPath = '', string $accent = ''): ?string {
        try {
            if (!defined('SITE_ROOT') || !function_exists('imagecreatetruecolor') || !function_exists('imagettftext')) return null;
            $root = @realpath(SITE_ROOT);
            if ($root === false) return null;
            $name = trim((string)preg_replace('/\s+/u', ' ', $name));
            $desc = trim((string)preg_replace('/\s+/u', ' ', $desc));
            if (function_exists('mb_substr') && mb_strlen($desc) > 140) $desc = rtrim(mb_substr($desc, 0, 137)) . '…';
            $logo = lm_og_auto_logo($logoPath, $root);
            if ($name === '' && $logo === null) return null;

            $accent = preg_match('/\A#[0-9a-fA-F]{6}\z/', $accent) ? $accent : '';
            $hash = substr(hash('sha256', implode('|', [
                LM_OG_AUTO_VER, $name, $desc, $accent,
                $logo !== null ? $logo . '|' . (int)@filesize($logo) . '|' . (int)@filemtime($logo) : '-',
            ])), 0, 16);
            $dir  = $root . '/media/images/og';
            $png  = $dir . '/' . LM_OG_AUTO_FILE;
            $meta = $dir . '/og-auto-1200x630.json';
            $url  = rtrim($baseUrl, '/') . '/media/images/og/' . LM_OG_AUTO_FILE;

            if (is_file($png) && is_file($meta)) {
                $m = json_decode((string)@file_get_contents($meta), true);
                if (is_array($m) && ($m['hash'] ?? '') === $hash) return $url;      // cached: made once
            }

            $font = lm_og_auto_font();
            if ($font === null) return null;
            if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) return null;
            if (!is_writable($dir)) return null;

            // the logo, if any
            $src = null;
            if ($logo !== null) {
                $t = @getimagesize($logo)[2] ?? 0;
                $src = $t === IMAGETYPE_PNG ? @imagecreatefrompng($logo)
                     : ($t === IMAGETYPE_JPEG ? @imagecreatefromjpeg($logo)
                     : ($t === IMAGETYPE_GIF ? @imagecreatefromgif($logo)
                     : (function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($logo) : false)));
                if (!$src) $src = null;
            }
            if ($src === null && $name === '') return null;

            // dark logo (or none) -> light card; light logo -> dark card. Mean luminance of its visible pixels.
            $dark = true;
            if ($src !== null) {
                $sw = imagesx($src); $sh = imagesy($src);
                $sum = 0.0; $n = 0;
                $step = max(1, (int)floor(max($sw, $sh) / 60));
                for ($yy = 0; $yy < $sh; $yy += $step) for ($xx = 0; $xx < $sw; $xx += $step) {
                    $c = imagecolorat($src, $xx, $yy);
                    $a = ($c >> 24) & 0x7F;
                    if ($a > 100) continue;
                    $sum += 0.299 * (($c >> 16) & 255) + 0.587 * (($c >> 8) & 255) + 0.114 * ($c & 255); $n++;
                }
                $dark = !($n > 0 && ($sum / $n) < 110);        // logo is dark -> light background
            }
            $bgRGB   = $dark ? [18, 18, 22]   : [244, 243, 240];
            $fgRGB   = $dark ? [255, 255, 255] : [20, 20, 24];
            $mutRGB  = $dark ? [190, 190, 198] : [85, 85, 92];
            $accRGB  = $accent !== '' ? [hexdec(substr($accent, 1, 2)), hexdec(substr($accent, 3, 2)), hexdec(substr($accent, 5, 2))]
                                      : ($dark ? [255, 255, 255] : [20, 20, 24]);

            $img = imagecreatetruecolor(1200, 630);
            if (!$img) return null;
            $bg  = imagecolorallocate($img, ...$bgRGB);
            $fg  = imagecolorallocate($img, ...$fgRGB);
            $mut = imagecolorallocate($img, ...$mutRGB);
            $acc = imagecolorallocate($img, ...$accRGB);
            imagefilledrectangle($img, 0, 0, 1199, 629, $bg);
            imagefilledrectangle($img, 0, 0, 1199, 14, $acc);             // accent bar

            $hasName = $name !== '';
            $hasDesc = $desc !== '';
            // vertical budget between y=60 and y=570
            $blocks = [];
            $logoH = 0; $nw = 0;
            if ($src !== null) {
                $maxW = 760; $maxH = $hasName ? 190 : 330;
                $r = min($maxW / $sw, $maxH / $sh);
                $nw = max(1, (int)round($sw * $r)); $logoH = max(1, (int)round($sh * $r));
            }
            $nameLines = []; $nameSize = 0; $descLines = []; $descSize = 0;
            if ($hasName) [$nameSize, $nameLines] = lm_og_auto_wrap($name, $font, $src !== null ? 66 : 92, 36, 1040, 2);
            if ($hasDesc) [$descSize, $descLines] = lm_og_auto_wrap($desc, $font, 30, 22, 1000, 3);
            $nameH = $nameLines ? (int)round(count($nameLines) * $nameSize * 1.22) : 0;
            $descH = $descLines ? (int)round(count($descLines) * $descSize * 1.4) : 0;
            $gap1 = ($logoH && $nameH) ? 36 : 0;
            $gap2 = (($logoH || $nameH) && $descH) ? 30 : 0;
            $total = $logoH + $gap1 + $nameH + $gap2 + $descH;
            $y = (int)max(50, round(315 - $total / 2));

            if ($src !== null) {
                imagealphablending($img, true);
                imagecopyresampled($img, $src, (int)round(600 - $nw / 2), $y, 0, 0, $nw, $logoH, $sw, $sh);
                $y += $logoH + $gap1;
            }
            if ($nameLines) $y = lm_og_auto_text($img, $nameLines, $font, $nameSize, $fg, $y, 1.22) + $gap2;
            if ($descLines) lm_og_auto_text($img, $descLines, $font, $descSize, $mut, $y, 1.4);

            // host line at the foot
            $host = strtolower((string)preg_replace('~^www\.~i', '', (string)parse_url($baseUrl, PHP_URL_HOST)));
            if ($host !== '' && $host !== 'localhost') {
                lm_og_auto_text($img, [$host], $font, 24, $mut, 575, 1.0);
            }

            $tmp = $dir . '/.og-auto-' . bin2hex(random_bytes(4)) . '.tmp';
            $ok = @imagepng($img, $tmp, 9);
            if (isset($src) && $src) imagedestroy($src);
            imagedestroy($img);
            if (!$ok || !@rename($tmp, $png)) { @unlink($tmp); return null; }
            @chmod($png, 0644);
            $mt = $dir . '/.og-auto-' . bin2hex(random_bytes(4)) . '.tmp';
            if (@file_put_contents($mt, json_encode(['hash' => $hash, 'ver' => LM_OG_AUTO_VER, 'name' => $name, 'made' => gmdate('c')])) !== false
                && @rename($mt, $meta)) {
                @chmod($meta, 0644);
            } else {
                @unlink($mt);
            }
            return $url;
        } catch (\Throwable $e) {
            return null;
        }
    }
}
