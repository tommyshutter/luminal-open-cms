<?php
/**
 * Luminal CMS — BlogManager 2.0: engine loader
 * @file /admin/modules/BlogManager/lib/engine.php
 *
 * Developed for & licensed to Brightborn Group for Luminal CMS by Tim Morgan & Morphient AI
 *
 * One include for every caller (article.php, panels/blog.php, the renderer, the admin API, sitemap.php,
 * the CLI migrator): loads the ported SiteBlog engine once.
 */
declare(strict_types=1);

if (!function_exists('sb_default_post')) {
    require_once dirname(__DIR__) . '/siteblog/SiteBlogFunctions.php';
}
require_once __DIR__ . '/featured.php';   // the index carries each post's first picture (cards)

/** A post file exists for this slug and the engine is on: the blog owns /blog/<slug> (even as a draft). */
if (!function_exists('bm_owns_slug')) {
    function bm_owns_slug(string $slug): bool
    {
        return $slug !== '' && bm_engine_on() && preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug) === 1
            && is_file(sb_posts_dir() . '/' . $slug . '.json');
    }
}
