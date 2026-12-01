<?php
declare(strict_types=1);

// Signed-in admins only.
require_once __DIR__ . '/../../_runtime/guard.php';
guard_require_auth();

if (!defined('SITE_ROOT')) {
  define('SITE_ROOT', realpath(dirname(__DIR__, 4)) ?: dirname(__DIR__, 4));
}
$MENU_DIR  = SITE_ROOT . '/admin/data/menu';
$DATA_FILE = $MENU_DIR . '/menu_settings.json'; // → /admin/data/menu/menu_settings.json

// Ensure menu directory exists
if (!is_dir($MENU_DIR)) {
  @mkdir($MENU_DIR, 0755, true);
}

header('Content-Type: application/json; charset=utf-8');

$raw = file_get_contents('php://input');
if ($raw === false) { echo json_encode(['success'=>false,'error'=>'no_input']); exit; }

$in = json_decode($raw, true);
if (json_last_error() !== JSON_ERROR_NONE || !is_array($in)) {
  echo json_encode(['success'=>false,'error'=>'bad_json']); exit;
}

// All menu styling fields
$out = [
  'menu_font_family'              => (string)($in['menu_font_family'] ?? 'Inter, system-ui, sans-serif'),
  'menu_font_size'                => (int)($in['menu_font_size'] ?? 15),
  'menu_font_weight'              => (int)($in['menu_font_weight'] ?? 500),
  'menu_font_style'               => (string)($in['menu_font_style'] ?? 'normal'),
  'menu_font_color'               => (string)($in['menu_font_color'] ?? '#ffffff'),
  'menu_font_hover_color'         => (string)($in['menu_font_hover_color'] ?? '#60a5fa'),
  'menu_current_item_font_color'  => (string)($in['menu_current_item_font_color'] ?? '#ffffff'),
  'menu_bg_color'                 => (string)($in['menu_bg_color'] ?? '#0a0a0a'),
  'menu_bg_opacity'               => (float)($in['menu_bg_opacity'] ?? 0.4),
  'menu_item_bg_color'            => (string)($in['menu_item_bg_color'] ?? '#ffffff'),
  'menu_item_bg_opacity'          => (float)($in['menu_item_bg_opacity'] ?? 0.03),
  'menu_item_hover_bg_color'      => (string)($in['menu_item_hover_bg_color'] ?? '#3b82f6'),
  'menu_item_hover_bg_opacity'    => (float)($in['menu_item_hover_bg_opacity'] ?? 0.2),
  'menu_current_item_bg_color'    => (string)($in['menu_current_item_bg_color'] ?? '#ffffff'),
  'menu_current_item_bg_opacity'  => (float)($in['menu_current_item_bg_opacity'] ?? 0.1),
  'menu_alignment'                => (string)($in['menu_alignment'] ?? 'left'),
  'menu_disabled'                 => (bool)($in['menu_disabled'] ?? false),
];

// sticky menu — written only when the caller sends it, so an older (cached) Menu Manager
// page that knows nothing of the box never switches it off.
if (array_key_exists('menu_sticky', $in)) {
  $out['menu_sticky'] = filter_var($in['menu_sticky'], FILTER_VALIDATE_BOOLEAN);
}
if (array_key_exists('menu_sticky_mobile', $in)) {   // phones, same rule
  $out['menu_sticky_mobile'] = filter_var($in['menu_sticky_mobile'], FILTER_VALIDATE_BOOLEAN);
}

// Merge with existing (don’t clobber unrelated keys)
$existing = [];
if (is_file($DATA_FILE)) {
  $rawOld = @file_get_contents($DATA_FILE);
  if ($rawOld !== false) {
    $j = json_decode($rawOld, true);
    if (json_last_error() === JSON_ERROR_NONE && is_array($j)) $existing = $j;
  }
}
$merged = array_merge($existing, $out);

// Atomic write
$tmp = $DATA_FILE . '.tmp';
if (@file_put_contents($tmp, json_encode($merged, JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)) === false) {
  echo json_encode(['success'=>false,'error'=>'temp_write_failed']); exit;
}
@chmod($tmp, 0664);  // 664, not 666 — admin/data perms law
if (!@rename($tmp, $DATA_FILE)) {
  echo json_encode(['success'=>false,'error'=>'write_failed']); exit;
}

echo json_encode(['success'=>true]);
?>