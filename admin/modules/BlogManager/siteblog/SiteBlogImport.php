<?php
/**
 * Morphient AI Platform Manager v1.1.0
 * Copyright 2026 Morphient AI. Included in Luminal Open by special permission: you may use, change and share this file as part of Luminal Open. No other rights are granted.
 *
 * Module: SiteBlog v1.1.0
 * File: SiteBlogImport.php
 *
 * Developed for & licensed to Brightborn Group for Luminal CMS by Tim Morgan & Morphient AI
 *
 * Ported to Luminal CMS. Luminal changes (marked "Luminal:"): runs inside the request (no
 * exec / systemd-run worker), dirs created on write only, side-load hardened (IP pinned with
 * CURLOPT_RESOLVE, every redirect hop checked by hand, CGNAT ranges blocked), images re-encoded
 * through GD into media/images/blog/posts, imported slugs never take a reserved or ArticlesManager address.
 */
/**
 * SiteBlog content importer (BL-50).
 *
 * One pipeline, per-format adapters:
 *   upload -> sb_import_detect_format() -> adapter.parse() -> IR
 *          -> per post: sb_gutenberg_strip() -> sb_sanitize_body_html()
 *                     -> (opt) sb_rewrite_body_images() via sb_sideload_image()
 *                     -> array_merge(sb_default_post(), mapped) -> sb_save_post()
 *
 * Required only by SiteBlogApi.php and cli/siteblog_import_worker.php — never
 * by a public page — so the adapter code and its DOM/Zip/XMLReader use isn't
 * loaded on every blog hit. Depends on SiteBlogFunctions.php (already loaded
 * by both consumers).
 *
 * Prefix: sb_import_
 */
declare(strict_types=1);

/* ══════════════════════════════════════════════════════════════════════
 * Paths
 * ═══════════════════════════════════════════════════════════════════ */

function sb_import_jobs_dir(): string
{
    return sb_ensure_dir(sb_get_data_dir() . '/import-jobs');   // Luminal: only import paths call this (writes)
}

function sb_import_tmp_dir(): string
{
    return sb_ensure_dir(sb_get_data_dir() . '/import-jobs/tmp');
}

/* ══════════════════════════════════════════════════════════════════════
 * Adapter registry
 *
 * An adapter is a plain array:
 *   [
 *     'label'  => 'WordPress (WXR / eXtended RSS)',
 *     'ext'    => ['xml', 'wxr'],           // lowercased extensions it may carry
 *     'detect' => fn(string $path): bool,   // peek the file, claim it or not
 *     'parse'  => fn(string $path, array $opts): array,  // -> IR; throws on fatal
 *   ]
 *
 * Each lib/import/*.php calls sb_import_register() at include time.
 * ═══════════════════════════════════════════════════════════════════ */

function sb_import_register(string $format, array $adapter): void
{
    $GLOBALS['_sb_import_adapters'][$format] = $adapter;
}

function sb_import_adapters(): array
{
    if (!isset($GLOBALS['_sb_import_adapters'])) {
        $GLOBALS['_sb_import_adapters'] = [];
        foreach (glob(__DIR__ . '/lib/import/*.php') ?: [] as $f) {
            require_once $f;
        }
    }
    return $GLOBALS['_sb_import_adapters'];
}

/**
 * Which adapter, if any, claims this file. Tries each adapter's detect()
 * first (content sniff), then falls back to matching the file extension
 * against a single unambiguous adapter. null = unknown.
 */
function sb_import_detect_format(string $path, string $filename): ?string
{
    $adapters = sb_import_adapters();

    foreach ($adapters as $format => $a) {
        try {
            if (!empty($a['detect']) && ($a['detect'])($path) === true) {
                return $format;
            }
        } catch (\Throwable $e) {
            // A detector that blows up just doesn't claim the file.
        }
    }

    $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
    if ($ext !== '') {
        $byExt = [];
        foreach ($adapters as $format => $a) {
            if (in_array($ext, $a['ext'] ?? [], true)) {
                $byExt[] = $format;
            }
        }
        if (count($byExt) === 1) {
            return $byExt[0];
        }
    }

    return null;
}

