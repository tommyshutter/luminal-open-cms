<?php
/**
 * BlogManager legacy migrator: stand-alone copy of the SiteBlog body sanitizer.
 *
 * Original: sb_sanitize_body_html() from SiteBlog 1.1.x by Tim Morgan (Morphient AI).
 * Ported to Luminal CMS. Renamed lm_sanitize_body_html() so the migrator can run its dry-run
 * diff WITHOUT loading the whole engine (which has dependencies). The migrator prefers the engine's own
 * sb_sanitize_body_html() when that is loaded, so the two cannot disagree in production; this copy is the
 * fallback. Keep in step with BlogManager/siteblog/SiteBlogFunctions.php.
 *
 * Developed for & licensed to Brightborn Group for Luminal CMS by Tim Morgan & Morphient AI
 */
declare(strict_types=1);

function lm_sanitize_body_html(string $html, array $opts = []): string
{
    $html = trim($html);
    if ($html === '') return '';

    $keepClasses = !empty($opts['keep_classes']);
    $iframeHosts = array_map('strtolower', $opts['allow_iframe_hosts'] ?? []);

    // Elements kept as-is (subject to attribute filtering).
    static $allow = [
        'p', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'ul', 'ol', 'li',
        'blockquote', 'pre', 'code', 'hr', 'br', 'figure', 'figcaption',
        'table', 'thead', 'tbody', 'tfoot', 'tr', 'th', 'td', 'caption',
        'a', 'strong', 'em', 'b', 'i', 'u', 's', 'sup', 'sub', 'mark',
        'del', 'ins', 'abbr', 'img',
    ];
    // Elements removed together with their entire subtree.
    static $kill = [
        'script', 'style', 'noscript', 'form', 'input', 'button', 'select',
        'textarea', 'object', 'embed', 'link', 'meta', 'base', 'title',
        'svg', 'math', 'iframe',
    ];

    $dom  = new DOMDocument();
    $prev = libxml_use_internal_errors(true);
    $dom->loadHTML(
        '<?xml encoding="UTF-8"><div id="sb-sanitize-root">' . $html . '</div>',
        LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD
    );
    libxml_clear_errors();
    libxml_use_internal_errors($prev);

    $xp   = new DOMXPath($dom);
    $root = $xp->query('//*[@id="sb-sanitize-root"]')->item(0);
    if (!$root instanceof DOMElement) return '';

    // 1. Comments (primary Gutenberg-marker defence, belt-and-braces).
    foreach (iterator_to_array($xp->query('//comment()')) as $c) {
        $c->parentNode?->removeChild($c);
    }

    // 2. Kill-list — remove element + subtree. An <iframe> to a whitelisted
    //    host is rescued to a plain link so an embed isn't silently lost.
    foreach (iterator_to_array($xp->query('//*')) as $el) {
        if (!$el instanceof DOMElement || $el->parentNode === null) continue;
        $tag = strtolower($el->nodeName);
        if (!in_array($tag, $kill, true)) continue;
        if ($tag === 'iframe') {
            $src  = trim($el->getAttribute('src'));
            $host = strtolower((string) parse_url($src, PHP_URL_HOST));
            if ($host !== '' && in_array($host, $iframeHosts, true)) {
                $link = $dom->createElement('a');
                $link->setAttribute('href', $src);
                $link->textContent = $src;
                $p = $dom->createElement('p');
                $p->appendChild($link);
                $el->parentNode->replaceChild($p, $el);
                continue;
            }
        }
        $el->parentNode->removeChild($el);
    }

    // 3. Unwrap non-allowlisted elements (keep their children). Repeated
    //    passes because unwrapping can expose a nested non-allowlisted parent.
    $schemeOk = static function (string $url, bool $allowMailto): bool {
        $url = trim($url);
        if ($url === '') return false;
        if (str_starts_with($url, '/') || str_starts_with($url, '#')) return true;   // root-relative / anchor
        if (preg_match('/^(javascript|vbscript|data)\s*:/i', $url)) return false;
        if (preg_match('#^https?://#i', $url)) return true;
        if ($allowMailto && preg_match('/^mailto:/i', $url)) return true;
        // Scheme-relative or bare relative — treat relative as ok, reject unknown schemes.
        return (bool) !preg_match('/^[a-z][a-z0-9+.\-]*:/i', $url);
    };

    for ($pass = 0; $pass < 8; $pass++) {
        $changed = false;
        foreach (iterator_to_array($xp->query('//*')) as $el) {
            if (!$el instanceof DOMElement || $el->parentNode === null) continue;
            $tag = strtolower($el->nodeName);
            if ($tag === 'div' && $el->getAttribute('id') === 'sb-sanitize-root') continue;
            if (in_array($tag, $allow, true)) continue;
            // Unwrap.
            while ($el->firstChild) {
                $el->parentNode->insertBefore($el->firstChild, $el);
            }
            $el->parentNode->removeChild($el);
            $changed = true;
        }
        if (!$changed) break;
    }

    // 4. Attribute allowlist on survivors + on* strip + scheme checks.
    foreach (iterator_to_array($xp->query('//*')) as $el) {
        if (!$el instanceof DOMElement) continue;
        $tag = strtolower($el->nodeName);
        if ($tag === 'div' && $el->getAttribute('id') === 'sb-sanitize-root') continue;

        foreach (iterator_to_array($el->attributes ?? []) as $attr) {
            $name = strtolower($attr->nodeName);
            $val  = $attr->nodeValue ?? '';
            $keep = false;

            if ($name === 'title') {
                $keep = true;
            } elseif ($name === 'class' && $keepClasses) {
                $keep = true;
            } elseif ($tag === 'a' && $name === 'href') {
                $keep = $schemeOk($val, true);
            } elseif ($tag === 'a' && in_array($name, ['rel', 'target'], true)) {
                $keep = true;
            } elseif ($tag === 'img' && $name === 'src') {
                $keep = $schemeOk($val, false);
            } elseif ($tag === 'img' && in_array($name, ['alt', 'width', 'height'], true)) {
                $keep = true;
            } elseif ($tag === 'img' && $name === 'data-align') {
                // The post editor's resize/align control (D-292). Styling is
                // entirely in sb_article_css()'s `article img[data-align=…]`
                // rules, so only the four known values are worth keeping.
                $keep = in_array(strtolower($val), ['left', 'center', 'right', 'full'], true);
            } elseif (in_array($tag, ['td', 'th'], true) && in_array($name, ['colspan', 'rowspan'], true)) {
                $keep = true;
            } elseif ($tag === 'ol' && in_array($name, ['start', 'type'], true)) {
                $keep = true;
            }

            if (!$keep) {
                $el->removeAttribute($attr->nodeName);
            }
        }

        // Force rel=noopener on target=_blank links.
        if ($tag === 'a' && strtolower($el->getAttribute('target')) === '_blank') {
            $rel = trim($el->getAttribute('rel') . ' noopener');
            $el->setAttribute('rel', trim(preg_replace('/\s+/', ' ', $rel) ?? 'noopener'));
        }
        // An <a> whose href was rejected becomes a bare span-equivalent — unwrap it.
        if ($tag === 'a' && !$el->hasAttribute('href')) {
            while ($el->firstChild) {
                $el->parentNode?->insertBefore($el->firstChild, $el);
            }
            $el->parentNode?->removeChild($el);
        }
        // An <img> with no valid src is useless.
        if ($tag === 'img' && !$el->hasAttribute('src')) {
            $el->parentNode?->removeChild($el);
        }
    }

    // 5. Serialise the root's inner HTML.
    $out = '';
    foreach ($root->childNodes as $child) {
        $out .= $dom->saveHTML($child);
    }
    $out = preg_replace('/<\?xml encoding="UTF-8"\?>\s*/', '', $out) ?? $out;
    return trim($out);
}
