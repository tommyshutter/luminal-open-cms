<?php
/**
 * Morphient AI Platform Manager v1.1.0
 * Copyright 2026 Morphient AI. Included in Luminal Open by special permission: you may use, change and share this file as part of Luminal Open. No other rights are granted.
 *
 * Module: SiteBlog v1.1.0
 * File: lib/import/wxr.php
 *
 * Developed for & licensed to Brightborn Group for Luminal CMS by Tim Morgan & Morphient AI
 *
 * Ported to Luminal CMS unchanged; the archive is size-checked before any adapter opens it
 * (bm_ie_zip_ok in lib/import_export.php).
 */
/**
 * WordPress WXR (eXtended RSS) import adapter for BL-50.
 *
 * WXR is RSS 2.0 + the wp: / content: / excerpt: / dc: namespaces. Files run
 * to tens of MB, so we walk <item> boundaries with XMLReader and parse each
 * item as a small self-contained document rather than loading the whole tree.
 * The namespace URIs vary by WXR version (1.0 / 1.1 / 1.2) so they're read
 * from the <rss> opening tag, not hardcoded.
 *
 * Registered as format key "wxr".
 */

sb_import_register('wxr', [
    'label'  => 'WordPress (WXR / eXtended RSS export)',
    'ext'    => ['xml', 'wxr'],
    'detect' => function (string $path): bool {
        $head = (string) file_get_contents($path, false, null, 0, 8192);
        return stripos($head, 'xmlns:wp="http://wordpress.org/export/') !== false
            || (bool) preg_match('~<generator>\s*https?://wordpress\.org~i', $head);
    },
    'parse'  => function (string $path, array $opts): array {
        return sb_wxr_parse($path);
    },
]);

/**
 * @return array  the SiteBlogImport IR: authors[], series[], posts[], warnings[]
 * @throws RuntimeException on a fatal read/parse failure
 */