/** Union of every adapter's declared extensions (for the upload accept filter). */
function sb_import_accepted_exts(): array
{
    $exts = [];
    foreach (sb_import_adapters() as $a) {
        foreach ($a['ext'] ?? [] as $e) { $exts[strtolower($e)] = true; }
    }
    return array_keys($exts);
}

/* ══════════════════════════════════════════════════════════════════════
 * Config keys (merged into the flat config.json bag, like the widget/layout keys)
 * ═══════════════════════════════════════════════════════════════════ */

function sb_import_config_keys(): array
{
    return ['import_sideload_default', 'import_image_max_bytes', 'import_default_as_draft'];
}

function sb_import_config(): array
{
    $c = sb_get_config();
    return [
        'import_sideload_default' => (bool) ($c['import_sideload_default'] ?? true),
        'import_image_max_bytes'  => max(1048576, min(20971520, (int) ($c['import_image_max_bytes'] ?? 8388608))),
        'import_default_as_draft' => (bool) ($c['import_default_as_draft'] ?? false),
    ];
}

/* ══════════════════════════════════════════════════════════════════════
 * Job file
 * ═══════════════════════════════════════════════════════════════════ */

function sb_import_job_path(string $id): string
{
    return sb_import_jobs_dir() . '/' . $id . '.json';
}

function sb_import_load_job(string $id): ?array
{
    if (!preg_match('/^[a-f0-9]{16}$/', $id)) return null;
    $f = sb_import_job_path($id);
    if (!is_file($f)) return null;
    $data = json_decode((string) file_get_contents($f), true);
    return is_array($data) ? $data : null;
}

function sb_import_write_job(array $job): bool
{
    $id = (string) ($job['id'] ?? '');
    if (!preg_match('/^[a-f0-9]{16}$/', $id)) return false;
    return sb_write_json(sb_import_job_path($id), $job);   // Luminal: atomic
}

/** Is any import job currently mid-run? Used as a cheap concurrency lock. */
function sb_import_job_running(): bool
{
    foreach (glob(sb_import_jobs_dir() . '/*.json') ?: [] as $f) {
        $j = json_decode((string) file_get_contents($f), true);
        if (is_array($j) && in_array($j['status'] ?? '', ['queued', 'running'], true)) {
            return true;
        }
    }
    return false;
}

/** Recent jobs, newest first, for the history list. */
function sb_import_recent_jobs(int $limit = 20): array
{
    $files = glob(sb_import_jobs_dir() . '/*.json') ?: [];
    usort($files, fn($a, $b) => filemtime($b) <=> filemtime($a));
    $out = [];
    foreach (array_slice($files, 0, $limit) as $f) {
        $j = json_decode((string) file_get_contents($f), true);
        if (!is_array($j)) continue;
        $out[] = [
            'id'         => $j['id'] ?? '',
            'format'     => $j['format'] ?? '',
            'status'     => $j['status'] ?? '',
            'total'      => $j['total'] ?? 0,
            'created'    => $j['created'] ?? 0,
            'updated'    => $j['updated'] ?? 0,
            'skipped'    => $j['skipped'] ?? 0,
            'failed'     => $j['failed'] ?? 0,
            'started_at' => $j['started_at'] ?? null,
            'finished_at'=> $j['finished_at'] ?? null,
        ];
    }
    return $out;
}

/* ══════════════════════════════════════════════════════════════════════
 * Analyze (preview) — parse + count, no writes
 * ═══════════════════════════════════════════════════════════════════ */

