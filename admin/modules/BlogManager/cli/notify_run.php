<?php
/**
 * Luminal CMS — BlogManager 2.0: send queued new-post emails from the command line
 * @file /admin/modules/BlogManager/cli/notify_run.php
 *
 * Developed for & licensed to Brightborn Group for Luminal CMS by Tim Morgan & Morphient AI
 *
 *   php cli/notify_run.php --root=/path/to/site [--dry-run]
 *
 * The admin side already queues and sends (one batch per admin request). This is for a site that wants
 * scheduled posts mailed without anyone opening the admin: run it as www-data from a cron. No cron is
 * installed by this module. --dry-run shows what is queued and due, and sends nothing.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$opt = getopt('', ['root:', 'dry-run']);
$root = rtrim((string) ($opt['root'] ?? ''), '/');
if ($root === '' || !is_dir($root . '/admin')) { fwrite(STDERR, "usage: php notify_run.php --root=<site root>\n"); exit(2); }
if (!defined('SITE_ROOT')) define('SITE_ROOT', realpath($root) ?: $root);
$GLOBALS['SB_SITE_ROOT'] = SITE_ROOT;
$_SERVER['HTTP_HOST'] = $_SERVER['HTTP_HOST'] ?? basename(SITE_ROOT);
require_once dirname(__DIR__) . '/lib/public.php';

if (!bmr_enabled() || !bmr_config()['publish_notify_enabled']) { echo "New-post email is off on this site.\n"; exit(0); }
if (isset($opt['dry-run'])) {
    $due = [];
    foreach (sb_load_post_index() as $row) { $p = sb_load_post((string) ($row['slug'] ?? '')); if ($p && bmn_post_due($p)) $due[] = $p['slug']; }
    echo 'Due to queue: ' . ($due ? implode(', ', $due) : 'none') . "\n";
    foreach (bmn_status() as $o) echo sprintf("%s: %d/%d sent%s\n", $o['slug'], $o['sent'], $o['to'], $o['done'] ? ' (done)' : '');
    exit(0);
}
$total = 0;
for ($i = 0; $i < 50; $i++) {
    $r = bmn_tick();
    $total += (int) ($r['sent'] ?? 0);
    if (!empty($r['busy']) || (int) ($r['left'] ?? 0) === 0) break;
}
echo "Sent $total.\n";
