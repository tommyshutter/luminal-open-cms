<?php
/**
 * Morphient AI Platform Manager v1.1.0
 * Copyright 2026 Morphient AI. Included in Luminal Open by special permission: you may use, change and share this file as part of Luminal Open. No other rights are granted.
 *
 * Module: SiteBlog v1.1.0
 * File: SiteBlogExport.php
 *
 * Developed for & licensed to Brightborn Group for Luminal CMS by Tim Morgan & Morphient AI
 *
 * Ported to Luminal CMS. Luminal changes: reads series.json / authors.json and the
 * media/images/blog/{posts,authors} pictures; never exports config.json or comments; manifest version 2.
 */
/**
 * SiteBlog content export (BL-50).
 *
 *   sb_export_native_zip()   — a complete, exact copy that restores byte-for-
 *                              byte through the "native" import adapter.
 *   sb_export_markdown_zip()  — one Markdown file per post with YAML
 *                              front-matter, portable to almost anything.
 *
 * Both build into a temp file the API streams then unlinks. Synchronous —
 * the work is JSON-encode + ZipArchive::addFile of local paths.
 *
 * Required only by SiteBlogApi.php.
 */
declare(strict_types=1);

function sb_export_site_domain(): string
{
    if (function_exists('sb_current_domain')) {
        $d = sb_current_domain();
        if ($d !== '') return $d;
    }
    return defined('SITE_DOMAIN_NAME') && SITE_DOMAIN_NAME ? (string) SITE_DOMAIN_NAME : 'this-site';
}

/* ══════════════════════════════════════════════════════════════════════
 * Native — full backup, round-trips through lib/import/native.php
 * ═══════════════════════════════════════════════════════════════════ */