function sb_import_analyze(string $path, string $format): array
{
    $adapters = sb_import_adapters();
    if (!isset($adapters[$format])) {
        return ['ok' => false, 'error' => "Unknown import format: $format"];
    }

    try {
        $ir = ($adapters[$format]['parse'])($path, ['analyze' => true]);
    } catch (\Throwable $e) {
        return ['ok' => false, 'error' => $e->getMessage()];
    }

    $posts   = $ir['posts'] ?? [];
    $preview = [];
    $new = 0; $overwrite = 0; $remoteImg = 0;

    foreach ($posts as $p) {
        $slug   = sb_slugify(($p['slug'] ?? '') !== '' ? (string) $p['slug'] : (string) ($p['title'] ?? ''));
        $exists = $slug !== '' && is_file(sb_posts_dir() . '/' . $slug . '.json');
        $exists ? $overwrite++ : $new++;

        $imgCount = preg_match_all('/<img\b[^>]*\bsrc\s*=\s*["\']https?:/i', (string) ($p['body_html'] ?? ''));
        if (!empty($p['featured_image']) && preg_match('#^https?://#i', (string) $p['featured_image'])) {
            $imgCount++;
        }
        $remoteImg += $imgCount;

        if (count($preview) < 500) {
            $preview[] = [
                'slug'        => $slug,
                'title'       => (string) ($p['title'] ?? '(untitled)'),
                'status'      => (string) ($p['status'] ?? 'draft'),
                'exists'      => $exists,
                'image_count' => $imgCount,
            ];
        }
    }

    return [
        'ok'      => true,
        'format'  => $format,
        'label'   => $adapters[$format]['label'] ?? $format,
        'summary' => [
            'total'         => count($posts),
            'new'           => $new,
            'overwrite'     => $overwrite,
            'authors'       => count($ir['authors'] ?? []),
            'series'        => count($ir['series'] ?? []),
            'images_remote' => $remoteImg,
            'warnings'      => array_values($ir['warnings'] ?? []),
        ],
        'preview' => $preview,
    ];
}

/* ══════════════════════════════════════════════════════════════════════
 * Run — the write loop, shared by the CLI worker
 * ═══════════════════════════════════════════════════════════════════ */

/**
 * @param array         $opts       mode ('skip'|'overwrite'), sideload_images (bool),
 *                                  as_draft (bool)
 * @param callable|null  $onProgress fn(int $done, int $total, array $entry): void
 * @return array  aggregate counters + posts[] + warnings[]
 */
