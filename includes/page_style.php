<?php
/**
 * @file   SITE-ROOT/includes/page_style.php
 * @what   One place for the Page Styles values that end up in CSS: page width (per page + site-wide) and the
 *         image / text drop shadows. Every value is validated here, on the server; nothing the browser sends
 *         is ever written into a style string raw. Defaults are OFF, so no page changes until someone sets it.
 *
 * Storage (all inside admin/data, never a module dir):
 *   site-wide width  admin/data/site-settings.json  "page_max_width"  — the ONE value; Site Settings and
 *                    Page Manager's global control both read and write it.
 *   per page         admin/data/pages/<slug>/<slug>.json  "page_max_width" ('' = follow the site), "page_shadow"
 */

/* ---- width -------------------------------------------------------------------------------------------- */

/** Site-wide width: '' | standard | wide | full | 480..4000 (px). 'fluid' is accepted as an alias of 'full'.
 *  Returns the canonical string to store, or null when the value is not acceptable. */
function ps_width_site_clean($v): ?string {
    if ($v === null || $v === false) return '';
    $v = strtolower(trim((string)$v));
    if ($v === '' || $v === 'default') return '';
    if ($v === 'fluid') return 'full';
    if (in_array($v, ['standard', 'wide', 'full'], true)) return $v;
    if (preg_match('/^\d{3,4}$/', $v)) { $n = (int)$v; if ($n >= 480 && $n <= 4000) return (string)$n; }
    return null;
}

/** Per-page width: '' (follow the site default) | fluid | 320..4000 (px). 'full' is an alias of 'fluid'. */
function ps_width_page_clean($v): ?string {
    if ($v === null || $v === false) return '';
    $v = strtolower(trim((string)$v));
    if ($v === '' || $v === 'default' || $v === 'site') return '';
    if ($v === 'fluid' || $v === 'full') return 'fluid';
    if (preg_match('/^\d{3,4}$/', $v)) { $n = (int)$v; if ($n >= 320 && $n <= 4000) return (string)$n; }
    return null;
}

/** A stored width (site or page) as a CSS length for --page-max-width, or null when unset / not valid. */
function ps_width_css($stored): ?string {
    $s = ps_width_site_clean($stored);
    if ($s === null) { $s = ps_width_page_clean($stored); if ($s === null) return null; }
    if ($s === '') return null;
    $map = ['standard' => '1200px', 'wide' => '1480px', 'full' => 'min(1800px, 96vw)', 'fluid' => 'min(1800px, 96vw)'];
    return $map[$s] ?? ($s . 'px');
}

/** What the public page should use: the page's own width, else the site default, else null (= built-in 1760). */
function ps_width_effective($pageVal, $siteVal): ?string {
    $p = ps_width_page_clean($pageVal);
    if ($p !== null && $p !== '') return ps_width_css($p);
    return ps_width_css($siteVal);
}

/**
 * Stylesheet that makes the chosen width win. A theme can cap the page frame or the inner column
 * (e.g. `#content .content-inner{max-width:1200px}`), which silently defeated every width but the one the
 * theme already used. Emitted ONLY when a width is explicitly set (page or site), so untouched pages
 * render exactly as before.
 */
function ps_width_css_block($pageVal, $siteVal): string {
    $len = ps_width_effective($pageVal, $siteVal);
    if ($len === null) return '';
    return "html body #content.content-wrapper{max-width:var(--page-max-width,$len)}\n"
         . "html body #content.content-wrapper>.content-inner,html body #content.content-wrapper>.content-inner>.pm-grid{max-width:none}\n";
}

/* ---- shadow ------------------------------------------------------------------------------------------- */

