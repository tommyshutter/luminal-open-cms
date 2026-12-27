<?php
/**
 * Morphient AI Platform Manager v1.1.0
 * Copyright 2026 Morphient AI. Included in Luminal Open by special permission: you may use, change and share this file as part of Luminal Open. No other rights are granted.
 *
 * Module: SiteBlog v1.1.0
 * File: lib/import/ghost.php
 *
 * Developed for & licensed to Brightborn Group for Luminal CMS by Tim Morgan & Morphient AI
 *
 * Ported to Luminal CMS unchanged; the archive is size-checked before any adapter opens it
 * (bm_ie_zip_ok in lib/import_export.php).
 */
/**
 * Ghost import adapter (BL-50).
 *
 * A Ghost export is a single JSON file: db[0].data.{posts,users,tags,
 * posts_tags,posts_authors}. Posts carry rendered `html` (older exports also
 * `mobiledoc`; v5 may carry `lexical` — we take `html` when present and note
 * the gap otherwise). Not E2E-tested against a real Ghost export yet — see
 * BL-50 in the Kanban.
 *
 * Registered as format key "ghost".
 */

sb_import_register('ghost', [
    'label'  => 'Ghost (JSON export)',
    'ext'    => ['json'],
    'detect' => function (string $path): bool {
        $head = (string) file_get_contents($path, false, null, 0, 4096);
        // Cheap structural sniff before a full decode.
        return strpos($head, '"db"') !== false
            && (strpos($head, '"posts"') !== false || strpos($head, 'ghost') !== false);
    },
    'parse'  => function (string $path, array $opts): array {
        return sb_ghost_parse($path);
    },
]);

function sb_ghost_parse(string $path): array
{
    $json = json_decode((string) file_get_contents($path), true);
    if (!is_array($json)) {
        throw new \RuntimeException('That .json file is not valid JSON.');
    }

    $data = $json['db'][0]['data'] ?? $json['data'] ?? null;
    if (!is_array($data) || !isset($data['posts'])) {
        throw new \RuntimeException('This does not look like a Ghost export (no db[0].data.posts).');
    }

    $warnings = [];

    // Users -> IR authors, keyed by Ghost user id.
    $usersById = [];
    $authors   = [];
    foreach ($data['users'] ?? [] as $u) {
        $key = $u['slug'] ?? (isset($u['name']) ? sb_slugify((string) $u['name']) : '');
        $usersById[$u['id'] ?? ''] = ['key' => $key, 'name' => (string) ($u['name'] ?? $key)];
        if (($u['name'] ?? '') !== '') {
            $authors[] = ['key' => $key, 'name' => (string) $u['name'], 'email' => (string) ($u['email'] ?? ''), 'bio' => (string) ($u['bio'] ?? '')];
        }
    }

    // Tags by id.
    $tagsById = [];
    foreach ($data['tags'] ?? [] as $t) {
        $tagsById[$t['id'] ?? ''] = (string) ($t['name'] ?? $t['slug'] ?? '');
    }
    // post_id => [tag names], honouring sort_order.
    $postTags = [];
    $ptRows   = $data['posts_tags'] ?? [];
    usort($ptRows, fn($a, $b) => ($a['sort_order'] ?? 0) <=> ($b['sort_order'] ?? 0));
    foreach ($ptRows as $row) {
        $name = $tagsById[$row['tag_id'] ?? ''] ?? '';
        // Ghost "internal" tags start with '#'.
        if ($name !== '' && $name[0] !== '#') {
            $postTags[$row['post_id'] ?? ''][] = $name;
        }
    }
    // post_id => primary author id.
    $postAuthor = [];
    $paRows     = $data['posts_authors'] ?? [];
    usort($paRows, fn($a, $b) => ($a['sort_order'] ?? 0) <=> ($b['sort_order'] ?? 0));
    foreach ($paRows as $row) {
        $pid = $row['post_id'] ?? '';
        if (!isset($postAuthor[$pid])) $postAuthor[$pid] = $row['author_id'] ?? '';
    }

    $posts   = [];
    $noHtml  = 0;
    $pageCnt = 0;
    foreach ($data['posts'] as $p) {
        // Ghost >=3 folds pages into posts with type=page; older exports use
        // a separate `pages` array (handled below).
        if (($p['type'] ?? 'post') === 'page') { $pageCnt++; continue; }

        $body = (string) ($p['html'] ?? '');
        if ($body === '' && (!empty($p['mobiledoc']) || !empty($p['lexical']))) {
            $noHtml++;
            $body = '<p>' . htmlspecialchars((string) ($p['plaintext'] ?? ''), ENT_QUOTES) . '</p>';
        }

        $status = ($p['status'] ?? 'draft') === 'published' ? 'published' : 'draft';
        $authId = $postAuthor[$p['id'] ?? ''] ?? ($p['author_id'] ?? '');
        $auth   = $usersById[$authId] ?? null;

        $posts[] = [
            'source_id'      => (string) ($p['id'] ?? ''),
            'slug'           => (string) ($p['slug'] ?? ''),
            'title'          => (string) ($p['title'] ?? ''),
            'excerpt'        => (string) ($p['custom_excerpt'] ?? $p['excerpt'] ?? ''),
            'body_html'      => $body,
            'status'         => $status,
            'access_tier'    => (($p['visibility'] ?? 'public') === 'public') ? 'open' : 'free',
            'author_key'     => $auth['key'] ?? '',
            'author'         => $auth['name'] ?? '',
            'tags'           => $postTags[$p['id'] ?? ''] ?? [],
            'series_key'     => null,
            'series_order'   => null,
            'featured_image' => (string) ($p['feature_image'] ?? ''),
            'created_at'     => sb_ghost_date($p['created_at'] ?? null),
            'published_at'   => $status === 'published' ? sb_ghost_date($p['published_at'] ?? $p['created_at'] ?? null) : null,
            'seo'            => [
                'meta_title'       => (string) ($p['meta_title'] ?? ''),
                'meta_description' => (string) ($p['meta_description'] ?? ''),
                'og_image'         => (string) ($p['og_image'] ?? ''),
                'canonical_url'    => (string) ($p['canonical_url'] ?? ''),
            ],
        ];
    }

    // Legacy separate pages array.
    $pageCnt += count($data['pages'] ?? []);
    if ($pageCnt > 0) {
        $warnings[] = "Skipped $pageCnt Ghost page" . ($pageCnt === 1 ? '' : 's') . " (SiteBlog imports posts only).";
    }
    if ($noHtml > 0) {
        $warnings[] = "$noHtml post" . ($noHtml === 1 ? '' : 's') . " had no rendered HTML (Ghost stored them as mobiledoc/lexical only) — imported as plain text; re-check formatting.";
    }
    if (!$posts) {
        $warnings[] = 'No importable posts found in this Ghost export.';
    }

    return ['authors' => $authors, 'series' => [], 'posts' => $posts, 'warnings' => $warnings];
}

/** Ghost dates are ISO-8601 already, or a ms epoch in very old exports. */
function sb_ghost_date($v): ?string
{
    if ($v === null || $v === '') return null;
    if (is_numeric($v)) {
        return gmdate('Y-m-d\TH:i:sP', (int) ($v > 1e11 ? $v / 1000 : $v));
    }
    $ts = strtotime((string) $v);
    return $ts !== false ? gmdate('Y-m-d\TH:i:sP', $ts) : null;
}