function sb_import_run(string $path, string $format, array $opts, ?callable $onProgress = null): array
{
    $adapters = sb_import_adapters();
    if (!isset($adapters[$format])) {
        throw new \RuntimeException("Unknown import format: $format");
    }

    $mode     = ($opts['mode'] ?? 'skip') === 'overwrite' ? 'overwrite' : 'skip';
    $raw      = !empty($adapters[$format]['raw']);   // native backup — bodies already clean, assets local
    $sideload = !$raw && !empty($opts['sideload_images']);
    $asDraft  = !empty($opts['as_draft']);

    $ir       = ($adapters[$format]['parse'])($path, []);
    $warnings = array_values($ir['warnings'] ?? []);

    // Authors -> upsert, build key => id map + key => display-name map.
    $authorId   = [];
    $authorName = [];
    $authorsUpserted = 0;
    foreach ($ir['authors'] ?? [] as $a) {
        $name = trim((string) ($a['name'] ?? ''));
        if ($name === '') continue;
        $authorName[$a['key'] ?? $name] = $name;
        $res = sb_save_author([
            'key'   => (string) ($a['key'] ?? ''),
            'name'  => $name,
            'email' => (string) ($a['email'] ?? ''),
            'bio'   => (string) ($a['bio'] ?? ''),
            'role'  => (string) ($a['role'] ?? ''),
            'type'  => 'person',
        ]);
        if (!empty($res['ok']) && !empty($res['author']['id'])) {
            $authorId[$a['key'] ?? $name] = $res['author']['id'];
            if (!empty($res['is_new'])) $authorsUpserted++;
        }
    }

    // Series -> upsert.
    $seriesUpserted = 0;
    foreach ($ir['series'] ?? [] as $s) {
        if (trim((string) ($s['title'] ?? '')) === '') continue;
        $res = sb_save_series([
            'key'   => (string) ($s['key'] ?? ''),
            'title' => (string) $s['title'],
            'type'  => ($s['type'] ?? 'blog-series') === 'course' ? 'course' : 'blog-series',
        ]);
        if (!empty($res['ok'])) $seriesUpserted++;
    }

    // Media de-dupe cache for this run.
    $mediaCache = [];
    $resolve = function (string $url) use ($sideload, &$mediaCache): ?string {
        if (!$sideload) return null;
        if (isset($mediaCache[$url])) return $mediaCache[$url] ?: null;
        $r = sb_sideload_image($url);
        $mediaCache[$url] = !empty($r['ok']) ? $r['path'] : '';
        return $mediaCache[$url] ?: null;
    };

    $posts = $ir['posts'] ?? [];
    $total = count($posts);
    $agg   = [
        'total' => $total, 'done' => 0,
        'created' => 0, 'updated' => 0, 'skipped' => 0, 'failed' => 0,
        'authors_upserted' => $authorsUpserted, 'series_upserted' => $seriesUpserted,
        'warnings' => $warnings, 'posts' => [],
    ];

    foreach ($posts as $i => $p) {
        $slug = sb_slugify(($p['slug'] ?? '') !== '' ? (string) $p['slug'] : (string) ($p['title'] ?? ''));
        if ($slug === '') $slug = 'imported-post-' . ($i + 1);
        $exists = is_file(sb_posts_dir() . '/' . $slug . '.json');
        /* Luminal: /blog/<slug> is shared. A reserved slug or one ArticlesManager holds gets a new address. */
        if (!$exists && bm_slug_problem($slug) !== '') {
            $was = $slug;
            $slug = sb_unique_slug($slug);
            $agg['warnings'][] = 'The post "' . (string) ($p['title'] ?? $was) . '" was given the address /blog/' . $slug . ' because /blog/' . $was . ' is already used on this site.';
        }

        $entry = [
            'slug'                 => $slug,
            'title'                => (string) ($p['title'] ?? '(untitled)'),
            'source_id'            => (string) ($p['source_id'] ?? ''),
            'result'               => '',
            'image_errors'         => [],
            'featured_image_error' => null,
            'note'                 => null,
        ];

        if ($exists && $mode === 'skip') {
            $entry['result'] = 'skipped';
            $agg['skipped']++;
            $agg['done'] = $i + 1;
            $agg['posts'][] = $entry;
            if ($onProgress) $onProgress($i + 1, $total, $entry);
            continue;
        }

        $status = (string) ($p['status'] ?? 'draft');
        if ($asDraft) $status = 'draft';

        if ($raw) {
            // Native backup — the record is already a full, clean post. Take it
            // as-is; only slug / status / lock are (re)asserted.
            $post = array_merge(sb_default_post(), $p, [
                'slug'        => $slug,
                'status'      => $status,
                'slug_locked' => true,
                'created_at'  => (string) ($p['created_at'] ?? '') ?: sb_now(),
            ]);
            unset($post['source_id'], $post['author_key']);
            $post['preview_token'] = '';   // Luminal: never carry another site's preview link
        } else {
            // Body: gutenberg-strip -> sanitise -> (opt) side-load images.
            $bodyWarnings = [];
            $body = sb_gutenberg_strip((string) ($p['body_html'] ?? ''), $bodyWarnings);
            $body = sb_sanitize_body_html($body);
            foreach ($bodyWarnings as $w) {
                if (!in_array($w, $agg['warnings'], true)) $agg['warnings'][] = $w;
            }

            if ($sideload) {
                $rw = sb_rewrite_body_images($body, $resolve);
                $body = $rw['html'];
                $entry['image_errors'] = $rw['errors'];
            }

            $featured = (string) ($p['featured_image'] ?? '');
            if ($sideload && $featured !== '' && preg_match('#^https?://#i', $featured)) {
                $local = $resolve($featured);
                if ($local !== null) {
                    $featured = $local;
                } else {
                    $entry['featured_image_error'] = $featured;
                    $featured = '';
                }
            }

            $tier = (string) ($p['access_tier'] ?? 'open');
            $tier = sb_tier_save($tier);   // Luminal round 2: no paid tier ("paid" imports as members/free)

            $post = array_merge(sb_default_post(), [
                'slug'           => $slug,
                'title'          => (string) ($p['title'] ?? ''),
                'excerpt'        => (string) ($p['excerpt'] ?? ''),
                'body_html'      => $body,
                'status'         => $status,
                'access_tier'    => $tier,
                'seo'            => is_array($p['seo'] ?? null) ? $p['seo'] : sb_default_post()['seo'],
                'tags'           => array_values(array_unique(array_map('strval', $p['tags'] ?? []))),
                'author'         => $authorName[$p['author_key'] ?? ''] ?? (string) ($p['author'] ?? ''),
                'author_id'      => $authorId[$p['author_key'] ?? ''] ?? null,
                'featured_image' => $featured,
                'series_key'     => $p['series_key'] ?? null,
                'series_order'   => $p['series_order'] ?? null,
                'created_at'     => (string) ($p['created_at'] ?? '') ?: sb_now(),
                'published_at'   => $status === 'published' ? ((string) ($p['published_at'] ?? '') ?: sb_now()) : null,
                'slug_locked'    => true,
            ]);
        }

        $res = sb_save_post($post, true);   // skipIndex — one rebuild at the end
        if (!empty($res['ok'])) {
            $entry['result'] = $exists ? 'updated' : 'created';
            $exists ? $agg['updated']++ : $agg['created']++;
        } else {
            $entry['result'] = 'failed';
            $entry['note']   = $res['error'] ?? 'unknown error';
            $agg['failed']++;
        }

        $agg['done'] = $i + 1;
        $agg['posts'][] = $entry;
        if ($onProgress) $onProgress($i + 1, $total, $entry);
    }

    sb_rebuild_post_index();
    return $agg;
}

