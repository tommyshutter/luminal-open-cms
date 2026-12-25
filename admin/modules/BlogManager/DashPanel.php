<?php
/**
 * Luminal CMS — BlogManager 2.1: the "Blog" quick panel on the Admin Dashboard
 * @file /admin/modules/BlogManager/DashPanel.php
 *
 * Developed for & licensed to Brightborn Group for Luminal CMS by Tim Morgan & Morphient AI
 *
 * The Dashboard includes this file the same way it includes the AI Resources card: guarded by is_file, so a
 * site without BlogManager gets no panel and no error. Everything shown here is read from local files only:
 *   - post counts from posts/index.json (the same numbers as the Blog page header, the API's 'status' action);
 *   - the RED badge = comments waiting for approval (status 'pending') across every thread in comments/.
 * READ-ONLY: nothing is written, no folder is created, no cache file. The count is exact but cheap: a thread file
 * whose bytes do not contain "pending" is skipped without decoding (most threads, once moderated).
 *
 * Who sees it: staff and up, the same
 * role test as BlogManager.php. The Settings link is shown to admins only (staff have no Settings tab).
 * Badges: the Posts link carries the drafts count and
 * the Comments link the comments waiting for approval. Hidden at 0; "99+" above 99 (the real number stays in the title
 * and in visually-hidden text); the comments badge is hidden when comments are switched off on the site (engine off,
 * readers off or comments off: the same rule as bmc_post_state). With comments waiting, Comments opens the tab
 * filtered to "Waiting for approval" (BlogManager.php#comments/pending, routed by js/blog-admin.js).
 * The numbers and the rack's markup come from lib/counts.php, shared with the Blog page's sticky header.
 * No browser popups, no script: plain links. Link rules are scoped '.bmdp-panel a.…' / '.bm-rack a.…' so the admin
 * themes' 'body.theme-* a' colour (e.g. Auria's lilac links) cannot repaint them.
 */
declare(strict_types=1);

if (!class_exists('BmDashPanel')) {

final class BmDashPanel
{
    public const PAGE = '/admin/modules/BlogManager/BlogManager.php';

    /** 'admin' | 'staff' | '' for the signed-in user (BlogManager.php's own rule; superadmin counts as admin). */
    public static function role(): string
    {
        if (!function_exists('hasRole')) return '';
        return hasRole('admin') ? 'admin' : (hasRole('staff') ? 'staff' : '');
    }

    /** Load lib/counts.php (and through it the engine + comments library) once. False when the module is not here. */
    private static function load(): bool
    {
        $lib = __DIR__ . '/lib/counts.php';
        if (!is_file($lib)) return false;
        require_once $lib;
        return bm_counts_load();
    }

    /** Comments are switched on for this site (engine on, readers on, comments on). */
    public static function commentsOn(): bool { return self::load() && bm_counts_comments_on(); }

    /** Comments waiting for approval, site-wide (same answer as bmc_pending_count()), read-only. No data folder = 0. */
    public static function pendingCount(): int { return self::load() ? bm_counts_pending() : 0; }

    /** published / scheduled / draft, from posts/index.json (as the 'status' API action counts them). */
    public static function postCounts(): array
    {
        return self::load() ? bm_counts_posts() : ['published' => 0, 'scheduled' => 0, 'draft' => 0];
    }

    /** Everything the panel shows. 'badge' (comments) is null when that badge is hidden; 'badges' has both. */
    public static function data(): array
    {
        if (!self::load()) return ['posts' => self::postCounts(), 'comments_on' => false, 'pending' => 0, 'badge' => null, 'badges' => ['posts' => null, 'comments' => null]];
        $d = bm_counts_data();
        $d['badge'] = $d['badges']['comments'];
        return $d;
    }

    public static function badgeText(int $n): string { return $n > 99 ? '99+' : (string) $n; }

    public static function badgeLabel(int $n): string
    {
        return $n === 1 ? '1 comment waiting for approval' : $n . ' comments waiting for approval';
    }

    /** The panel HTML. '' for anyone below staff, or when the module is missing. Never throws. */
    public static function shell(?string $role = null): string
    {
        try {
            $role = $role ?? self::role();
            if ($role !== 'admin' && $role !== 'staff') return '';
            if (!self::load()) return '';
            $d = self::data();
            $links = ['new', 'posts', 'comments'];
            if ($role === 'admin') $links[] = 'settings';
            $rack = bm_rack_html($d, self::PAGE, $links, 'bmdp-link');
        } catch (\Throwable $e) {
            return '';
        }

        $css = <<<'CSS'
.bmdp-panel{margin-bottom:20px;--bm-rack-ink:#f1f5f9;--bm-rack-muted:#d1d5db;--bm-rack-line:rgba(226,232,240,.5);--bm-rack-bg:rgba(255,255,255,.05);}
.bmdp-panel,.bmdp-panel *{box-sizing:border-box;}
.bmdp-panel .vsd-header{flex-wrap:wrap;gap:8px;margin-bottom:10px;}
.bmdp-panel .vsd-title{font-size:14px;}
.bmdp-panel .bm-rack{display:block;}
.bmdp-panel .bm-rack-counts{margin:0 0 12px;}
.bmdp-panel .bm-rack-links{display:grid;grid-template-columns:repeat(auto-fill,minmax(min(100%,150px),1fr));gap:10px;}
.bmdp-panel .bm-rack .bm-rack-links a.bmdp-link{min-height:44px;}
CSS;
        return "<style>\n" . bm_rack_css() . "\n" . $css . "\n</style>\n"
            . '<section class="vsd-panel bmdp-panel" id="bmdp-panel" aria-labelledby="bmdp-title">' . "\n"
            . '<div class="vsd-header"><div class="vsd-title" id="bmdp-title" role="heading" aria-level="2">Blog</div></div>' . "\n"
            . $rack . "\n"
            . '</section>' . "\n";
    }
}

}
