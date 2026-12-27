<?php
/**
 * Luminal CMS — BlogManager 2.1: give existing posts their first picture as the featured image
 * @file /admin/modules/BlogManager/cli/featured_backfill.php
 *
 * Developed for & licensed to Brightborn Group for Luminal CMS by Tim Morgan & Morphient AI
 *
 *   php cli/featured_backfill.php --root=/path/to/site            # dry run: lists, writes nothing
 *   php cli/featured_backfill.php --root=/path/to/site --apply    # writes (snapshot the site first)
 *   … --localize   also: copy pictures from other sites in post bodies here, captioned "Source: …" (lib/localize.php)
 *   … --thumbs     also: make the 640 px card thumbnails for posts that have none (lib/thumbs.php)
 *
 * For the site operator. Only posts with NO featured image and no "author removed it" flag are
 * touched; a post's dates, address and status are left as they are (lib/featured.php, bm_featured_backfill).
 * Run as www-data so the files keep their owner.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$opt = getopt('', ['root:', 'apply', 'localize', 'thumbs']);
$root = rtrim((string) ($opt['root'] ?? ''), '/');
if ($root === '' || !is_dir($root . '/admin')) { fwrite(STDERR, "usage: php featured_backfill.php --root=<site root> [--apply]\n"); exit(2); }
if (!defined('SITE_ROOT')) define('SITE_ROOT', realpath($root) ?: $root);
$GLOBALS['SB_SITE_ROOT'] = SITE_ROOT;
$GLOBALS['SB_NO_MEMO'] = true;
$_SERVER['HTTP_HOST'] = $_SERVER['HTTP_HOST'] ?? basename(SITE_ROOT);
require_once dirname(__DIR__) . '/lib/engine.php';
require_once dirname(__DIR__) . '/lib/featured.php';
require_once dirname(__DIR__) . '/lib/thumbs.php';
require_once dirname(__DIR__) . '/lib/localize.php';

$apply = isset($opt['apply']);
if (isset($opt['localize'])) {   // first: a copied picture can then become the featured image + its thumbnail
    $rows = bm_localize_backfill($apply);
    foreach ($rows as $r) echo ($apply ? "local {$r['added']} ok / {$r['failed']} kept remote  " : 'would copy ') . $r['slug'] . '  ←  ' . implode(' ', $r['images']) . "\n";
    echo ($apply ? 'Pictures copied in ' : 'Dry run: would copy pictures in ') . count($rows) . " post(s).\n";
}
$rows = bm_featured_backfill($apply);
foreach ($rows as $r) echo ($apply ? 'set   ' : 'would ') . $r['slug'] . '  ←  ' . $r['image'] . "\n";
echo ($apply ? 'Updated ' : 'Dry run: would update ') . count($rows) . " post(s).\n";
if (isset($opt['thumbs'])) {
    $rows = bm_thumbs_backfill($apply);
    foreach ($rows as $r) echo ($apply ? 'thumb ' . ($r['thumb'] !== '' ? $r['thumb'] : '(failed: card uses the original) ') : 'would thumb ') . ' ' . $r['slug'] . "\n";
    echo ($apply ? 'Thumbnails for ' : 'Dry run: would make thumbnails for ') . count($rows) . " post(s).\n";
}
exit(0);
