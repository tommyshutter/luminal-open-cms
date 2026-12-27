<?php
/**
 * share-card.php — per-page share card for Page Manager.
 *
 *   GET  ?action=status&slug=<page>              what exists (read only)
 *   POST action=generate&slug=<page>[&title=&description=]   draw 1200x630 from the page title + the site's look
 *   POST action=remove&slug=<page>               delete the generated card (the page falls back to the site card)
 *
 * Writes only admin/data/site-assets/share-<slug>.png (see includes/og_page_card.php). Never touches the page JSON,
 * so a page save cannot drop it and a card can never replace a picture set by hand (the head uses it only when the
 * page has none). Signed-in admins only; writes are POST-only and pass the shared CSRF gate (this file is in an /api/ folder).
 *
 * @file admin/modules/PageManager/api/share-card.php
 */
require_once dirname(__DIR__, 3) . '/auth.php';
requireAuth();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$SITE_ROOT = realpath(dirname(__DIR__, 4));
if (!defined('SITE_ROOT')) define('SITE_ROOT', $SITE_ROOT);

function sc_out(array $a, int $code = 200): void {
    http_response_code($code);
    echo json_encode($a, JSON_UNESCAPED_SLASHES);
    exit;
}

$action = (string)($_POST['action'] ?? $_GET['action'] ?? 'status');
$isPost = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
if (in_array($action, ['generate', 'remove'], true) && !$isPost) sc_out(['ok' => false, 'error' => 'POST only.'], 405);
if (!in_array($action, ['status', 'generate', 'remove'], true)) sc_out(['ok' => false, 'error' => 'Unknown action.'], 400);

$cardLib = SITE_ROOT . '/includes/og_page_card.php';
if (!is_file($cardLib)) sc_out(['ok' => false, 'error' => 'Share cards are not installed on this site yet.'], 501);
require_once $cardLib;

$slug = strtolower(trim((string)($_POST['slug'] ?? $_GET['slug'] ?? '')));
if (!lm_page_card_slug_ok($slug)) sc_out(['ok' => false, 'error' => 'Save the page first, then make its share card.'], 400);

$pageFile = SITE_ROOT . '/admin/data/pages/' . $slug . '/' . $slug . '.json';
$page = is_file($pageFile) ? json_decode((string)@file_get_contents($pageFile), true) : null;
if (!is_array($page)) sc_out(['ok' => false, 'error' => 'Save the page first, then make its share card.', 'exists' => false], 404);

$settings = json_decode((string)@file_get_contents(SITE_ROOT . '/admin/data/site-settings.json'), true);
$settings = is_array($settings) ? $settings : [];
$homeSlug = (string)(($settings['home_page_slug'] ?? '') ?: 'home');
$isHome   = ($slug === 'home' || $slug === $homeSlug);

// a picture set by hand always wins: tell the editor, the head enforces it
$hand = '';
foreach (['og_image', 'hero_image', 'featured_image', 'image'] as $k) {
    if (!empty($page[$k]) && is_string($page[$k])) { $hand = $k; break; }
}
$state = function () use ($slug, $hand, $isHome): array {
    $f = lm_page_card_file($slug);
    $has = is_file($f);
    return [
        'exists'   => $has,
        'url'      => $has ? '/admin/data/site-assets/share-' . $slug . '.png?v=' . (int)@filemtime($f) : '',
        'made'     => $has ? gmdate('c', (int)@filemtime($f)) : '',
        'public'   => lm_page_card_url($slug) !== '',
        'hand_set' => $hand !== '',
        'is_home'  => $isHome,
    ];
};

if ($action === 'status') sc_out(['ok' => true] + $state());

if ($action === 'remove') {
    $f = lm_page_card_file($slug);
    if (is_file($f) && !@unlink($f)) sc_out(['ok' => false, 'error' => 'The card could not be removed.'] + $state(), 500);
    sc_out(['ok' => true, 'message' => 'Share card removed. This page uses the site share image again.'] + $state());
}

// generate
if ($isHome) sc_out(['ok' => false, 'error' => "The home page uses the site's share image (Site Settings)."] + $state(), 409);
@include_once SITE_ROOT . '/includes/seo_head.php';
$title = trim((string)($_POST['title'] ?? ''));
if ($title === '') $title = trim((string)($page['page_title'] ?? $page['title'] ?? ''));
$desc = trim((string)($_POST['description'] ?? ''));
if ($desc === '') $desc = trim((string)($page['meta_description'] ?? $page['description'] ?? ''));
if ($desc === '' && function_exists('seo_body_excerpt')) $desc = (string)seo_body_excerpt($page, $title);
$siteName = function_exists('seo_site_name') ? (string)seo_site_name() : (string)($settings['site_name'] ?? $settings['site_title'] ?? '');
$host = strtolower((string)preg_replace('/:\d+$/', '', (string)($_SERVER['HTTP_HOST'] ?? '')));

$r = lm_page_card_make($slug, $title, $desc, [
    'name'   => $siteName,
    'logo'   => (string)($settings['logo_path'] ?? ''),
    'accent' => (string)($settings['header_font_color'] ?? ''),
    'host'   => $host,
]);
if (empty($r['ok'])) sc_out(['ok' => false, 'error' => $r['error'] ?: 'The card could not be made.'] + $state(), 422);
sc_out(['ok' => true, 'message' => $hand !== ''
    ? 'Share card made. This page has its own share picture set by hand, so that picture is still the one shown; the card is used if you clear it.'
    : 'Share card made. Shares of this page now show it.'] + $state());
