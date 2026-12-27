<?php
/**
 * BlogManager 2.0: migrate legacy posts (admin/data/articles) into admin/data/BlogManager/posts.
 *
 *   php migrate_legacy.php --root=/path/to/site [--apply] [--tz=America/New_York]
 *                          [--engine=<path to siteblog/SiteBlogFunctions.php>] [--json] [--report=<file>] [-v]
 *
 * DRY RUN unless --apply. Run as the web user (www-data) so new files are owned correctly.
 * Never touches admin/data/articles/. Exit code: 0 ok / nothing to migrate, 1 error or refused slug, 2 usage.
 * Details: lib/legacy_migrate.php. Ported to Luminal CMS.
 *
 * Developed for & licensed to Brightborn Group for Luminal CMS by Tim Morgan & Morphient AI
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once __DIR__ . '/../lib/legacy_sanitize.php';
require_once __DIR__ . '/../lib/legacy_migrate.php';

$o = getopt('v', ['root:', 'apply', 'tz:', 'engine:', 'json', 'report:', 'help']);
if (isset($o['help']) || empty($o['root'])) {
    fwrite(STDERR, "usage: php migrate_legacy.php --root=<site docroot> [--apply] [--tz=Zone] [--engine=<SiteBlogFunctions.php>] [--json] [--report=<file>] [-v]\n");
    exit(2);
}
$engine = $o['engine'] ?? null;
if ($engine === null) {
    $guess = __DIR__ . '/../siteblog/SiteBlogFunctions.php';
    // Auto-load the engine only on --apply (index rebuild); a dry run never needs it.
    if (isset($o['apply']) && is_file($guess)) $engine = $guess;
}

$rep = lm_run((string)$o['root'], ['apply' => isset($o['apply']), 'tz' => (string)($o['tz'] ?? 'America/New_York'), 'engine' => $engine]);

if (!empty($o['report'])) @file_put_contents((string)$o['report'], json_encode($rep, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
if (isset($o['json'])) { echo json_encode($rep, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\n"; exit(empty($rep['ok']) ? 1 : 0); }

$p = fn(string $s) => print($s . "\n");
$p('BlogManager legacy migration: ' . strtoupper($rep['mode']) . '  root=' . $rep['root']);
if (empty($rep['ok'])) { $p('ERROR: ' . ($rep['error'] ?? 'unknown')); exit(1); }
if (!empty($rep['nothing'])) { $p('Nothing to migrate (admin/data/articles missing or empty).'); exit(0); }
$p('legacy files: ' . $rep['legacy_total']);
foreach ($rep['counts'] as $k => $n) $p(sprintf('  %-22s %d', $k, $n));
$refused = 0;
foreach ($rep['rows'] as $r) {
    if (in_array($r['action'], ['refuse-differs'], true)) $refused++;
    $show = isset($o['v']) || $r['action'] !== 'create' || $r['warnings'];
    if (!$show) continue;
    $p(sprintf('  [%s] %s', $r['action'], $r['slug']));
    foreach ($r['warnings'] as $w) $p('      warn: ' . $w);
    if (isset($o['v']) && $r['sanitizer']) {
        $s = $r['sanitizer'];
        $p(sprintf('      sanitizer: classes %d, lost without legacy_markup %d, lost with %d; elements lost with: %s; imgs lost %d',
            $s['classes_original'], $s['classes_lost_default'], $s['classes_lost_keep'],
            $s['elements_lost_keep'] ? json_encode($s['elements_lost_keep']) : 'none', $s['imgs_lost_keep']));
    }
}
if ($rep['mode'] === 'dry-run') {
    $p('Would create: ' . ($rep['would_create'] ?? 0) . '. Nothing was written. Re-run with --apply (snapshot first, list it on Drive).');
} else {
    if (!empty($rep['backup'])) $p('backup: ' . $rep['backup']['file'] . ' (' . $rep['backup']['files'] . ' files, sha256 ' . $rep['backup']['sha256'] . ')');
    $p('written: ' . ($rep['written'] ?? 0) . '; index: ' . json_encode($rep['index']) . '; legacy files untouched: ' . (!empty($rep['legacy_untouched']) ? 'yes' : 'NO'));
}
exit($refused ? 1 : 0);
