<?php
/**
 * Morphient AI Platform Manager v1.1.0
 * Copyright 2026 Morphient AI. Included in Luminal Open by special permission: you may use, change and share this file as part of Luminal Open. No other rights are granted.
 *
 * Module: SiteBlog v1.1.0
 * File: lib/import/native.php
 *
 * Developed for & licensed to Brightborn Group for Luminal CMS by Tim Morgan & Morphient AI
 *
 * Ported to Luminal CMS. Luminal changes: reads both SiteBlog backup (format
 * "siteblog-native" v1: series/series.json, config-authors.json, post-images/, avatars/) and the Luminal blog
 * export (v2: series.json, authors.json, images/posts/, images/authors/). Images are NEVER written as they
 * come: each one must be a real JPG/PNG/GIF/WebP and is re-encoded into media/images/blog/ under a new name
 * (the original version wrote any file name it found, which under a web-served folder would let a backup carry a
 * script); body/featured references to the old file are rewritten to the new address. Comments are not
 * restored (Phase 3).
 */
/**
 * SiteBlog-native import adapter (BL-50).
 *
 * Round-trips sb_export_native_zip(): posts/series/authors come straight back
 * as the IR (bodies verbatim — 'raw' => true tells sb_import_run() not to
 * re-sanitise or side-load).
 *
 * Registered as format key "native".
 */

sb_import_register('native', [
    'label'  => 'Blog backup (.zip)',
    'ext'    => ['zip'],
    'raw'    => true,
    'detect' => function (string $path): bool {
        if (!class_exists('ZipArchive')) return false;
        $z = new ZipArchive();
        if ($z->open($path) !== true) return false;
        $man = $z->getFromName('export-manifest.json');
        $z->close();
        if ($man === false) return false;
        $j = json_decode($man, true);
        return is_array($j) && ($j['format'] ?? '') === 'siteblog-native';
    },
    'parse'  => function (string $path, array $opts): array {
        return sb_native_parse($path, !empty($opts['analyze']));
    },
]);

function sb_native_parse(string $path, bool $analyzeOnly = false): array
{
    $z = new ZipArchive();
    if ($z->open($path) !== true) {
        throw new \RuntimeException('Could not open the backup archive.');
    }

    $posts    = [];
    $series   = [];
    $authors  = [];
    $warnings = [];
    $images   = [];   // zip index => ['kind'=>post|author, 'base'=>name]

    for ($i = 0; $i < $z->numFiles; $i++) {
        $name = $z->getNameIndex($i);
        if ($name === false || substr($name, -1) === '/') continue;
        if (strpos($name, '..') !== false || $name[0] === '/' || strpos($name, '\\') !== false) continue;   // traversal guard
        $base = basename($name);

        if (preg_match('#^posts/([a-z0-9-]+)\.json$#', $name) && $base !== 'index.json') {
            $p = json_decode((string) $z->getFromIndex($i), true);
            if (is_array($p) && !empty($p['slug'])) {
                $p['source_id']  = $p['slug'];
                $p['author_key'] = '';
                $posts[] = $p;
            }
            continue;
        }
        if ($name === 'series/series.json' || $name === 'series.json') {
            $map = json_decode((string) $z->getFromIndex($i), true);
            foreach (is_array($map) ? $map : [] as $key => $s) {
                if (!is_array($s)) continue;
                $series[] = ['key' => (string) ($s['key'] ?? $key), 'title' => (string) ($s['title'] ?? $key), 'type' => (string) ($s['type'] ?? 'blog-series'),
                             'description' => (string) ($s['description'] ?? '')];
            }
            continue;
        }
        if ($name === 'config-authors.json' || $name === 'authors.json') {
            $list = json_decode((string) $z->getFromIndex($i), true);
            foreach (is_array($list) ? $list : [] as $a) {
                if (is_array($a) && !empty($a['name'])) {
                    $authors[] = ['key' => (string) ($a['key'] ?? ''), 'name' => (string) $a['name'], 'email' => (string) ($a['email'] ?? ''), 'bio' => (string) ($a['bio'] ?? ''), 'role' => (string) ($a['role'] ?? '')];
                }
            }
            continue;
        }
        if (preg_match('#^(post-images|images/posts)/([A-Za-z0-9._-]+\.(jpe?g|png|gif|webp))$#i', $name, $m)) { $images[$i] = ['kind' => 'post', 'base' => $m[2]]; continue; }
        if (preg_match('#^(avatars|images/authors)/([A-Za-z0-9._-]+\.(jpe?g|png|gif|webp))$#i', $name, $m)) { $images[$i] = ['kind' => 'author', 'base' => $m[2]]; continue; }
    }

    if ($analyzeOnly) {
        $z->close();
        if ($images) $warnings[] = count($images) . ' picture(s) in the backup will be copied to this site.';
        return ['authors' => $authors, 'series' => $series, 'posts' => $posts, 'warnings' => $warnings, 'images' => count($images)];
    }

    /* Luminal: restore pictures through sb_store_image_file() (type check + GD re-encode + our own name). */
    $map = [];   // old basename => new URL
    $restored = 0; $refused = 0;
    foreach ($images as $i => $img) {
        $bytes = $z->getFromIndex($i);
        if ($bytes === false) { $refused++; continue; }
        $tmp = tempnam(sys_get_temp_dir(), 'sbnat_');
        file_put_contents($tmp, $bytes);
        $r = sb_store_image_file($tmp, $img['kind']);
        @unlink($tmp);
        if ($r['ok']) { $map[$img['base']] = $r['url']; $restored++; } else { $refused++; }
    }
    $z->close();
    if ($restored) $warnings[] = "Restored $restored picture" . ($restored === 1 ? '' : 's') . ' from the backup.';
    if ($refused) $warnings[] = "$refused file(s) in the backup were not real pictures and were left out.";

    if ($map) {
        $swap = function (string $s) use ($map): string {
            return (string) preg_replace_callback('#(?:/AdminPanel/modules-core/SiteBlog/data/(?:post-images|avatars)|/media/images/blog/(?:posts|authors))/([A-Za-z0-9._-]+)#',
                fn($m) => $map[$m[1]] ?? $m[0], $s);
        };
        foreach ($posts as &$p) {
            $p['body_html'] = $swap((string) ($p['body_html'] ?? ''));
            $p['featured_image'] = $swap((string) ($p['featured_image'] ?? ''));
            if (isset($p['seo']['og_image'])) $p['seo']['og_image'] = $swap((string) $p['seo']['og_image']);
        }
        unset($p);
    }

    return ['authors' => $authors, 'series' => $series, 'posts' => $posts, 'warnings' => $warnings];
}
