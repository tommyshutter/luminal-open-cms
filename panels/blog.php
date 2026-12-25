<?php
/**
 * Luminal CMS — BlogManager 2.0 public routes
 * @file /panels/blog.php
 *
 * Developed for & licensed to Brightborn Group for Luminal CMS by Tim Morgan & Morphient AI
 *
 * Reached only through the root .htaccess:
 *   /blog/series/<k>  /blog/tag/<k>  /blog/author/<k>   → ?r=series|tag|author&k=<k>
 *   /blog/feed  /blog/feed.xml                          → ?r=feed
 *   /blog/account  /blog/api  /blog/unsubscribe          → readers (lib/public.php); 404 while readers are off
 * /blog/<slug> stays article.php (ArticleStore first, then the blog). /blog itself is a CMS page holding [[blog]].
 * Feed/series/tag/author are read-only. The reader routes write only on POST (sign-in links, comments, unsubscribe).
 */
declare(strict_types=1);

if (!defined('SITE_ROOT')) define('SITE_ROOT', realpath(__DIR__ . '/..') ?: dirname(__DIR__));

$__bm = SITE_ROOT . '/admin/modules/BlogManager/lib/render.php';
if (!is_file($__bm)) { http_response_code(404); header('Content-Type: text/plain'); echo "Not found\n"; exit; }
require_once $__bm;
@include_once SITE_ROOT . '/includes/shortcodes.php';

$r = strtolower((string) ($_GET['r'] ?? ''));
$k = strtolower((string) ($_GET['k'] ?? ''));
if (!preg_match('/^[a-z.]{1,20}$/', $r)) $r = '';
bm_route($r, $k);
