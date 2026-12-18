<?php
/**
 * Luminal CMS — Comments: registers [[comments]]
 * @file /admin/modules/Comments/includes/renderers/comments.renderer.php
 *
 * Loaded on every request by includes/module-renderers.php, so it only registers a name: the library and the engine
 * (BlogManager's reader side) load inside the handler, the first time a page actually holds [[comments]].
 *   [[comments allow="member-only"]]                      a thread on this page (c1, c2… in page order)
 *   [[comments allow="member-only" id="cafe-question"]]   a named thread on this page (stays put when others move)
 *   [[comments id="cafe-question" scope="block"]]         one thread that follows its stack/block onto every page
 *   title="…"                                             the heading (default "Comments")
 *
 * Developed for & licensed to Brightborn Group for Luminal CMS by Tim Morgan & Morphient AI
 */
declare(strict_types=1);

if (!function_exists('cmt_shortcode_entry')) {
    function cmt_shortcode_entry(array $attrs = []): string
    {
        $lib = __DIR__ . '/../../lib/comments_lib.php';
        if (!is_file($lib)) return '';
        require_once $lib;
        return cmt_shortcode($attrs);
    }
}

if (function_exists('lum_register_shortcode')) {
    lum_register_shortcode('comments', 'cmt_shortcode_entry');
}