function sb_export_native_zip(): array
{
    if (!class_exists('ZipArchive')) {
        throw new \RuntimeException('The zip PHP extension is required to export.');
    }

    $data = sb_get_data_dir();
    $tmp  = tempnam(sys_get_temp_dir(), 'sbexp_');
    $zip  = new ZipArchive();
    if ($zip->open($tmp, ZipArchive::OVERWRITE) !== true) {
        throw new \RuntimeException('Could not create the export archive.');
    }

    $counts = ['posts' => 0, 'series' => 0, 'authors' => 0, 'images' => 0, 'comments' => 0];

    foreach (glob($data . '/posts/*.json') ?: [] as $f) {
        $base = basename($f);
        $zip->addFile($f, 'posts/' . $base);
        if ($base !== 'index.json') $counts['posts']++;
    }
    /* Luminal: series.json and authors.json (never config.json); pictures from media/images/blog/. */
    $map = sb_load_series_map();
    $counts['series'] = count($map);
    $zip->addFromString('series.json', json_encode($map, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    $authors = sb_authors();
    $counts['authors'] = count($authors);
    $zip->addFromString('authors.json', json_encode($authors, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

    foreach (['posts' => sb_post_images_dir(), 'authors' => sb_avatars_dir()] as $sub => $dir) {
        foreach (glob($dir . '/*.{jpg,jpeg,png,gif,webp}', GLOB_BRACE) ?: [] as $f) {
            if (!is_file($f)) continue;
            $zip->addFile($f, 'images/' . $sub . '/' . basename($f));
            if ($sub === 'posts') $counts['images']++;
        }
    }

    $zip->addFromString('export-manifest.json', json_encode([
        'format'         => 'siteblog-native',
        'version'        => 2,
        'exported_at'    => sb_now(),
        'source_site'    => sb_export_site_domain(),
        'module_version' => 'BlogManager 2.0.0 (SiteBlog 1.1.5)',
        'counts'         => $counts,
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

    $zip->close();
    return ['path' => $tmp, 'filename' => 'blog-export-' . date('Ymd_His') . '.zip'];
}

/* ══════════════════════════════════════════════════════════════════════
 * Markdown — portable, lossy
 * ═══════════════════════════════════════════════════════════════════ */

function sb_export_markdown_zip(): array
{
    if (!class_exists('ZipArchive')) {
        throw new \RuntimeException('The zip PHP extension is required to export.');
    }

    $data   = sb_get_data_dir();
    $domain = sb_export_site_domain();
    $tmp    = tempnam(sys_get_temp_dir(), 'sbmd_');
    $zip    = new ZipArchive();
    if ($zip->open($tmp, ZipArchive::OVERWRITE) !== true) {
        throw new \RuntimeException('Could not create the export archive.');
    }

    $authorsByKey = [];
    $authorsById  = [];
    foreach ((function_exists('sb_authors') ? sb_authors() : []) as $a) {
        if (!empty($a['key'])) $authorsByKey[$a['key']] = $a;
        if (!empty($a['id']))  $authorsById[$a['id']] = $a;
    }

    $localImages = [];   // absolute path => basename in images/
    $addLocalImage = function (string $ref) use ($data, &$localImages): ?string {
        // Luminal: a web path like /media/images/blog/posts/x.jpg
        if (!preg_match('#/media/images/blog/(posts|authors)/([A-Za-z0-9._-]+)#', $ref, $m)) return null;
        $abs = sb_site_root() . '/media/images/blog/' . $m[1] . '/' . $m[2];
        if (!is_file($abs)) return null;
        $localImages[$abs] = $m[2];
        return 'images/' . $m[2];
    };

    $count = 0;
    foreach (glob($data . '/posts/*.json') ?: [] as $f) {
        if (basename($f) === 'index.json') continue;
        $p = json_decode((string) file_get_contents($f), true);
        if (!is_array($p) || empty($p['slug'])) continue;
        $count++;

        // Rewrite local image refs to images/<file>, collect them.
        $body = preg_replace_callback('#(<img\b[^>]*\bsrc\s*=\s*")([^"]+)(")#i', function ($mm) use ($addLocalImage) {
            $local = $addLocalImage($mm[2]);
            return $mm[1] . ($local ?? $mm[2]) . $mm[3];
        }, (string) ($p['body_html'] ?? '')) ?? (string) ($p['body_html'] ?? '');

        $featured = (string) ($p['featured_image'] ?? '');
        $featuredMd = $addLocalImage($featured) ?? $featured;
        $ogImage = (string) ($p['seo']['og_image'] ?? '');
        $ogMd = $addLocalImage($ogImage) ?? $ogImage;

        $authorName = (string) ($p['author'] ?? '');
        if (!empty($p['author_id']) && isset($authorsById[$p['author_id']])) {
            $authorName = $authorsById[$p['author_id']]['name'];
        }
        $authorKey = '';
        foreach ($authorsByKey as $k => $a) {
            if (($a['id'] ?? null) === ($p['author_id'] ?? null) || $a['name'] === $authorName) { $authorKey = $k; break; }
        }

        $fm = [
            'title'          => (string) ($p['title'] ?? ''),
            'slug'           => (string) $p['slug'],
            'date'           => (string) ($p['published_at'] ?? $p['created_at'] ?? ''),
            'updated'        => (string) ($p['updated_at'] ?? ''),
            'status'         => (string) ($p['status'] ?? 'draft'),
            'access_tier'    => (string) ($p['access_tier'] ?? 'open'),
            'author'         => $authorName,
            'author_key'     => $authorKey,
            'tags'           => array_values(array_map('strval', $p['tags'] ?? [])),
            'series'         => (string) ($p['series_key'] ?? ''),
            'series_order'   => $p['series_order'] ?? '',
            'excerpt'        => (string) ($p['excerpt'] ?? ''),
            'featured_image' => $featuredMd,
            'seo'            => [
                'meta_title'       => (string) ($p['seo']['meta_title'] ?? ''),
                'meta_description' => (string) ($p['seo']['meta_description'] ?? ''),
                'canonical_url'    => (string) ($p['seo']['canonical_url'] ?? ''),
                'og_image'         => $ogMd,
            ],
        ];

        /* share embeds ({{media:…}} markers) become a plain linked line in the portable copy. */
        $mdBody = function_exists('sb_share_feed_html') ? sb_share_feed_html($body) : $body;
        $md = "---\n" . sb_yaml_emit($fm) . "---\n\n" . sb_html_to_markdown($mdBody) . "\n";
        $zip->addFromString('posts/' . $p['slug'] . '.md', $md);
    }

    // Series + authors as their own small md files.
    foreach (sb_load_series_map() as $key => $s) {
        $fm = ['key' => (string) $key, 'title' => (string) ($s['title'] ?? ''), 'type' => (string) ($s['type'] ?? 'blog-series')];
        $zip->addFromString('series/' . $key . '.md', "---\n" . sb_yaml_emit($fm) . "---\n\n" . (string) ($s['description'] ?? '') . "\n");
    }
    foreach ($authorsByKey as $key => $a) {
        $fm = ['key' => (string) $key, 'name' => (string) ($a['name'] ?? ''), 'role' => (string) ($a['role'] ?? ''), 'location' => (string) ($a['location'] ?? '')];
        $zip->addFromString('authors/' . $key . '.md', "---\n" . sb_yaml_emit($fm) . "---\n\n" . (string) ($a['bio'] ?? $a['about'] ?? '') . "\n");
    }

    foreach ($localImages as $abs => $name) {
        $zip->addFile($abs, 'images/' . $name);
    }

    $zip->addFromString('README.txt',
        "Portable Markdown export from $domain, " . date('Y-m-d') . ".\n\n" .
        "One .md per post with YAML front-matter, plus every referenced local image\n" .
        "under images/. This format is LOSSY — HTML is converted to Markdown and\n" .
        "some structure (complex tables, raw embeds, {{shortcodes}}) degrades.\n\n" .
        "For a complete, exact copy that restores byte-for-byte, use the\n" .
        "\"blog export\" (.zip) instead.\n"
    );
    $zip->addFromString('export-manifest.json', json_encode([
        'format'      => 'siteblog-markdown',
        'version'     => 1,
        'exported_at' => sb_now(),
        'source_site' => $domain,
        'counts'      => ['posts' => $count, 'images' => count($localImages)],
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

    $zip->close();
    return ['path' => $tmp, 'filename' => 'blog-markdown-' . date('Ymd_His') . '.zip'];
}

/**
 * Minimal YAML emitter for flat-ish front-matter (scalars, one level of
 * nesting, and simple string lists). Not general YAML — just enough for
 * what sb_export_markdown_zip() writes, and readable back by any YAML parser.
 */
function sb_yaml_emit(array $data, int $indent = 0): string
{
    $pad = str_repeat('  ', $indent);
    $out = '';
    foreach ($data as $k => $v) {
        if (is_array($v)) {
            if ($v === []) { $out .= "$pad$k: []\n"; continue; }
            $isList = array_keys($v) === range(0, count($v) - 1);
            if ($isList) {
                $out .= "$pad$k: [" . implode(', ', array_map('sb_yaml_scalar', $v)) . "]\n";
            } else {
                $out .= "$pad$k:\n" . sb_yaml_emit($v, $indent + 1);
            }
        } else {
            $out .= "$pad$k: " . sb_yaml_scalar($v) . "\n";
        }
    }
    return $out;
}

function sb_yaml_scalar($v): string
{
    if ($v === '' || $v === null) return '""';
    if (is_int($v) || is_float($v)) return (string) $v;
    $s = (string) $v;
    // ISO-8601 timestamps are valid YAML timestamps unquoted — SSGs expect that.
    if (preg_match('/^\d{4}-\d{2}-\d{2}(T\d{2}:\d{2}:\d{2}(\.\d+)?([+-]\d{2}:?\d{2}|Z)?)?$/', $s)) {
        return $s;
    }
    if (preg_match('/[:#\[\]{}",\n]|^\s|\s$|^[&*!|>%@`-]/', $s)) {
        return '"' . str_replace(['\\', '"', "\n"], ['\\\\', '\\"', ' '], $s) . '"';
    }
    return $s;
}

/* ══════════════════════════════════════════════════════════════════════
 * HTML -> Markdown  (covers sb_sanitize_body_html()'s allowlist)
 * ═══════════════════════════════════════════════════════════════════ */

function sb_html_to_markdown(string $html): string
{
    $html = trim($html);
    if ($html === '') return '';

    $dom  = new DOMDocument();
    $prev = libxml_use_internal_errors(true);
    $dom->loadHTML(
        '<?xml encoding="UTF-8"><div id="sb-md-root">' . $html . '</div>',
        LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD
    );
    libxml_clear_errors();
    libxml_use_internal_errors($prev);

    $xp   = new DOMXPath($dom);
    $root = $xp->query('//*[@id="sb-md-root"]')->item(0);
    if (!$root instanceof DOMElement) return strip_tags($html);

    $md = sb_md_children($root);
    // Collapse 3+ blank lines, trim.
    $md = preg_replace("/\n{3,}/", "\n\n", $md) ?? $md;
    return trim($md);
}

function sb_md_children(DOMNode $node, string $listPrefix = ''): string
{
    $out = '';
    foreach ($node->childNodes as $child) {
        $out .= sb_md_node($child, $listPrefix);
    }
    return $out;
}

function sb_md_inline(DOMNode $node): string
{
    $out = '';
    foreach ($node->childNodes as $child) {
        if ($child->nodeType === XML_TEXT_NODE) {
            $out .= preg_replace('/\s+/', ' ', $child->nodeValue ?? '');
            continue;
        }
        if (!$child instanceof DOMElement) continue;
        $tag = strtolower($child->nodeName);
        $inner = sb_md_inline($child);
        switch ($tag) {
            case 'strong': case 'b':   $out .= '**' . trim($inner) . '**'; break;
            case 'em': case 'i':       $out .= '*' . trim($inner) . '*'; break;
            case 'code':               $out .= '`' . $inner . '`'; break;
            case 'del': case 's':      $out .= '~~' . trim($inner) . '~~'; break;
            case 'br':                 $out .= "  \n"; break;
            case 'a':
                $href = $child->getAttribute('href');
                $out .= $href !== '' ? '[' . trim($inner) . '](' . $href . ')' : $inner;
                break;
            case 'img':
                $alt = $child->getAttribute('alt');
                $src = $child->getAttribute('src');
                $out .= '![' . $alt . '](' . $src . ')';
                break;
            default:                   $out .= $inner;
        }
    }
    return $out;
}

function sb_md_node(DOMNode $node, string $listPrefix): string
{
    if ($node->nodeType === XML_TEXT_NODE) {
        $t = preg_replace('/\s+/', ' ', $node->nodeValue ?? '');
        return trim($t) === '' ? '' : $t;
    }
    if (!$node instanceof DOMElement) return '';

    $tag = strtolower($node->nodeName);
    switch ($tag) {
        case 'h1': case 'h2': case 'h3': case 'h4': case 'h5': case 'h6':
            $lvl = (int) substr($tag, 1);
            return "\n" . str_repeat('#', $lvl) . ' ' . trim(sb_md_inline($node)) . "\n\n";
        case 'p':
            $t = trim(sb_md_inline($node));
            return $t === '' ? '' : $t . "\n\n";
        case 'br':
            return "\n";
        case 'hr':
            return "\n---\n\n";
        case 'blockquote':
            $inner = trim(sb_md_children($node));
            $inner = preg_replace('/^/m', '> ', $inner) ?? $inner;
            return "\n" . $inner . "\n\n";
        case 'pre':
            $code = $node->textContent;
            return "\n```\n" . rtrim($code) . "\n```\n\n";
        case 'ul': case 'ol':
            $out = "\n";
            $i = 1;
            foreach ($node->childNodes as $li) {
                if (!$li instanceof DOMElement || strtolower($li->nodeName) !== 'li') continue;
                $marker = $tag === 'ol' ? ($i++ . '. ') : '- ';
                $liInner = trim(sb_md_inline($li));
                // Nested lists.
                foreach ($li->childNodes as $sub) {
                    if ($sub instanceof DOMElement && in_array(strtolower($sub->nodeName), ['ul', 'ol'], true)) {
                        $nested = sb_md_node($sub, $listPrefix . '  ');
                        $liInner .= "\n" . preg_replace('/^/m', '  ', trim($nested));
                    }
                }
                $out .= $listPrefix . $marker . $liInner . "\n";
            }
            return $out . "\n";
        case 'figure':
            $img = '';
            $cap = '';
            foreach ($node->childNodes as $c) {
                if (!$c instanceof DOMElement) continue;
                if (strtolower($c->nodeName) === 'img') $img = sb_md_inline($c);
                if (strtolower($c->nodeName) === 'figcaption') $cap = trim(sb_md_inline($c));
            }
            return "\n" . $img . ($cap !== '' ? "\n*" . $cap . "*" : '') . "\n\n";
        case 'table':
            return "\n" . sb_md_table($node) . "\n";
        case 'img': case 'a': case 'strong': case 'b': case 'em': case 'i': case 'code': case 'del': case 's':
            return sb_md_inline($node);
        default:
            // div/section/etc. that survived, or unknown — descend.
            return sb_md_children($node, $listPrefix);
    }
}

function sb_md_table(DOMElement $table): string
{
    $rows = [];
    foreach ($table->getElementsByTagName('tr') as $tr) {
        $cells = [];
        foreach ($tr->childNodes as $cell) {
            if ($cell instanceof DOMElement && in_array(strtolower($cell->nodeName), ['td', 'th'], true)) {
                $cells[] = str_replace('|', '\\|', trim(sb_md_inline($cell)));
            }
        }
        if ($cells) $rows[] = $cells;
    }
    if (!$rows) return '';
    $cols = max(array_map('count', $rows));
    $out  = '| ' . implode(' | ', array_pad($rows[0], $cols, '')) . " |\n";
    $out .= '| ' . implode(' | ', array_fill(0, $cols, '---')) . " |\n";
    foreach (array_slice($rows, 1) as $r) {
        $out .= '| ' . implode(' | ', array_pad($r, $cols, '')) . " |\n";
    }
    return $out;
}