/* ══════════════════════════════════════════════════════════════════════
 * Media side-loading
 * ═══════════════════════════════════════════════════════════════════ */

/**
 * Luminal: is this IP somewhere an import must never reach? Loopback, private, link-local (cloud metadata
 * 169.254.169.254), reserved, multicast, and 100.64.0.0/10 (CGNAT), IPv4 and IPv6.
 */
function sb_import_ip_blocked(string $ip): bool
{
    if (!filter_var($ip, FILTER_VALIDATE_IP)) return true;
    if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) return true;
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
        $n = ip2long($ip);
        foreach ([['100.64.0.0', 10], ['198.18.0.0', 15], ['224.0.0.0', 4], ['0.0.0.0', 8], ['192.0.0.0', 24]] as [$net, $bits]) {
            $mask = -1 << (32 - $bits);
            if (($n & $mask) === (ip2long($net) & $mask)) return true;
        }
        return false;
    }
    $lc = strtolower($ip);
    if ($lc === '::' || $lc === '::1') return true;
    if (preg_match('/^(fe[89ab]|fc|fd|ff)/', $lc)) return true;                  // link-local, unique-local, multicast
    if (preg_match('/^::ffff:(\d+\.\d+\.\d+\.\d+)$/', $lc, $m)) return sb_import_ip_blocked($m[1]);   // IPv4-mapped
    return false;
}