function sb_wxr_parse(string $path): array
{
    if (!class_exists('XMLReader')) {
        throw new \RuntimeException('The XMLReader PHP extension is required to import WordPress exports.');
    }
    if (!is_file($path) || !is_readable($path)) {
        throw new \RuntimeException('WXR file is not readable.');
    }

    // --- namespace URIs from the <rss> opening tag -------------------------
    $head = (string) file_get_contents($path, false, null, 0, 16384);
    if (!preg_match('/<rss\b[^>]*>/is', $head, $m)) {
        throw new \RuntimeException('Not a WXR file — no <rss> root element found.');
    }
    $ns = ['wp' => '', 'content' => '', 'excerpt' => '', 'dc' => ''];
    if (preg_match_all('/xmlns:([a-z0-9]+)\s*=\s*"([^"]+)"/i', $m[0], $mm, PREG_SET_ORDER)) {
        foreach ($mm as $pair) {
            $ns[strtolower($pair[1])] = $pair[2];
        }
    }
    // Sensible fallbacks so a stripped header still works.
    $ns['wp']      = $ns['wp']      ?: 'http://wordpress.org/export/1.2/';
    $ns['content'] = $ns['content'] ?: 'http://purl.org/rss/1.0/modules/content/';
    $ns['excerpt'] = $ns['excerpt'] ?: 'http://wordpress.org/export/1.2/excerpt/';
    $ns['dc']      = $ns['dc']      ?: 'http://purl.org/dc/elements/1.1/';

    $nsDecl = sprintf(
        'xmlns:wp="%s" xmlns:content="%s" xmlns:excerpt="%s" xmlns:dc="%s"',
        htmlspecialchars($ns['wp'], ENT_QUOTES),
        htmlspecialchars($ns['content'], ENT_QUOTES),
        htmlspecialchars($ns['excerpt'], ENT_QUOTES),
        htmlspecialchars($ns['dc'], ENT_QUOTES)
    );

    $wrap = function (string $inner) use ($nsDecl): ?SimpleXMLElement {
        $prev = libxml_use_internal_errors(true);
        $xml  = simplexml_load_string("<w $nsDecl>$inner</w>", 'SimpleXMLElement', LIBXML_NOCDATA | LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        // NB: a SimpleXMLElement whose only children are namespaced is falsy,
        // so `?: null` would throw away a perfectly good parse — test === false.
        return $xml === false ? null : $xml;
    };

    // --- walk ------------------------------------------------------------
    $reader = new XMLReader();
    if (!@$reader->open($path)) {
        throw new \RuntimeException('Could not open the WXR file for reading.');
    }

    $authors     = [];   // login => ['key','name','email']
    $categories  = [];    // nicename => title  (WXR <wp:category> list; dropped, counted only)
    $attachments = [];   // wp:post_id => url
    $posts       = [];
    $skipCounts  = [];   // post_type => count of skipped items
    $catAssign   = 0;    // count of dropped category assignments

    // Prime, then advance explicitly: readOuterXml()/readInnerXml() don't move
    // the cursor, and next() skips a subtree — so mixing them with a bare
    // while(read()) double-advances. Drive the cursor by hand instead.
    if (!@$reader->read()) { $reader->close(); throw new \RuntimeException('The WXR file is empty or unreadable.'); }

    while ($reader->nodeType !== XMLReader::NONE) {
        if ($reader->nodeType !== XMLReader::ELEMENT) {
            if (!@$reader->read()) break;
            continue;
        }
        $elName = $reader->name;

        // Channel-level author list.
        if ($elName === 'wp:author') {
            $x = $wrap($reader->readInnerXml());
            if ($x !== null) {
                $wpc = $x->children($ns['wp']);
                $login = trim((string) $wpc->author_login);
                if ($login !== '') {
                    $authors[$login] = [
                        'key'   => $login,
                        'name'  => trim((string) $wpc->author_display_name) ?: $login,
                        'email' => trim((string) $wpc->author_email),
                    ];
                }
            }
            if (!@$reader->next()) break;
            continue;
        }

        // Channel-level category list — recorded so the warning can name them.
        if ($elName === 'wp:category') {
            $x = $wrap($reader->readInnerXml());
            if ($x !== null) {
                $wpc  = $x->children($ns['wp']);
                $nice = trim((string) $wpc->category_nicename);
                $name = trim((string) $wpc->cat_name);
                if ($nice !== '') $categories[$nice] = $name ?: $nice;
            }
            if (!@$reader->next()) break;
            continue;
        }

        if ($elName !== 'item') {
            // <rss>, <channel>, <title>, … — descend.
            if (!@$reader->read()) break;
            continue;
        }

        // --- one item -------------------------------------------------
        $outer = $reader->readOuterXml();
        $advanced = @$reader->next();   // skip the item subtree
        $x = $wrap($outer);
        if ($x === null || !isset($x->item)) { if (!$advanced) break; continue; }
        $item = $x->item;

        $wp   = $item->children($ns['wp']);
        $type = trim((string) $wp->post_type) ?: 'post';

        if ($type === 'attachment') {
            $id  = trim((string) $wp->post_id);
            $url = trim((string) $wp->attachment_url);
            if ($id !== '' && $url !== '') $attachments[$id] = $url;
            continue;
        }

        if ($type !== 'post') {
            $skipCounts[$type] = ($skipCounts[$type] ?? 0) + 1;
            continue;
        }

        // Body / excerpt (CDATA already decoded by LIBXML_NOCDATA).
        $body    = (string) $item->children($ns['content'])->encoded;
        $excerpt = trim((string) $item->children($ns['excerpt'])->encoded);
        if ($excerpt === '') {
            $excerpt = trim((string) $item->description);
        }

        // Status.
        $wpStatus = strtolower(trim((string) $wp->status));
        $status   = $wpStatus === 'publish' ? 'published' : 'draft';

        // Dates (wp:post_date_gmt is "Y-m-d H:i:s" in UTC; "0000-..." = none).
        $dateGmt = trim((string) $wp->post_date_gmt);
        $iso = null;
        if ($dateGmt !== '' && strpos($dateGmt, '0000-00-00') !== 0) {
            $ts = strtotime($dateGmt . ' UTC');
            if ($ts !== false) $iso = gmdate('Y-m-d\TH:i:sP', $ts);
        }

        // Author.
        $creator = trim((string) $item->children($ns['dc'])->creator);

        // Tags (category domain="post_tag"); categories dropped.
        $tags = [];
        foreach ($item->category as $cat) {
            $domain = (string) ($cat['domain'] ?? '');
            $label  = trim((string) $cat);
            if ($domain === 'post_tag') {
                if ($label !== '') $tags[] = $label;
            } elseif ($domain === 'category') {
                $catAssign++;
            }
        }

        // Featured image via _thumbnail_id postmeta.
        $thumbId = '';
        foreach ($wp->postmeta as $meta) {
            if (trim((string) $meta->meta_key) === '_thumbnail_id') {
                $thumbId = trim((string) $meta->meta_value);
                break;
            }
        }

        $slug = trim((string) $wp->post_name);
        if ($slug === '') $slug = sb_slugify((string) $item->title);

        $posts[] = [
            'source_id'      => trim((string) $wp->post_id),
            'slug'           => $slug,
            'title'          => trim((string) $item->title),
            'excerpt'        => $excerpt,
            'body_html'      => $body,
            'status'         => $status,
            'access_tier'    => 'open',
            'author_key'     => $creator,
            'author'         => $creator,
            'tags'           => $tags,
            'series_key'     => null,
            'series_order'   => null,
            'featured_image' => '',   // resolved below
            '_thumb_id'      => $thumbId,
            'created_at'     => $iso,
            'published_at'   => $status === 'published' ? $iso : null,
        ];
    }
    $reader->close();

    // --- resolve featured images ---------------------------------------
    $unresolvedThumbs = 0;
    foreach ($posts as &$p) {
        if ($p['_thumb_id'] !== '' && isset($attachments[$p['_thumb_id']])) {
            $p['featured_image'] = $attachments[$p['_thumb_id']];
        } elseif ($p['_thumb_id'] !== '') {
            $unresolvedThumbs++;
        }
        unset($p['_thumb_id']);
    }
    unset($p);

    // Author fallback: some exports omit the <wp:author> list.
    foreach ($posts as $p) {
        $k = $p['author_key'];
        if ($k !== '' && !isset($authors[$k])) {
            $authors[$k] = ['key' => $k, 'name' => $k, 'email' => ''];
        }
    }

    // --- warnings -----------------------------------------------------
    $warnings = [];
    foreach ($skipCounts as $t => $n) {
        $warnings[] = "Skipped $n item" . ($n === 1 ? '' : 's') . " of type \"$t\".";
    }
    if ($catAssign > 0) {
        $names = array_slice(array_values($categories), 0, 6);
        $warnings[] = "Dropped $catAssign category assignment" . ($catAssign === 1 ? '' : 's')
            . " (SiteBlog has no categories — use tags or a series)"
            . ($names ? ': ' . implode(', ', $names) . (count($categories) > 6 ? '…' : '') : '') . '.';
    }
    if ($unresolvedThumbs > 0) {
        $warnings[] = "$unresolvedThumbs featured image" . ($unresolvedThumbs === 1 ? '' : 's')
            . " could not be resolved (the export omitted the media item) — set them by hand after import.";
    }
    if (!$posts) {
        $warnings[] = 'No posts found in this export (only pages / attachments / menu items).';
    }

    return [
        'authors'  => array_values($authors),
        'series'   => [],
        'posts'    => $posts,
        'warnings' => $warnings,
    ];
}
