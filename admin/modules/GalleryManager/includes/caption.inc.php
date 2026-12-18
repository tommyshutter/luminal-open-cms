<?php
/**
 * captions for image galleries and Insert Explorer images.
 *
 * TEXT lives in Gallery Manager, keyed by media path:  admin/data/GalleryManager/captions.json  { "/media/x.jpg": "text" }
 * STYLE comes from the placement (shortcode attrs / the Insert Explorer's Captions row in Page Manager) over a
 * site-wide default:  admin/data/GalleryManager/caption-style.json  { font, size, color, align }.
 * Captions are OPT-IN per placement: no `captions` attr = the renderer's output is byte-for-byte what it was.
 *
 *   [[image-gallery:slug captions="under|over" caption_font="serif" caption_size="14" caption_color="#ffffff" caption_align="center"]]
 *
 * Every value is whitelisted before it reaches a style attribute; the text is HTML-escaped on output.
 */
declare(strict_types=1);

if (!defined('SITE_ROOT')) {
  define('SITE_ROOT', realpath(__DIR__ . '/../../../..') ?: dirname(__DIR__, 4));
}

if (!function_exists('gm_cap_fonts')) {
  /** key => CSS font stack. 'inherit' = the site's own font. Shared by the admin UI via the API. */
  function gm_cap_fonts(): array {
    return [
      'inherit' => 'inherit',
      'sans'    => 'system-ui,-apple-system,"Segoe UI",Roboto,Helvetica,Arial,sans-serif',
      'serif'   => 'Georgia,"Times New Roman",Times,serif',
      'mono'    => 'ui-monospace,SFMono-Regular,Menlo,Consolas,"Courier New",monospace',
      'rounded' => '"Trebuchet MS","Segoe UI",Verdana,sans-serif',
      'display' => 'Impact,"Arial Narrow Bold",Haettenschweiler,sans-serif',
    ];
  }
}
if (!function_exists('gm_cap_key')) {
  /** One normal form for a media path (read and write): "/media/x.jpg", no query/fragment, no host. */
  function gm_cap_key(string $p): string {
    $p = trim($p);
    $p = preg_replace('~^https?://[^/]+~i', '', $p);
    $p = preg_replace('~[?#].*$~', '', (string)$p);
    return $p === '' ? '' : '/' . ltrim($p, '/');
  }
}
if (!function_exists('gm_cap_clean')) {
  /** Caption text as stored: plain text, no control chars, max 500 chars. (Escaped again on output.) */
  function gm_cap_clean($t): string {
    $t = preg_replace('~[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]~', '', (string)$t);
    $t = trim(str_replace("\r", '', (string)$t));
    return function_exists('mb_substr') ? mb_substr($t, 0, 500) : substr($t, 0, 500);
  }
}
if (!function_exists('gm_cap_load')) {
  function gm_cap_load(): array {
    $f = SITE_ROOT . '/admin/data/GalleryManager/captions.json';
    if (!is_file($f)) return [];
    $j = json_decode((string)@file_get_contents($f), true);
    $out = [];
    if (is_array($j)) foreach ($j as $k => $v) { $k = gm_cap_key((string)$k); if ($k !== '' && is_string($v) && $v !== '') $out[$k] = $v; }
    return $out;
  }
}
if (!function_exists('gm_cap_style_clean')) {
  /** Whitelist a {font,size,color,align} bag: unknown / unsafe values are dropped. */
  function gm_cap_style_clean(array $s): array {
    $o = [];
    $font = strtolower((string)($s['font'] ?? ''));
    if ($font !== '' && isset(gm_cap_fonts()[$font])) $o['font'] = $font;
    if (isset($s['size']) && is_numeric($s['size'])) $o['size'] = max(8, min(64, (int)$s['size']));
    $col = trim((string)($s['color'] ?? ''));
    if (preg_match('/^#[0-9a-fA-F]{3,8}$/', $col)) $o['color'] = $col;
    $al = strtolower((string)($s['align'] ?? ''));
    if (in_array($al, ['left', 'center', 'right'], true)) $o['align'] = $al;
    return $o;
  }
}
if (!function_exists('gm_cap_site_style')) {
  function gm_cap_site_style(): array {
    $f = SITE_ROOT . '/admin/data/GalleryManager/caption-style.json';
    $j = is_file($f) ? json_decode((string)@file_get_contents($f), true) : null;
    return is_array($j) ? gm_cap_style_clean($j) : [];
  }
}
if (!function_exists('gm_cap_cfg')) {
  /** Placement config from renderer $opts, or null = captions off (the default). */
  function gm_cap_cfg(array $opts): ?array {
    $v = strtolower(trim((string)($opts['captions'] ?? '')));
    if (in_array($v, ['', '0', 'false', 'no', 'off'], true)) return null;
    $pos = ($v === 'over') ? 'over' : 'under';
    $st = array_replace(gm_cap_site_style(), gm_cap_style_clean([
      'font' => $opts['caption_font'] ?? null, 'size' => $opts['caption_size'] ?? null,
      'color' => $opts['caption_color'] ?? null, 'align' => $opts['caption_align'] ?? null,
    ]));
    $css = '';
    if (isset($st['font']))  $css .= 'font-family:' . gm_cap_fonts()[$st['font']] . ';';
    $css .= 'overflow-wrap:anywhere;text-decoration:none;font-size:' . (isset($st['size']) ? (int)$st['size'] . 'px' : '.9em') . ';';
    $css .= 'text-align:' . ($st['align'] ?? 'center') . ';';
    if (isset($st['color'])) $css .= 'color:' . $st['color'] . ';';
    if ($pos === 'over') {
      $css .= 'position:absolute;left:0;right:0;bottom:0;box-sizing:border-box;padding:.4em .6em;background:rgba(0,0,0,.55);' . (isset($st['color']) ? '' : 'color:#fff;');
    } else {
      $css .= 'flex:0 0 auto;padding:.35em .4em;';
    }
    return ['pos' => $pos, 'css' => $css, 'map' => gm_cap_load()];
  }
}
if (!function_exists('gm_cap_figure_style')) {
  /** Inline style for the tile (<figure>) so an under-caption is never clipped by the tile's fixed height. */
  function gm_cap_figure_style(?array $cfg): string {
    if (!$cfg) return '';
    return $cfg['pos'] === 'over' ? '' : " style='display:flex;flex-direction:column'";
  }
}
if (!function_exists('gm_cap_link_style')) {
  function gm_cap_link_style(?array $cfg): string {
    if (!$cfg) return '';
    // over: the caption sits inside the link, so the overlay is positioned against the PICTURE (not the tile's padding)
    return $cfg['pos'] === 'over' ? " style='position:relative'" : " style='flex:1 1 auto;min-height:0'";
  }
}
if (!function_exists('gm_cap_html')) {
  /** The <figcaption> for a media path, or '' when captions are off or the image has no caption. */
  function gm_cap_html(?array $cfg, string $path): string {
    if (!$cfg) return '';
    $t = $cfg['map'][gm_cap_key($path)] ?? '';
    if ($t === '') return '';
    return "<figcaption class='gi-cap' style='" . htmlspecialchars($cfg['css'], ENT_QUOTES, 'UTF-8') . "'>"
         . htmlspecialchars($t, ENT_QUOTES, 'UTF-8') . "</figcaption>";
  }
}

if (!function_exists('gm_cap_in_link')) {
  /** Over-the-picture captions go INSIDE the link (after the <img>); under-the-picture ones go after the link. */
  function gm_cap_in_link(?array $cfg, string $cap): string { return ($cfg && $cfg['pos'] === 'over') ? $cap : ''; }
  function gm_cap_after_link(?array $cfg, string $cap): string { return ($cfg && $cfg['pos'] === 'under') ? $cap : ''; }
}
