<?php
/**
 * Luminal CMS — BlogManager 2.0 shortcodes
 * @file /admin/modules/BlogManager/includes/renderers/siteblog.renderer.php
 *
 * Developed for & licensed to Brightborn Group for Luminal CMS by Tim Morgan & Morphient AI
 *
 * Registers the widget shortcodes:
 *   [[blog-latest count="3"]]   [[blog-post slug="…"]]   [[blog-series key="…"]]
 * [[blog]] itself is registered by blog.renderer.php. Its render_blog()
 * hands over to bm_blog_shortcode() when bm_blog_engine_active() (see B2 REPORT, one line there).
 * [[blog-signup heading="…" text="…" button="…"]]  the free sign-up box (empty while readers are off).
 */
declare(strict_types=1);

if (!function_exists('bm_blog_shortcode')) {
    $__bmRender = dirname(__DIR__, 2) . '/lib/render.php';
    if (is_file($__bmRender)) require_once $__bmRender;
    unset($__bmRender);
}

if (function_exists('lum_register_shortcode') && function_exists('bm_latest_shortcode')) {
    lum_register_shortcode('blog-latest', 'bm_latest_shortcode');
    lum_register_shortcode('blog-post', 'bm_post_shortcode');
    lum_register_shortcode('blog-series', 'bm_series_shortcode');
    if (function_exists('bm_signup_shortcode')) lum_register_shortcode('blog-signup', 'bm_signup_shortcode');
}