/** Resolve a host once; [] when it does not resolve or ANY address is blocked (no mixed answers). */
function sb_import_resolve(string $host): array
{
    $host = strtolower(trim($host, "[] \t"));
    if ($host === '') return [];
    if (filter_var($host, FILTER_VALIDATE_IP)) return sb_import_ip_blocked($host) ? [] : [$host];
    $resolver = $GLOBALS['SB_TEST_RESOLVER'] ?? null;   // tests only
    $ips = is_callable($resolver) ? (array) $resolver($host) : [];
    if (!is_callable($resolver)) {
        $ips = @gethostbynamel($host) ?: [];
        foreach ((@dns_get_record($host, DNS_AAAA) ?: []) as $r) if (!empty($r['ipv6'])) $ips[] = $r['ipv6'];
    }
    if (!$ips) return [];
    foreach ($ips as $ip) if (sb_import_ip_blocked((string) $ip)) return [];
    return array_values(array_unique($ips));
}

/** Kept for callers of the original name: true = refuse. */
function sb_import_host_blocked(string $host): bool
{
    return sb_import_resolve($host) === [];
}

/**
 * Download a remote image into media/images/blog/posts/, re-encode and downscale it, return its local web
 * path. Never throws.
 *
 * Luminal: the address is resolved ONCE and curl is pinned to that IP (CURLOPT_RESOLVE), so a DNS answer
 * cannot change between the check and the fetch; redirects are followed by hand (max 3), and every hop is
 * resolved, checked and pinned the same way. Size is capped while downloading.
 *
 * @return array ['ok'=>bool, 'path'=>string, 'filename'=>string, 'error'=>?string]
 */
function sb_sideload_image(string $url, array $opts = []): array
{
    $fail = fn(string $m) => ['ok' => false, 'path' => '', 'filename' => '', 'error' => $m];
    $url = trim($url);
    if (!preg_match('#^https?://#i', $url)) return $fail('unsupported scheme');
    if (!function_exists('curl_init')) return $fail('curl unavailable');

    $cfg      = sb_import_config();
    $maxBytes = (int) ($opts['max_bytes'] ?? $cfg['import_image_max_bytes']);
    $timeout  = (int) ($opts['timeout'] ?? 15);
    $fetch    = $GLOBALS['SB_TEST_FETCH'] ?? null;   // tests only: fn(url, ip) => [code, headers[], body]

    $tmp = tempnam(sys_get_temp_dir(), 'sbimg_');
    for ($hop = 0; $hop <= 3; $hop++) {
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = (string) ($parts['host'] ?? '');
        if (!in_array($scheme, ['http', 'https'], true) || $host === '') { @unlink($tmp); return $fail('unsupported address'); }
        $port = (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
        $ips = sb_import_resolve($host);
        if (!$ips) { @unlink($tmp); return $fail($hop ? 'redirected to blocked host' : 'blocked host'); }
        $ip = $ips[0];

        if (is_callable($fetch)) {
            [$code, $headers, $body] = $fetch($url, $ip);
            if (strlen((string) $body) > $maxBytes) { @unlink($tmp); return $fail('exceeds size limit'); }
            file_put_contents($tmp, (string) $body);
            $location = (string) ($headers['location'] ?? '');
        } else {
            $fh = @fopen($tmp, 'wb');
            if (!$fh) { @unlink($tmp); return $fail('temp file'); }
            $location = '';
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_FILE            => $fh,
                CURLOPT_RESOLVE         => [$host . ':' . $port . ':' . (str_contains($ip, ':') ? '[' . $ip . ']' : $ip)],
                CURLOPT_TIMEOUT         => $timeout,
                CURLOPT_CONNECTTIMEOUT  => 5,
                CURLOPT_FOLLOWLOCATION  => false,
                CURLOPT_PROTOCOLS       => CURLPROTO_HTTP | CURLPROTO_HTTPS,
                CURLOPT_USERAGENT       => 'Luminal-Blog-Importer/2.0',
                CURLOPT_NOPROGRESS      => false,
                CURLOPT_PROGRESSFUNCTION => function ($ch, $dlTotal, $dlNow) use ($maxBytes) {
                    return ($dlNow > $maxBytes || $dlTotal > $maxBytes) ? 1 : 0;
                },
                CURLOPT_HEADERFUNCTION  => function ($ch, $line) use (&$location) {
                    if (stripos($line, 'location:') === 0) $location = trim(substr($line, 9));
                    return strlen($line);
                },
            ]);
            $ok   = curl_exec($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $err  = curl_error($ch);
            curl_close($ch);
            fclose($fh);
            if ($ok === false) { @unlink($tmp); return $fail($err !== '' ? $err : 'download failed'); }
        }
        if ($code >= 300 && $code < 400 && $location !== '') {
            $url = preg_match('#^https?://#i', $location) ? $location
                 : ($scheme . '://' . $host . (isset($parts['port']) ? ':' . $port : '') . '/' . ltrim($location, '/'));
            continue;
        }
        if ($code >= 400 || $code === 0) { @unlink($tmp); return $fail('HTTP ' . $code); }
        break;
    }
    if ($hop > 3) { @unlink($tmp); return $fail('too many redirects'); }
    clearstatcache(true, $tmp);
    if (!is_file($tmp) || filesize($tmp) === 0) { @unlink($tmp); return $fail('empty response'); }
    if (filesize($tmp) > $maxBytes) { @unlink($tmp); return $fail('exceeds size limit'); }

    $stored = sb_store_image_file($tmp, 'post');
    @unlink($tmp);
    if (!$stored['ok']) return $fail($stored['error']);
    return ['ok' => true, 'path' => $stored['url'], 'filename' => basename($stored['url']), 'error' => null];
}

