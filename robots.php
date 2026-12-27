<?php
/**
 * robots.txt with absolute Sitemap and Llms addresses. Search engines ignore a
 * relative "Sitemap: /sitemap.xml". The text itself stays in robots.txt (one file for every site);
 * this only rewrites those two lines for the site being asked. Served by the site's .htaccess:
 *     RewriteRule ^robots\.txt$ robots.php [L]
 * A site without that rule keeps serving the static file, unchanged.
 */
declare(strict_types=1);
define('SITE_ROOT_FOR_ROBOTS', __DIR__);
header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: public, max-age=3600');
$h = strtolower((string)preg_replace('/:\d+$/', '', (string)($_SERVER['HTTP_HOST'] ?? '')));
$h = (string)preg_replace('/^www\./', '', $h);
if (!preg_match('/^[a-z0-9][a-z0-9.-]{1,252}$/', $h)) $h = '';
$txt = (string)@file_get_contents(__DIR__ . '/robots.txt');
if ($h !== '') {
    $base = 'https://' . $h;
    $txt = (string)preg_replace('/^(\s*(?:Sitemap|Llms):\s*)\/(\S*)/mi', '${1}' . $base . '/$2', $txt);
}
// a site's own extra lines survive every deploy. admin/data/robots-extra.txt belongs to the site (deploys never ship
// admin/data): only plain Disallow/Allow/Crawl-delay lines and # comments are taken, at most 40, and a line the base text
// already carries is skipped. They are added at the end, which is still the same "User-agent: *" group.
$extra = SITE_ROOT_FOR_ROBOTS . '/admin/data/robots-extra.txt';
if (is_file($extra) && filesize($extra) < 8192) {
    $have = array_flip(array_map('trim', preg_split('/\R/', $txt) ?: []));
    $add = [];
    foreach (preg_split('/\R/', (string)@file_get_contents($extra)) ?: [] as $ln) {
        $ln = trim($ln);
        if ($ln === '' || isset($have[$ln]) || strlen($ln) > 300) continue;
        if (!preg_match('/^(?:#.*|(?:Disallow|Allow|Crawl-delay)\s*:\s*[^\x00-\x1f]*)$/i', $ln)) continue;
        $add[] = $ln;
        if (count($add) >= 40) break;
    }
    if ($add) $txt = rtrim($txt) . "\n\n# Site-specific lines (admin/data/robots-extra.txt)\n" . implode("\n", $add) . "\n";
}
echo $txt;
