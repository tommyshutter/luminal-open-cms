<?php
/**
 * BlogManager 2.0: legacy article migrator.
 *
 * Moves the old BlogManager 1.0 posts (admin/data/articles/<slug>.json) into the 2.0 store
 * (admin/data/BlogManager/posts/<slug>.json), shape per B2's DATA-SHAPE.md.
 *
 * Safety rules (PLAN B5):
 *   - dry run by default; --apply is explicit
 *   - the old files are NEVER modified, moved or deleted (they are the rollback path)
 *   - a tgz backup of admin/data/articles/ is written and verified BEFORE the first post is written
 *   - idempotent: same legacy sha256 = skipped; a post with that slug but a different sha (or no legacy
 *     block) is refused and reported, never overwritten
 *   - a slug already held by ArticleStore (ArticlesManager) is skipped and reported
 *   - body_html is stored UNCHANGED; the sanitizer only runs to report what a render-time filter would do
 *
 * Pure functions, no output; the CLI wrapper (cli/migrate_legacy.php) prints. Written for PHP 8.1+.
 *
 * Developed for & licensed to Brightborn Group for Luminal CMS by Tim Morgan & Morphient AI
 */
declare(strict_types=1);

const LM_RESERVED_SLUGS = ['account', 'api', 'feed', 'series', 'tag', 'author', 'unsubscribe', 'post', 'page', 'sitemap'];

/** Read JSON file to array; null when missing or invalid. */
function lm_read_json(string $file): ?array
{
    $raw = @file_get_contents($file);
    if ($raw === false) return null;
    $d = json_decode($raw, true);
    return is_array($d) ? $d : null;
}

function lm_slugify(string $text): string
{
    $slug = preg_replace('/[^a-z0-9]+/', '-', strtolower(trim($text))) ?? '';
    return trim($slug, '-');
}

function lm_valid_slug(string $slug): bool
{
    return (bool) preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug);
}

/** Legacy "published" truthiness, identical to article.php: !empty(is_published) || !empty(published). */
function lm_is_published(array $rec): bool
{
    $v = $rec['is_published'] ?? ($rec['published'] ?? false);
    if (is_string($v)) $v = !in_array(strtolower(trim($v)), ['', '0', 'false', 'no', 'off'], true);
    return !empty($v);
}

/** Y-m-d (or any leading Y-m-d) at 12:00 site time, ISO 8601. Null when unparsable. */
function lm_noon_iso(string $date, string $tz): ?string
{
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})/', trim($date), $m)) return null;
    if (!checkdate((int)$m[2], (int)$m[3], (int)$m[1])) return null;
    try {
        $dt = new DateTime($m[1] . '-' . $m[2] . '-' . $m[3] . ' 12:00:00', new DateTimeZone($tz));
    } catch (Throwable $e) {
        return null;
    }
    return $dt->format(DateTime::ATOM);
}

/** Slugs held by ArticleStore (ArticlesManager/articles.json, canonical). */
function lm_articlestore_slugs(string $root): array
{
    $out = [];
    $d = lm_read_json($root . '/admin/data/ArticlesManager/articles.json');
    if ($d) {
        foreach ((array)($d['articles'] ?? $d) as $a) {
            if (is_array($a) && !empty($a['slug'])) $out[strtolower((string)$a['slug'])] = true;
        }
    }
    return $out;
}