/**
 * Luminal: store a local image file as a public blog image: real type by getimagesize (JPG/PNG/GIF/WebP, never
 * SVG), re-encoded through GD (drops polyglot payloads; an animated GIF is copied as-is under our own name),
 * downscaled, written under media/images/blog/{posts,authors}/. Returns ['ok', 'url', 'error'].
 */
function sb_store_image_file(string $path, string $kind = 'post'): array
{
    $info = @getimagesize($path);
    $ext = match ($info[2] ?? 0) { IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_GIF => 'gif', IMAGETYPE_WEBP => 'webp', default => '' };
    if ($ext === '') return ['ok' => false, 'url' => '', 'error' => 'not a supported image (' . ($info['mime'] ?? 'unknown type') . ')'];
    $dir = sb_ensure_dir($kind === 'author' ? sb_avatars_dir() : sb_post_images_dir());
    $dest = $dir . '/' . ($kind === 'author' ? 'author_' : 'post_') . date('Ymd') . '_' . bin2hex(random_bytes(6)) . '.' . $ext;
    $ok = false;
    if ($ext === 'gif' && sb_gif_is_animated($path)) {
        $ok = @copy($path, $dest);
    } elseif (extension_loaded('gd')) {
        $src = match ($ext) {
            'jpg' => @imagecreatefromjpeg($path), 'png' => @imagecreatefrompng($path), 'gif' => @imagecreatefromgif($path),
            'webp' => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($path) : false,
        };
        if ($src) {
            if ($ext !== 'jpg') { imagealphablending($src, false); imagesavealpha($src, true); }
            $ok = match ($ext) {
                'jpg' => @imagejpeg($src, $dest, 88), 'png' => @imagepng($src, $dest, 6), 'gif' => @imagegif($src, $dest),
                'webp' => function_exists('imagewebp') ? @imagewebp($src, $dest, 88) : false,
            };
            imagedestroy($src);
        }
    }
    if (!$ok || !is_file($dest)) { @unlink($dest); return ['ok' => false, 'url' => '', 'error' => 'could not store image']; }
    @chmod($dest, 0664);
    $kind === 'author' ? sb_downscale_image_file($dest, 512, 512) : sb_downscale_image_file($dest, 2000, 2000);
    return ['ok' => true, 'url' => sb_image_url($dest), 'error' => null];
}

