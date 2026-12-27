<?php
/**
 * Morphient AI Platform Manager v1.1.0
 * Copyright 2026 Morphient AI. Included in Luminal Open by special permission: you may use, change and share this file as part of Luminal Open. No other rights are granted.
 *
 * Module: SiteBlog v1.1.0
 * File: lib/import/substack.php
 *
 * Developed for & licensed to Brightborn Group for Luminal CMS by Tim Morgan & Morphient AI
 *
 * Ported to Luminal CMS unchanged; the archive is size-checked before any adapter opens it
 * (bm_ie_zip_ok in lib/import_export.php).
 */
/**
 * Substack import adapter (BL-50).
 *
 * A Substack export is a .zip: `posts.csv` (post_id, title, subtitle,
 * is_published, post_date, type, audience, …) plus a `posts/` folder with
 * one `<post_id>.<slug>.html` per post. Column names have drifted across
 * Substack export versions, so header matching is fuzzy. Not E2E-tested
 * against a real Substack export yet — see BL-50 in the Kanban.
 *
 * Registered as format key "substack".
 */

sb_import_register('substack', [
    'label'  => 'Substack (.zip export)',
    'ext'    => ['zip'],
    'detect' => function (string $path): bool {
        if (!class_exists('ZipArchive')) return false;
        $z = new ZipArchive();
        if ($z->open($path) !== true) return false;
        $hit = $z->locateName('posts.csv', ZipArchive::FL_NOCASE) !== false
            || $z->locateName('posts.csv', ZipArchive::FL_NOCASE | ZipArchive::FL_NODIR) !== false;
        $z->close();
        return $hit;
    },
    'parse'  => function (string $path, array $opts): array {
        return sb_substack_parse($path);
    },
]);

function sb_substack_parse(string $path): array
{
    $z = new ZipArchive();
    if ($z->open($path) !== true) {
        throw new \RuntimeException('Could not open the Substack export archive.');
    }

    $csvIdx = $z->locateName('posts.csv', ZipArchive::FL_NOCASE);
    if ($csvIdx === false) {
        // Some exports nest everything one folder deep.
        for ($i = 0; $i < $z->numFiles; $i++) {
            if (strtolower(basename((string) $z->getNameIndex($i))) === 'posts.csv') { $csvIdx = $i; break; }
        }
    }
    if ($csvIdx === false) {
        $z->close();
        throw new \RuntimeException('No posts.csv found — is this a Substack export?');
    }

    $csvRaw = (string) $z->getFromIndex($csvIdx);
    $lines  = preg_split('/\r\n|\r|\n/', trim($csvRaw)) ?: [];
    if (count($lines) < 2) {
        $z->close();
        throw new \RuntimeException('posts.csv has no rows.');
    }

    $header = array_map(fn($h) => strtolower(trim($h)), str_getcsv(array_shift($lines)));
    $col = function (array $row, array $names) use ($header) {
        foreach ($names as $n) {
            $i = array_search($n, $header, true);
            if ($i !== false && isset($row[$i])) return trim((string) $row[$i]);
        }
        return '';
    };

    // Index the posts/ HTML files. Substack names them "<post_id>.<slug>.html"
    // where post_id is numeric — but be liberal: key by the leading id, the
    // full stem, and the trailing slug so a fuzzy CSV column still matches.
    $htmlBydId = [];
    for ($i = 0; $i < $z->numFiles; $i++) {
        $name = (string) $z->getNameIndex($i);
        if (!preg_match('#(?:^|/)posts/([^/]+)\.html?$#i', $name, $m)) continue;
        $stem  = $m[1];
        $htmlBydId[$stem] = $i;
        if (preg_match('/^(\d+)\.(.+)$/', $stem, $mm)) {
            $htmlBydId[$mm[1]] = $i;
            $htmlBydId[$mm[2]] = $i;
        }
    }

    $csvBase = strtolower(pathinfo((string) $z->getNameIndex($csvIdx), PATHINFO_DIRNAME));
    $prefix  = ($csvBase && $csvBase !== '.') ? $csvBase . '/' : '';

    $posts    = [];
    $warnings = [];
    $skipped  = 0;
    $noBody   = 0;

    foreach ($lines as $line) {
        if (trim($line) === '') continue;
        $row = str_getcsv($line);

        $id    = $col($row, ['post_id', 'id']);
        $title = $col($row, ['title']);
        $type  = strtolower($col($row, ['type']));
        $pub   = $col($row, ['is_published', 'published']);

        // Substack "threads" / chat are not articles.
        if ($type === 'thread' || $type === 'chat') { $skipped++; continue; }

        $isPublished = in_array(strtolower($pub), ['true', '1', 'yes'], true);

        $bodyIdx = $htmlBydId[$id] ?? $htmlBydId[sb_slugify($title)] ?? null;
        $body = $bodyIdx !== null ? (string) $z->getFromIndex($bodyIdx) : '';
        if ($body === '') $noBody++;

        $subtitle = $col($row, ['subtitle']);
        $dateRaw  = $col($row, ['post_date', 'email_sent_at', 'date']);
        $iso = null;
        if ($dateRaw !== '') {
            $ts = strtotime($dateRaw);
            if ($ts !== false) $iso = gmdate('Y-m-d\TH:i:sP', $ts);
        }

        $audience = strtolower($col($row, ['audience']));
        /* Luminal round 2: no paid tier: Substack's paid audiences import as members (free). */
        $tier = in_array($audience, ['only_paid', 'founding', 'paid', 'only_free'], true) ? 'free' : 'open';

        $posts[] = [
            'source_id'      => $id,
            'slug'           => sb_slugify($title),
            'title'          => $title,
            'excerpt'        => $subtitle,
            'body_html'      => $body,
            'status'         => $isPublished ? 'published' : 'draft',
            'access_tier'    => $tier,
            'author_key'     => '',
            'author'         => '',
            'tags'           => $type === 'podcast' ? ['podcast'] : [],
            'series_key'     => null,
            'series_order'   => null,
            'featured_image' => '',   // Substack CSV carries no cover URL; body <img>s side-load
            'created_at'     => $iso,
            'published_at'   => $isPublished ? $iso : null,
        ];
    }

    $z->close();

    if ($skipped > 0) {
        $warnings[] = "Skipped $skipped Substack thread/chat item" . ($skipped === 1 ? '' : 's') . " (not articles).";
    }
    if ($noBody > 0) {
        $warnings[] = "$noBody post" . ($noBody === 1 ? '' : 's') . " had no matching HTML file in posts/ — imported with an empty body.";
    }
    $warnings[] = 'Substack exports carry no author or cover-image metadata — set the author on each imported post, and cover images from the first in-body image.';
    if (!$posts) {
        $warnings[] = 'No importable posts found in this Substack export.';
    }

    return ['authors' => [], 'series' => [], 'posts' => $posts, 'warnings' => $warnings];
}
