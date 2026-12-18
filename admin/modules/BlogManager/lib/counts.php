<?php
/**
 * Luminal CMS — BlogManager 2.1: the "rack" of blog counters and red badges
 * @file /admin/modules/BlogManager/lib/counts.php
 *
 * Developed for & licensed to Brightborn Group for Luminal CMS by Tim Morgan & Morphient AI
 *
 * One source for the numbers and one render function, used by the Admin Dashboard's Blog panel (DashPanel.php)
 * and by the sticky header of the Blog page (BlogManager.php); blog-admin.js refreshes the same nodes from the
 * 'status' API read after anything that changes them. READ-ONLY: nothing is written, no folder is created.
 *   Posts badge    = drafts (posts written but not published or scheduled: the ones that need the author).
 *   Comments badge = comments waiting for approval; hidden while comments are off on the site.
 * Badges: hidden at 0, "99+" above 99; the real number is in the title and in visually-hidden text.
 */
declare(strict_types=1);

if (!function_exists('bm_counts_data')) {

/** Load the engine + comments library once (read-only use). False when the module's library is missing. */
function bm_counts_load(): bool
{
    $lib = __DIR__ . '/comments.php';
    if (!is_file($lib)) return false;
    require_once $lib;
    return function_exists('bmc_keys');
}

/** Comments waiting for approval, site-wide. Exact, cheap: a thread without the bytes "pending" is not decoded. */
function bm_counts_pending(): int
{
    if (!bm_counts_load()) return 0;
    $n = 0;
    foreach (bmc_keys() as $k) {
        $raw = @file_get_contents(bmc_dir() . '/' . $k . '.json');
        if (!is_string($raw) || strpos($raw, '"pending"') === false) continue;
        foreach (bmc_load($k) as $c) if (($c['status'] ?? '') === 'pending') $n++;
    }
    return $n;
}

/** published / scheduled / draft from posts/index.json. */
function bm_counts_posts(): array
{
    $count = ['published' => 0, 'scheduled' => 0, 'draft' => 0];
    if (!bm_counts_load()) return $count;
    foreach (sb_load_post_index() as $p) {
        if (!is_array($p)) continue;
        $s = (string) ($p['status'] ?? 'draft');
        if (isset($count[$s])) $count[$s]++;
    }
    return $count;
}

function bm_counts_comments_on(): bool
{
    if (!bm_counts_load()) return false;
    return (bmr_enabled() && bmr_config()['comments_enabled']) || bmr_comments_module();   // Comments module threads count too
}

function bm_badge_text(int $n): string { return $n > 99 ? '99+' : (string) $n; }

function bm_badge_label(string $kind, int $n): string
{
    if ($kind === 'posts') return $n === 1 ? '1 draft not published yet' : $n . ' drafts not published yet';
    return $n === 1 ? '1 comment waiting for approval' : $n . ' comments waiting for approval';
}

/** Everything the rack shows. Badges are null when hidden. */
function bm_counts_data(): array
{
    $posts = bm_counts_posts();
    $on = bm_counts_comments_on();
    $pending = bm_counts_pending();
    return ['posts' => $posts, 'comments_on' => $on, 'pending' => $pending,
            'badges' => ['posts' => $posts['draft'] > 0 ? bm_badge_text($posts['draft']) : null,
                         'comments' => ($on && $pending > 0) ? bm_badge_text($pending) : null]];
}

function bm_rack_h(string $s): string { return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }

/** One red badge (always drawn, hidden when null, so the page script can show it later). */
function bm_rack_badge(string $kind, ?string $text, int $n): string
{
    $label = bm_badge_label($kind, $n);
    return '<span class="bm-rack-badge" data-bm-badge="' . $kind . '" title="' . bm_rack_h($label) . '"' . ($text === null ? ' hidden' : '') . '>'
        . '<span aria-hidden="true">' . bm_rack_h((string) $text) . '</span><span class="bm-vh">: ' . bm_rack_h($label) . '</span></span>';
}

/**
 * The rack: the counters, then links. $base = the Blog page address ('' on the Blog page itself, so the links are
 * plain #hash routes). $links = which links, in order: new | posts | comments | settings. Posts and Comments carry
 * their red badge. $cls = extra classes for the links (the Dashboard's .bmdp-link look).
 */
function bm_rack_html(array $d, string $base, array $links = ['posts', 'comments'], string $cls = ''): string
{
    $c = $d['posts'];
    $counts = '<span data-bm-c="published"><b>' . (int) $c['published'] . '</b> published</span>'
        . '<span data-bm-c="draft"><b>' . (int) $c['draft'] . '</b> ' . ($c['draft'] === 1 ? 'draft' : 'drafts') . '</span>'
        . '<span data-bm-c="scheduled"><b>' . (int) $c['scheduled'] . '</b> scheduled</span>'
        . '<span class="bm-rack-off" data-bm-off' . ($d['comments_on'] ? ' hidden' : '') . '>Comments are off</span>';
    $pend = (int) $d['pending'];
    $html = '';
    foreach ($links as $k) {
        $a = ' class="bm-rack-link' . ($cls !== '' ? ' ' . bm_rack_h($cls) : '') . '" data-bm-link="' . bm_rack_h($k) . '"';
        if ($k === 'new') $html .= '<a' . $a . ' href="' . bm_rack_h($base . '#new') . '">New post</a>';
        if ($k === 'settings') $html .= '<a' . $a . ' href="' . bm_rack_h($base . '#settings') . '">Settings</a>';
        if ($k === 'posts') $html .= '<a' . $a . ' href="' . bm_rack_h($base . '#posts') . '">Posts' . bm_rack_badge('posts', $d['badges']['posts'], (int) $c['draft']) . '</a>';
        if ($k === 'comments') {
            $href = $base . ($d['badges']['comments'] !== null ? '#comments/pending' : '#comments');
            $html .= '<a' . $a . ' href="' . bm_rack_h($href) . '" data-bm-base="' . bm_rack_h($base) . '">Comments' . bm_rack_badge('comments', $d['badges']['comments'], $pend) . '</a>';
        }
    }
    return '<div class="bm-rack" data-bm-rack><p class="bm-rack-counts">' . $counts . '</p>'
        . '<nav class="bm-rack-links" aria-label="Blog quick links">' . $html . '</nav></div>';
}

/**
 * The rack's styles, inlined by both callers. Colours come from --bm-rack-* (set by the page or the panel), with
 * dark-admin defaults; Auria light gets its own. Link rules are scoped '.bm-rack .bm-rack-links a.…' (0,3,1) so neither
 * 'body.theme-* a' nor AdminThemes' 'html[data-admin-theme]:not(…) a' (0,2,2) colour can repaint them. Contrast (dark): text #f1f5f9 / muted #cbd5e1 on #0f172a ≥ 12:1;
 * badge #fff on #c81e1e = 5.9:1.
 */
function bm_rack_css(): string
{
    return '.bm-rack{--bmr-ink:var(--bm-rack-ink,#f1f5f9);--bmr-muted:var(--bm-rack-muted,#cbd5e1);--bmr-line:var(--bm-rack-line,rgba(203,213,225,.55));--bmr-bg:var(--bm-rack-bg,rgba(255,255,255,.06));display:flex;flex-wrap:wrap;align-items:center;gap:8px 16px;min-width:0}'
        . 'body.theme-auria.light .bm-rack{--bmr-ink:#1a1630;--bmr-muted:#3f3a56;--bmr-line:#8a84a8;--bmr-bg:#fff}'
        . '.bm-rack *{box-sizing:border-box}'
        . '.bm-rack-counts{display:flex;flex-wrap:wrap;gap:4px 14px;margin:0;font-size:14px;color:var(--bmr-muted)}'
        . '.bm-rack-counts b{color:var(--bmr-ink);font-variant-numeric:tabular-nums}'
        . '.bm-rack-off{font-style:italic}.bm-rack [hidden]{display:none!important}'
        . '.bm-rack-links{display:flex;flex-wrap:wrap;gap:8px}'
        . '.bm-rack .bm-rack-links a.bm-rack-link{position:relative;display:inline-flex;align-items:center;justify-content:center;gap:8px;min-height:40px;padding:0 14px;border:1px solid var(--bmr-line);border-radius:8px;background:var(--bmr-bg);color:var(--bmr-ink);text-decoration:none;font:600 14px/1.2 system-ui,-apple-system,"Segoe UI",sans-serif;white-space:nowrap}'
        . '.bm-rack .bm-rack-links a.bm-rack-link:hover{border-color:var(--bmr-ink);color:var(--bmr-ink)}'
        . '.bm-rack .bm-rack-links a.bm-rack-link:focus-visible{outline:3px solid #8fc4ff;outline-offset:2px}'
        . '.bm-rack .bm-rack-badge{display:inline-flex;align-items:center;justify-content:center;min-width:24px;height:24px;padding:0 7px;border-radius:999px;background:var(--lum-danger,#c81e1e);color:#fff;font:700 13px/1 system-ui,-apple-system,"Segoe UI",sans-serif;font-variant-numeric:tabular-nums;box-shadow:0 0 0 2px rgba(0,0,0,.35)}'
        . '.bm-rack .bm-vh{position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0);white-space:nowrap}';
}

}