/** Parse #rgb #rgba #rrggbb #rrggbbaa or rgb()/rgba() into [r,g,b,a]; null if it is anything else. */
function ps_color_parse($c): ?array {
    $c = strtolower(trim((string)$c));
    if (preg_match('/^#([0-9a-f]{3,4})$/', $c, $m)) {
        $h = $m[1]; $o = [];
        foreach (str_split($h) as $ch) $o[] = hexdec($ch . $ch);
        return [$o[0], $o[1], $o[2], isset($o[3]) ? $o[3] / 255 : 1.0];
    }
    if (preg_match('/^#([0-9a-f]{6})([0-9a-f]{2})?$/', $c, $m)) {
        return [hexdec(substr($m[1], 0, 2)), hexdec(substr($m[1], 2, 2)), hexdec(substr($m[1], 4, 2)),
                isset($m[2]) && $m[2] !== '' ? hexdec($m[2]) / 255 : 1.0];
    }
    if (preg_match('/^rgba?\(\s*(\d{1,3})\s*,\s*(\d{1,3})\s*,\s*(\d{1,3})\s*(?:,\s*(0|1|0?\.\d+|1\.0+)\s*)?\)$/', $c, $m)) {
        foreach ([1, 2, 3] as $i) if ((int)$m[$i] > 255) return null;
        return [(int)$m[1], (int)$m[2], (int)$m[3], isset($m[4]) && $m[4] !== '' ? (float)$m[4] : 1.0];
    }
    return null;
}

/** One shadow group {amt 0..60 (0 = off), op 0..100, ang 0..360, color}. Out-of-range numbers are clamped,
 *  a colour that is not #hex / rgb(a) is rejected (falls back to black). Returns the clean group. */
function ps_shadow_group_clean($g): array {
    $g = is_array($g) ? $g : [];
    $num = function($k, $min, $max, $def) use ($g) {
        if (!isset($g[$k]) || !is_numeric($g[$k])) return $def;
        return (int)max($min, min($max, round((float)$g[$k])));
    };
    $col = '#000000';
    if (isset($g['color']) && is_string($g['color'])) {
        $p = ps_color_parse($g['color']);
        if ($p !== null) $col = sprintf('#%02x%02x%02x', $p[0], $p[1], $p[2]);   // alpha, if any, is dropped: Opacity owns it
    }
    return ['amt' => $num('amt', 0, 60, 0), 'op' => $num('op', 0, 100, 60), 'ang' => $num('ang', 0, 360, 45), 'color' => $col];
}

/** Full page_shadow object from posted JSON (string or array). Null = nothing on (so the key is not stored). */
function ps_shadow_clean($raw): ?array {
    if (is_string($raw)) $raw = json_decode($raw, true);
    if (!is_array($raw)) return null;
    $out = ['img' => ps_shadow_group_clean($raw['img'] ?? null), 'txt' => ps_shadow_group_clean($raw['txt'] ?? null)];
    if ($out['img']['amt'] === 0 && $out['txt']['amt'] === 0) return null;
    return $out;
}

/** CSS value for one group: image drop-shadow() args, or text-shadow. '' when off. Angle: 0 = right, 90 = down. */
function ps_shadow_value(array $g, bool $isFilter): string {
    $g = ps_shadow_group_clean($g);
    if ($g['amt'] <= 0 || $g['op'] <= 0) return '';
    $rad = deg2rad($g['ang']);
    $d   = $g['amt'] * 0.5;                                  // distance the shadow falls
    $x   = round($d * cos($rad), 1); $y = round($d * sin($rad), 1);
    $p   = ps_color_parse($g['color']);
    $rgba = 'rgba(' . $p[0] . ',' . $p[1] . ',' . $p[2] . ',' . rtrim(rtrim(number_format($g['op'] / 100, 2, '.', ''), '0'), '.') . ')';
    return rtrim(rtrim(number_format($x, 1, '.', ''), '0'), '.') . 'px ' . rtrim(rtrim(number_format($y, 1, '.', ''), '0'), '.') . 'px '
         . $g['amt'] . 'px ' . $rgba;
}

/** The page's shadow stylesheet (empty string when both are off). Scoped to the page content only. */
function ps_shadow_css($shadow, string $scope = '#content .content-inner'): string {
    $s = ps_shadow_clean($shadow);
    if ($s === null) return '';
    $css = '';
    $iv = ps_shadow_value($s['img'], true);
    if ($iv !== '') $css .= $scope . " img:not([data-no-shadow]){filter:drop-shadow($iv)}\n";
    $tv = ps_shadow_value($s['txt'], false);
    if ($tv !== '') $css .= $scope . "{text-shadow:$tv}\n";
    return $css;
}