/**
 * Rewrite every remote <img src> in a body to its side-loaded local path.
 * A resolve() that returns null (fetch failed) leaves the original src in
 * place and records the failure.
 *
 * @param callable $resolve  fn(string $url): ?string   (local web path or null)
 * @return array ['html'=>string, 'errors'=>array<{url,reason}>, 'rewritten'=>int]
 */
function sb_rewrite_body_images(string $html, callable $resolve): array
{
    if (trim($html) === '' || stripos($html, '<img') === false) {
        return ['html' => $html, 'errors' => [], 'rewritten' => 0];
    }

    $dom  = new DOMDocument();
    $prev = libxml_use_internal_errors(true);
    $dom->loadHTML(
        '<?xml encoding="UTF-8"><div id="sb-img-root">' . $html . '</div>',
        LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD
    );
    libxml_clear_errors();
    libxml_use_internal_errors($prev);

    $xp     = new DOMXPath($dom);
    $root   = $xp->query('//*[@id="sb-img-root"]')->item(0);
    if (!$root instanceof DOMElement) {
        return ['html' => $html, 'errors' => [], 'rewritten' => 0];
    }

    $errors = [];
    $rewritten = 0;
    $seen = [];

    foreach (iterator_to_array($xp->query('.//img', $root)) as $img) {
        if (!$img instanceof DOMElement) continue;
        $src = trim($img->getAttribute('src'));
        if ($src === '' || !preg_match('#^https?://#i', $src)) continue;   // local / relative already

        $local = $resolve($src);
        if ($local !== null && $local !== '') {
            $img->setAttribute('src', $local);
            $img->removeAttribute('srcset');   // points at unfetched sizes
            $rewritten++;
        } elseif (!isset($seen[$src])) {
            $seen[$src] = true;
            $errors[] = ['url' => $src, 'reason' => 'could not fetch'];
        }
    }

    $out = '';
    foreach ($root->childNodes as $child) {
        $out .= $dom->saveHTML($child);
    }
    $out = preg_replace('/<\?xml encoding="UTF-8"\?>\s*/', '', $out) ?? $out;

    return ['html' => trim($out), 'errors' => $errors, 'rewritten' => $rewritten];
}

/* Luminal: sb_import_fix_ownership() (chown via exec after a root worker) is not ported: imports run in the
   web request as www-data, so nothing is ever written as root. */

/* ══════════════════════════════════════════════════════════════════════
 * Garbage collection — called from cli/siteblog_publish_sweep.php
 * ═══════════════════════════════════════════════════════════════════ */

function sb_import_gc(): void
{
    $now = time();

    // Stale uploads: analyzed-but-never-committed files older than 24h.
    foreach (glob(sb_import_tmp_dir() . '/*') ?: [] as $f) {
        if (is_file($f) && ($now - filemtime($f)) > 86400) {
            @unlink($f);
        }
    }

    foreach (glob(sb_import_jobs_dir() . '/*.json') ?: [] as $f) {
        $j = json_decode((string) file_get_contents($f), true);
        if (!is_array($j)) continue;

        // A run that's been "running" for over an hour is dead (server reboot,
        // killed worker). Flip it so the UI stops spinning.
        if (in_array($j['status'] ?? '', ['queued', 'running'], true)) {
            $started = strtotime((string) ($j['started_at'] ?? '')) ?: filemtime($f);
            if (($now - $started) > 3600) {
                $j['status'] = 'error';
                $j['error']  = 'The import worker stopped unexpectedly (server restart or timeout). Re-run the import — already-imported posts will be skipped.';
                $j['finished_at'] = sb_now();
                sb_write_json($f, $j);
            }
            continue;
        }

        // Finished job files: keep the durable per-post log for 30 days.
        if (($now - filemtime($f)) > 2592000) {
            @unlink($f);
        }
    }
}