/** Count elements per tag and class attributes in an HTML fragment (for the sanitizer diff). */
function lm_html_stats(string $html): array
{
    $stats = ['tags' => [], 'classes' => 0, 'imgs' => 0, 'links' => 0, 'text_len' => 0];
    if (trim($html) === '') return $stats;
    $dom = new DOMDocument();
    $prev = libxml_use_internal_errors(true);
    $dom->loadHTML('<?xml encoding="UTF-8"><div id="lm-root">' . $html . '</div>',
        LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
    libxml_clear_errors();
    libxml_use_internal_errors($prev);
    $xp = new DOMXPath($dom);
    foreach ($xp->query('//*[@id="lm-root"]//*') as $el) {
        $t = strtolower($el->nodeName);
        $stats['tags'][$t] = ($stats['tags'][$t] ?? 0) + 1;
        if ($el instanceof DOMElement && $el->hasAttribute('class')) $stats['classes']++;
        if ($t === 'img') $stats['imgs']++;
        if ($t === 'a') $stats['links']++;
    }
    $root = $xp->query('//*[@id="lm-root"]')->item(0);
    $stats['text_len'] = $root ? strlen(preg_replace('/\s+/', '', $root->textContent) ?? '') : 0;
    return $stats;
}

/**
 * What the render-time sanitizer would do to this body.
 *   default mode (classes dropped) vs keep_classes mode (what a legacy_markup post renders with).
 * Returns counts only; nothing is stored.
 */
function lm_sanitizer_diff(string $html): array
{
    $san = function_exists('sb_sanitize_body_html') ? 'sb_sanitize_body_html' : 'lm_sanitize_body_html';
    $orig = lm_html_stats($html);
    $plain = lm_html_stats($san($html));
    $kept  = lm_html_stats($san($html, ['keep_classes' => true]));
    $lost = function (array $a, array $b): array {
        $d = [];
        foreach ($a['tags'] as $t => $n) {
            $m = $b['tags'][$t] ?? 0;
            if ($m < $n) $d[$t] = $n - $m;
        }
        return $d;
    };
    return [
        'classes_original'        => $orig['classes'],
        'classes_lost_default'    => $orig['classes'] - $plain['classes'],   // what would vanish WITHOUT legacy_markup
        'classes_lost_keep'       => $orig['classes'] - $kept['classes'],     // what vanishes WITH legacy_markup (want 0)
        'elements_lost_keep'      => $lost($orig, $kept),                     // tags removed even with classes kept
        'imgs_original'           => $orig['imgs'],
        'imgs_lost_keep'          => $orig['imgs'] - $kept['imgs'],
        'links_lost_keep'         => $orig['links'] - $kept['links'],
        'text_chars_lost_keep'    => $orig['text_len'] - $kept['text_len'],
    ];
}

/** Build the 2.0 post record from one legacy record. Returns [post|null, warnings[]]. */
function lm_build_post(array $rec, string $srcRel, string $sha, string $tz, string $now): array
{
    $warn = [];
    $slug = (string)($rec['slug'] ?? '');

    $date = (string)($rec['published_date'] ?? ($rec['date'] ?? ''));
    $iso = lm_noon_iso($date, $tz);
    if ($iso === null) {
        $warn[] = 'unparsable published_date "' . $date . '"; used migration time';
        $iso = $now;
    }

    $tags = [];
    foreach ((array)($rec['tags'] ?? []) as $t) {
        if (is_scalar($t) && ($s = lm_slugify((string)$t)) !== '') $tags[] = $s;
    }
    $category = trim((string)($rec['category'] ?? ''));
    if ($category !== '') {
        $c = lm_slugify($category);
        if ($c !== '') array_unshift($tags, $c);   // PLAN: category + first entry of tags
    }
    $tags = array_values(array_unique($tags));

    $desc = (string)($rec['meta_description'] ?? '');
    $hero = (string)($rec['hero_image_url'] ?? ($rec['hero_image'] ?? ''));
    $excerpt = (string)($rec['excerpt'] ?? '');
    if (trim($excerpt) === '') $excerpt = $desc;

    $post = [
        'slug'           => $slug,
        'slug_locked'    => true,
        'title'          => (string)($rec['title'] ?? ''),
        'excerpt'        => $excerpt,
        'body_html'      => (string)($rec['body_html'] ?? ''),      // UNCHANGED
        'status'         => lm_is_published($rec) ? 'published' : 'draft',
        'access_tier'    => 'open',
        'series_key'     => null,
        'series_order'   => null,
        'tags'           => $tags,
        'category'       => $category,
        'author'         => (string)($rec['author'] ?? ''),
        'author_id'      => null,
        'featured_image' => $hero,
        'seo'            => [
            'meta_title'       => '',
            'meta_description' => $desc,
            'og_image'         => $hero,
            'canonical_url'    => '',
        ],
        'preview_token'  => '',
        'appearance'     => ['enabled' => false],
        'allow_comments' => null,
        'publish_at'     => null,
        'published_at'   => $iso,
        'created_at'     => $iso,
        'updated_at'     => $now,
        'subscribers_notified_at' => null,
        'legacy_markup'  => true,
        'legacy'         => [
            'source'      => $srcRel,
            'sha256'      => $sha,
            'migrated_at' => $now,
            'record'      => $rec,
        ],
    ];
    if (trim($post['title']) === '') $warn[] = 'empty title';
    if (trim($post['body_html']) === '') $warn[] = 'empty body_html';
    return [$post, $warn];
}

/**
 * Plan (and optionally apply) the migration.
 *
 * $opts: apply(bool), tz(string), now(string ISO), engine(string|null path to SiteBlogFunctions.php),
 *        stamp(string for the backup name)
 * Returns a report array; ['ok'=>false,'error'=>...] on a hard stop.
 */
function lm_run(string $root, array $opts = []): array
{
    $apply = !empty($opts['apply']);
    $tz    = (string)($opts['tz'] ?? 'America/New_York');
    $now   = (string)($opts['now'] ?? (new DateTime('now', new DateTimeZone('UTC')))->format(DateTime::ATOM));
    $stamp = (string)($opts['stamp'] ?? gmdate('Ymd-His'));

    $root = rtrim($root, '/');
    $rep = ['ok' => true, 'root' => $root, 'mode' => $apply ? 'apply' : 'dry-run', 'tz' => $tz,
            'legacy_total' => 0, 'rows' => [], 'counts' => [], 'backup' => null, 'index' => null, 'notes' => []];

    if (!is_dir($root . '/admin/data')) return ['ok' => false, 'error' => 'not a site root (no admin/data): ' . $root] + $rep;
    $legacyDir = $root . '/admin/data/articles';
    $files = is_dir($legacyDir) ? (glob($legacyDir . '/*.json') ?: []) : [];
    sort($files);
    $rep['legacy_total'] = count($files);
    if (!$files) {
        $rep['notes'][] = 'nothing to migrate (admin/data/articles missing or empty)';
        $rep['nothing'] = true;
        return $rep;
    }

    $newDir  = $root . '/admin/data/BlogManager';
    $postDir = $newDir . '/posts';
    $store   = lm_articlestore_slugs($root);

    // Hash every legacy file before anything else; re-checked at the end to prove they were untouched.
    $before = [];
    foreach ($files as $f) $before[$f] = hash_file('sha256', $f);

    $plan = [];
    foreach ($files as $f) {
        $base = basename($f, '.json');
        $row = ['file' => basename($f), 'slug' => $base, 'action' => '', 'warnings' => [], 'sanitizer' => null];
        $rec = lm_read_json($f);
        if ($rec === null) { $row['action'] = 'skip-invalid-json'; $rep['rows'][] = $row; continue; }
        $slug = (string)($rec['slug'] ?? $base);
        $row['slug'] = $slug;
        if ($slug !== $base) $row['warnings'][] = 'slug "' . $slug . '" differs from filename "' . $base . '"; filename wins for the lookup but the record slug is migrated only when equal';
        if ($slug !== $base)              { $row['action'] = 'skip-slug-mismatch'; }
        elseif (!lm_valid_slug($slug))    { $row['action'] = 'skip-invalid-slug'; $row['warnings'][] = 'slug is not lowercase a-z0-9 and hyphens; changing it would change the URL, so it is left on the legacy path'; }
        elseif (in_array($slug, LM_RESERVED_SLUGS, true)) { $row['action'] = 'skip-reserved-slug'; }
        elseif (isset($store[$slug]))     { $row['action'] = 'skip-articlestore'; $row['warnings'][] = 'slug already in ArticleStore (ArticlesManager); that store is read first, so the legacy file is never reached'; }
        else {
            $sha = $before[$f];
            $target = $postDir . '/' . $slug . '.json';
            $existing = is_file($target) ? lm_read_json($target) : null;
            if (is_file($target)) {
                if ($existing && ($existing['legacy']['sha256'] ?? '') === $sha) $row['action'] = 'skip-identical';
                else $row['action'] = 'refuse-differs';
                if ($row['action'] === 'refuse-differs') $row['warnings'][] = 'a post with this slug already exists with a different (or no) legacy sha256; not overwritten';
            } else {
                $row['action'] = 'create';
            }
            if ($row['action'] === 'create') {
                [$post, $w] = lm_build_post($rec, 'admin/data/articles/' . basename($f), $sha, $tz, $now);
                $row['warnings'] = array_merge($row['warnings'], $w);
                $plan[$slug] = $post;
            }
            $row['sanitizer'] = lm_sanitizer_diff((string)($rec['body_html'] ?? ''));
        }
        $rep['rows'][] = $row;
    }

    $c = [];
    foreach ($rep['rows'] as $r) $c[$r['action']] = ($c[$r['action']] ?? 0) + 1;
    ksort($c);
    $rep['counts'] = $c;
    $rep['would_create'] = count($plan);

    if (!$apply) return $rep;

    // ---- apply ----
    if (!$plan) { $rep['notes'][] = 'nothing to create'; }
    else {
        // 1. backup first, verified
        $bk = lm_backup($legacyDir, $newDir, $stamp, count($files));
        $rep['backup'] = $bk;
        if (empty($bk['ok'])) { $rep['ok'] = false; $rep['error'] = 'backup failed: ' . ($bk['error'] ?? '?') . '; nothing written'; return $rep; }
        // 2. posts
        if (!is_dir($postDir) && !@mkdir($postDir, 0775, true)) { $rep['ok'] = false; $rep['error'] = 'cannot create ' . $postDir; return $rep; }
        $written = 0;
        foreach ($plan as $slug => $post) {
            $json = json_encode($post, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $tmp = $postDir . '/.' . $slug . '.json.tmp';
            if ($json === false || file_put_contents($tmp, $json, LOCK_EX) === false || !@rename($tmp, $postDir . '/' . $slug . '.json')) {
                @unlink($tmp);
                $rep['ok'] = false; $rep['error'] = 'write failed for ' . $slug . ' after ' . $written . ' posts';
                return $rep;
            }
            @chmod($postDir . '/' . $slug . '.json', 0664);
            $written++;
        }
        $rep['written'] = $written;
    }
    // 3. index (always rebuilt on apply, also when a previous run was interrupted)
    if (is_dir($postDir)) $rep['index'] = lm_rebuild_index($root, $opts['engine'] ?? null);

    // 4. the legacy files must be byte-identical
    $changed = [];
    foreach ($before as $f => $h) if (!is_file($f) || hash_file('sha256', $f) !== $h) $changed[] = basename($f);
    $rep['legacy_untouched'] = !$changed && count(glob($legacyDir . '/*.json') ?: []) === count($files);
    if ($changed) { $rep['ok'] = false; $rep['error'] = 'LEGACY FILES CHANGED: ' . implode(',', $changed); }
    return $rep;
}

/** tgz of admin/data/articles/ into admin/data/BlogManager/_backup-legacy-<stamp>.tgz; verified by listing it back. */
function lm_backup(string $legacyDir, string $newDir, string $stamp, int $expectFiles): array
{
    if (!is_dir($newDir) && !@mkdir($newDir, 0775, true)) return ['ok' => false, 'error' => 'cannot create ' . $newDir];
    $tgz = $newDir . '/_backup-legacy-' . $stamp . '.tgz';
    $tar = $newDir . '/_backup-legacy-' . $stamp . '.tar';
    try {
        @unlink($tar);
        $p = new PharData($tar);
        $p->buildFromDirectory(dirname($legacyDir, 1), '#^' . preg_quote(rtrim($legacyDir, '/'), '#') . '/#');
        $p->compress(Phar::GZ, 'tgz');
        unset($p);
        @unlink($tar);
        // verify: reopen and count *.json entries
        $v = new PharData($tgz);
        $n = 0;
        foreach (new RecursiveIteratorIterator($v) as $e) if (substr((string)$e->getFilename(), -5) === '.json') $n++;
        unset($v);
    } catch (Throwable $e) {
        @unlink($tar);
        return ['ok' => false, 'error' => $e->getMessage()];
    }
    if ($n !== $expectFiles) return ['ok' => false, 'error' => "archive lists $n files, expected $expectFiles", 'file' => $tgz];
    @chmod($tgz, 0640);
    return ['ok' => true, 'file' => $tgz, 'files' => $n, 'bytes' => (int)@filesize($tgz), 'sha256' => hash_file('sha256', $tgz)];
}

/**
 * Rebuild posts/index.json. Prefers the engine's sb_rebuild_post_index() when the engine file is given and loads;
 * otherwise writes the shape from DATA-SHAPE.md itself. Returns ['via'=>..., 'count'=>n].
 */
function lm_rebuild_index(string $root, ?string $enginePath = null): array
{
    if ($enginePath && is_file($enginePath)) {
        $GLOBALS['SB_DATA_DIR'] = $root . '/admin/data/BlogManager';
        try {
            require_once $enginePath;
            if (function_exists('sb_rebuild_post_index')) {
                $idx = sb_rebuild_post_index();
                return ['via' => 'engine', 'count' => count($idx)];
            }
        } catch (Throwable $e) {
            // fall through to the built-in writer
        }
    }
    $dir = $root . '/admin/data/BlogManager/posts';
    $index = [];
    foreach (glob($dir . '/*.json') ?: [] as $f) {
        if (basename($f) === 'index.json') continue;
        $d = lm_read_json($f);
        if (!$d || !isset($d['slug'])) continue;
        $index[] = [
            'slug' => $d['slug'], 'title' => $d['title'] ?? '', 'excerpt' => $d['excerpt'] ?? '',
            'status' => $d['status'] ?? 'draft', 'access_tier' => $d['access_tier'] ?? 'open',
            'series_key' => $d['series_key'] ?? null, 'series_order' => $d['series_order'] ?? null,
            'tags' => $d['tags'] ?? [], 'category' => $d['category'] ?? '', 'author' => $d['author'] ?? '',
            'author_id' => $d['author_id'] ?? null, 'featured_image' => $d['featured_image'] ?? '',
            'publish_at' => $d['publish_at'] ?? null, 'published_at' => $d['published_at'] ?? null,
            'updated_at' => $d['updated_at'] ?? null,
        ];
    }
    usort($index, fn($a, $b) => strcmp((string)($b['published_at'] ?? $b['updated_at'] ?? ''), (string)($a['published_at'] ?? $a['updated_at'] ?? '')));
    $tmp = $dir . '/.index.json.tmp';
    file_put_contents($tmp, json_encode($index, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), LOCK_EX);
    @rename($tmp, $dir . '/index.json');
    @chmod($dir . '/index.json', 0664);
    return ['via' => 'builtin', 'count' => count($index)];
}
