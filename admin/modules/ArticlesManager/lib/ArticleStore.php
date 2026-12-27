<?php
/**
 * ArticleStore — canonical article storage layer.
 *
 * Storage model: single JSON file at admin/data/ArticlesManager/articles.json
 *   { "articles": [ {...}, ... ], "updated_at": "..." }
 *
 * Why single-file: article counts are small (tens, maybe low hundreds per
 * site), JSON parse is fast, one atomic rename-on-write is safer than
 * shard-per-file when many readers are hitting the store. If a site ever
 * crosses 1k articles we shard — but none will.
 *
 * Article schema:
 *   slug            — URL-safe identifier (unique primary key)
 *   title           — display title
 *   eyebrow         — category label / kicker (UPPERCASE)
 *   excerpt         — short summary
 *   body_html       — full HTML body
 *   hero_image      — path to hero image (relative or absolute)
 *   hero_locked     — true = the owner supplied this picture; nothing automatic may replace it (hero_locked_at = when)
 *   tags            — array of tag slugs (shows, topics)
 *   category        — primary category slug
 *   author          — optional author name
 *   author_slug     — optional author slug
 *   published       — bool, false = draft, true = visible
 *   pinned          — bool, pinned articles sort first
 *   featured_home   — bool, THE one featured article for the /articles hero.
 *                     Setting true on any article clears it on all others.
 *   date            — ISO8601 published date
 *   updated_at      — ISO8601 last edit
 *   source          — 'pipeline' | 'hand-curated' | 'manual' | 'migration'
 *   external_url    — optional, for content that lives elsewhere
 *
 * @module  ArticlesManager
 * @version 1.0.0
 */
declare(strict_types=1);

namespace ArticlesManager;

class ArticleStore
{
    private string $dataDir;
    private string $storeFile;
    private string $archiveDir;

    public function __construct(string $siteRoot)
    {
        $this->dataDir    = $siteRoot . '/admin/data/ArticlesManager';
        $this->storeFile  = $this->dataDir . '/articles.json';
        $this->archiveDir = $this->dataDir . '/_archive';
        if (!is_dir($this->dataDir))   @mkdir($this->dataDir,   0775, true);
        if (!is_dir($this->archiveDir)) @mkdir($this->archiveDir, 0775, true);
    }

    // ─── Read ───────────────────────────────────────────────────────

    /** All articles — newest first, pinned override. */
    public function all(array $opts = []): array
    {
        $store = $this->loadStore();
        $items = $store['articles'] ?? [];

        if (!empty($opts['published_only'])) {
            $items = array_values(array_filter($items, fn($a) => !empty($a['published'])));
        }
        if (!empty($opts['category'])) {
            $cat = $opts['category'];
            $items = array_values(array_filter($items, fn($a) => ($a['category'] ?? '') === $cat));
        }
        if (!empty($opts['tag'])) {
            $tag = $opts['tag'];
            $items = array_values(array_filter($items, fn($a) => in_array($tag, $a['tags'] ?? [], true)));
        }
        if (!empty($opts['search'])) {
            $q = strtolower($opts['search']);
            $items = array_values(array_filter($items, function ($a) use ($q) {
                foreach (['title', 'eyebrow', 'excerpt', 'body_html'] as $f) {
                    if (stripos((string)($a[$f] ?? ''), $q) !== false) return true;
                }
                foreach ($a['tags'] ?? [] as $t) {
                    if (stripos($t, $q) !== false) return true;
                }
                return false;
            }));
        }

        // Sort: pinned first, then date desc
        usort($items, function ($a, $b) {
            $pa = !empty($a['pinned']) ? 1 : 0;
            $pb = !empty($b['pinned']) ? 1 : 0;
            if ($pa !== $pb) return $pb - $pa;
            return strcmp((string)($b['date'] ?? ''), (string)($a['date'] ?? ''));
        });

        if (!empty($opts['limit'])) {
            $items = array_slice($items, 0, (int)$opts['limit']);
        }
        return $items;
    }

    /** One article by slug. */
    public function get(string $slug): ?array
    {
        $items = ($this->loadStore())['articles'] ?? [];
        foreach ($items as $a) {
            if (($a['slug'] ?? '') === $slug) return $a;
        }
        return null;
    }

    /** Count + quick stats. */
    public function stats(): array
    {
        $items = ($this->loadStore())['articles'] ?? [];
        $pub = 0; $draft = 0; $pinned = 0;
        foreach ($items as $a) {
            if (!empty($a['published'])) $pub++; else $draft++;
            if (!empty($a['pinned']))    $pinned++;
        }
        $tags = [];
        foreach ($items as $a) {
            foreach ($a['tags'] ?? [] as $t) {
                $tags[$t] = ($tags[$t] ?? 0) + 1;
            }
        }
        arsort($tags);
        return [
            'total'      => count($items),
            'published'  => $pub,
            'draft'      => $draft,
            'pinned'     => $pinned,
            'top_tags'   => array_slice($tags, 0, 15, true),
        ];
    }

    // ─── Write ──────────────────────────────────────────────────────

    /**
     * Save (insert or update). Upsert by slug. Returns the stored record.
     *
     * $ownerHero. A hero the owner supplied is marked hero_locked: true. Every automatic writer
     * (the article pipelines through the agent bridge, the Migrator, any tool calling save() with the default) leaves a
     * locked article's hero_image and lock flag as stored. Only the editor paths that ARE the owner (the Articles
     * Manager editor and its hero tools, the Page Manager article editor) pass true.
     */
    public function save(array $article, ?string $keepStateFrom = null, bool $ownerHero = false): array
    {
        $article = $this->normalize($article);
        $slug    = $article['slug'];
        if ($slug === '') {
            throw new \InvalidArgumentException('ArticleStore::save — slug is required');
        }
        $this->revStatus = null;   // status of THIS save's revision only

        // one writer at a time over the whole read-modify-write (a second save used to overwrite the first).
        return $this->locked(function () use ($article, $slug, $keepStateFrom, $ownerHero): array {
        $store = $this->loadStore();
        $items = $store['articles'] ?? [];

        // $keepStateFrom (the slug being edited, '' = new) keeps the draft/published state as it is on disk NOW,
        // read under the lock, so a save can neither publish a draft nor unpublish a live article. null = as before.
        if ($keepStateFrom !== null) {
            $bySlug = array_column(array_reverse($items), null, 'slug');   // a duplicated slug: the first record counts, as below
            $live   = static fn($a): bool => !empty($a['published']) || !empty($a['is_published']);
            $from   = $bySlug[$keepStateFrom] ?? [];
            $target = $bySlug[$slug] ?? null;
            if ($target === null || (!$live($target) && $live($from))) $article['published'] = $live($from);
            elseif (array_key_exists('published', $target))            $article['published'] = $target['published'];
            else                                                       unset($article['published']);
        }

        // Enforce: only one article can be featured_home at a time.
        // If this save sets it true, clear it on every other article.
        if (!empty($article['featured_home'])) {
            foreach ($items as $i => $existing) {
                if (($existing['slug'] ?? '') !== $slug && !empty($existing['featured_home'])) {
                    $items[$i]['featured_home'] = false;
                    $items[$i]['updated_at']    = gmdate('c');
                }
            }
        }

        $found = false;
        foreach ($items as $i => $existing) {
            if (($existing['slug'] ?? '') === $slug) {
                // an owner-supplied hero is not repainted by anything automatic.
                if (!$ownerHero && !empty($existing['hero_locked'])) {
                    $article['hero_image'] = (string)($existing['hero_image'] ?? '');
                    unset($article['hero_locked'], $article['hero_locked_at']);
                }
                // Merge: new fields win, preserve untouched fields
                $items[$i] = array_merge($existing, $article);
                $items[$i]['updated_at'] = gmdate('c');
                $this->keepRevision($existing, $items[$i]);   // only when a tracked field changed; never blocks the save
                $article = $items[$i];
                $found = true;
                break;
            }
        }
        if (!$found) {
            if (empty($article['date']))       $article['date'] = gmdate('c');
            if (empty($article['updated_at'])) $article['updated_at'] = gmdate('c');
            $items[] = $article;
        }

        $store['articles']   = $items;
        $store['updated_at'] = gmdate('c');
        $this->writeStore($store);
        return $article;
        });
    }

    /** Return the single article flagged as featured on home, or null. Published only. */
    public function getFeaturedHome(): ?array
    {
        $store = $this->loadStore();
        foreach ($store['articles'] ?? [] as $a) {
            if (!empty($a['featured_home']) && !empty($a['published'])) return $a;
        }
        return null;
    }

    /** Delete by slug. Archives the record first. */
    public function delete(string $slug): bool
    {
        return $this->locked(function () use ($slug): bool {
        $store = $this->loadStore();
        $items = $store['articles'] ?? [];
        $removed = null;
        foreach ($items as $i => $a) {
            if (($a['slug'] ?? '') === $slug) {
                $removed = $a;
                array_splice($items, $i, 1);
                break;
            }
        }
        if (!$removed) return false;

        $archivePath = $this->archiveDir . '/' . $slug . '-' . date('Ymd-His') . '.json';
        file_put_contents($archivePath, json_encode($removed, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        $store['articles']   = $items;
        $store['updated_at'] = gmdate('c');
        $this->writeStore($store);
        return true;
        });
    }

    /** Bulk ingest — used by pipelines + migration. Upsert each. */
    public function ingestBatch(array $articles): int
    {
        $n = 0;
        foreach ($articles as $a) {
            try { $this->save($a); $n++; } catch (\Throwable $e) { /* skip bad */ }
        }
        return $n;
    }

    // ─── Revisions + write lock ─────────────────────────
    // admin/data/ArticlesManager/revisions/<safe slug>/<YYYYmmdd-HHMMSS-hex>.rev.json = {"rev":{…},"article":<the record that was replaced>}
    // Kept only when title, body_html, excerpt, hero_image, category, tags or author changed. The FIRST one kept for an article
    // is its origin ("origin":true) and is never pruned; the newest REV_KEEP others are kept. Pruning never leaves that folder.
    public const REV_KEEP   = 25;
    public const REV_FIELDS = ['title', 'body_html', 'excerpt', 'hero_image', 'category', 'tags', 'author'];
    private const REV_FILE_RE = '/^\d{8}-\d{6}-[0-9a-f]{4,12}\.rev\.json$/';
    private int $lockDepth = 0;
    private ?array $revStatus = null;

    public function getRevisionsDir(): string { return $this->dataDir . '/revisions'; }
    /** What the revision step of the latest save() did: ['kept'=>bool,'file'=>?,'error'=>?,'reason'=>?]. null = not run. */
    public function lastRevisionStatus(): ?array { return $this->revStatus; }

    /** Folder name for a slug. A clean slug is its own name; anything else gets a hashed name that no clean slug can equal. */
    public static function revisionDirName(string $slug): string
    {
        $clean = preg_replace('/[^a-z0-9\-_]/i', '', $slug);
        if ($clean !== '' && $clean === $slug && strlen($clean) <= 120) return $clean;
        return substr($clean, 0, 60) . '~' . substr(sha1($slug), 0, 12);
    }

    private function sv($v): string { return is_scalar($v) ? (string)$v : ''; }

    private function trackedChanged(array $old, array $new): bool
    {
        foreach (self::REV_FIELDS as $f) {
            if ($f === 'tags') {
                if (json_encode(array_values((array)($old['tags'] ?? []))) !== json_encode(array_values((array)($new['tags'] ?? [])))) return true;
                continue;
            }
            if ($this->sv($old[$f] ?? '') !== $this->sv($new[$f] ?? '')) return true;
        }
        return false;
    }

    private function ownIfRoot(string $path): void
    {
        if (function_exists('posix_getuid') && posix_getuid() === 0) { @chown($path, 'www-data'); @chgrp($path, 'www-data'); }
    }

    /** @return string[] valid revision file names in a folder, oldest first */
    private function revFiles(string $dir): array
    {
        $out = [];
        foreach ((array)@scandir($dir) as $f) {
            if (is_string($f) && preg_match(self::REV_FILE_RE, $f) && is_file($dir . '/' . $f) && !is_link($dir . '/' . $f)) $out[] = $f;
        }
        sort($out, SORT_STRING);
        return $out;
    }

    /**
     * Keep $previous (the record about to be replaced) as a revision of $next's slug, if a tracked field differs.
     * Never throws: a failed write is returned/recorded (lastRevisionStatus) and the save goes on.
     */
    public function keepRevision(array $previous, array $next): array
    {
        $st = ['kept' => false, 'file' => null, 'error' => null, 'reason' => null];
        try {
            if (!$this->trackedChanged($previous, $next)) { $st['reason'] = 'unchanged'; return $this->revStatus = $st; }
            $slug = $this->sv($next['slug'] ?? '') !== '' ? $this->sv($next['slug']) : $this->sv($previous['slug'] ?? '');
            if ($slug === '') throw new \RuntimeException('no slug');
            $base = $this->getRevisionsDir();
            $dir  = $base . '/' . self::revisionDirName($slug);
            foreach ([$base, $dir] as $d) {
                if (!is_dir($d)) {
                    if (!@mkdir($d, 0775, true) && !is_dir($d)) throw new \RuntimeException('cannot create ' . basename($d));
                    $this->ownIfRoot($d);
                }
            }
            $existing = $this->revFiles($dir);
            $json = json_encode(
                ['rev' => ['slug' => $slug, 'kept_at' => gmdate('c'), 'origin' => !$existing], 'article' => $previous],
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
            );
            if ($json === false) throw new \RuntimeException('cannot encode the record');
            $path = null;
            for ($try = 0; $try < 8 && $path === null; $try++) {
                $us   = (int)((microtime(true) - floor(microtime(true))) * 1000000);
                $name = date('Ymd-His') . '-' . sprintf('%05x', $us) . bin2hex(random_bytes(1)) . '.rev.json';
                $fh   = @fopen($dir . '/' . $name, 'x');           // 'x' = never overwrite a revision
                if ($fh) { $path = $dir . '/' . $name; $st['file'] = $name; }
            }
            if ($path === null) throw new \RuntimeException('cannot create the revision file (folder not writable?)');
            $w = @fwrite($fh, $json); @fclose($fh);
            if ($w === false || $w < strlen($json)) { @unlink($path); throw new \RuntimeException('revision write was incomplete'); }
            @chmod($path, 0664); $this->ownIfRoot($path);
            $st['kept'] = true;
            if (count($existing) + 1 > self::REV_KEEP + 1) $this->pruneRevisions($dir);
        } catch (\Throwable $e) {
            $st['kept']  = false;
            $st['error'] = $e->getMessage();
            @error_log('ArticleStore revision: ' . $e->getMessage());
        }
        return $this->revStatus = $st;
    }

    /** Origin stays; of the rest the newest REV_KEEP stay. Only ever touches files in $dir that match the revision name. */
    private function pruneRevisions(string $dir): void
    {
        $files = $this->revFiles($dir);
        if (count($files) <= self::REV_KEEP + 1) return;
        $first = substr($files[0], 0, 15);
        $origin = null;
        foreach ($files as $f) {                         // origin is among the oldest second (names tie inside one second)
            if (substr($f, 0, 15) !== $first) break;
            $d = json_decode((string)@file_get_contents($dir . '/' . $f), true);
            if (is_array($d) && !empty($d['rev']['origin'])) { $origin = $f; break; }
        }
        if ($origin === null) $origin = $files[0];
        $rest = array_values(array_diff($files, [$origin]));
        foreach (array_slice($rest, 0, max(0, count($rest) - self::REV_KEEP)) as $f) @unlink($dir . '/' . $f);
    }

    /** Newest first: [{file, origin, kept_at, title}]. */
    public function listRevisions(string $slug): array
    {
        $dir = $this->getRevisionsDir() . '/' . self::revisionDirName($slug);
        $out = [];
        foreach (array_reverse($this->revFiles($dir)) as $f) {
            $d = json_decode((string)@file_get_contents($dir . '/' . $f), true);
            if (!is_array($d)) continue;
            $out[] = ['file' => $f, 'origin' => !empty($d['rev']['origin']), 'kept_at' => $this->sv($d['rev']['kept_at'] ?? ''), 'title' => $this->sv($d['article']['title'] ?? '')];
        }
        return $out;
    }

    /** One revision's record (the tracked fields only), or null.  */
    public function readRevision(string $slug, string $file): ?array
    {
        if (!preg_match(self::REV_FILE_RE, $file)) return null;
        $dir = $this->getRevisionsDir() . '/' . self::revisionDirName($slug);
        $p   = $dir . '/' . $file;
        if (!is_file($p) || is_link($p)) return null;
        $rd = realpath($dir); $rp = realpath($p);
        if ($rd === false || $rp === false || strpos($rp, $rd . DIRECTORY_SEPARATOR) !== 0) return null;
        $d = json_decode((string)@file_get_contents($p), true);
        if (!is_array($d) || !is_array($d['article'] ?? null)) return null;
        $a = $d['article'];
        $rec = [];
        foreach (self::REV_FIELDS as $f) $rec[$f] = $f === 'tags' ? array_values(array_map([$this, 'sv'], (array)($a['tags'] ?? []))) : $this->sv($a[$f] ?? '');
        return ['file' => $file, 'origin' => !empty($d['rev']['origin']), 'kept_at' => $this->sv($d['rev']['kept_at'] ?? ''), 'article' => $rec];
    }

    /** A renamed article takes its history with it. Moves the folder, or merges file by file when the new name already has one. */
    public function moveRevisions(string $oldSlug, string $newSlug): void
    {
        try {
            $b = $this->getRevisionsDir();
            $o = $b . '/' . self::revisionDirName($oldSlug); $n = $b . '/' . self::revisionDirName($newSlug);
            if ($o === $n || !is_dir($o)) return;
            if (!is_dir($n)) { if (@rename($o, $n)) return; }
            if (!is_dir($n) && !@mkdir($n, 0775, true)) return;
            foreach ($this->revFiles($o) as $f) { if (!file_exists($n . '/' . $f)) @rename($o . '/' . $f, $n . '/' . $f); }
            @rmdir($o);
        } catch (\Throwable $e) { @error_log('ArticleStore moveRevisions: ' . $e->getMessage()); }
    }

    /** Run $fn holding an exclusive lock (re-entrant). If the lock cannot be had in 15 s it runs unlocked, as before. */
    private function locked(callable $fn)
    {
        if ($this->lockDepth > 0) return $fn();
        $fh = null;
        $f = $this->dataDir . '/.articles.lock';
        $isNew = !is_file($f);
        $fh = @fopen($f, 'c') ?: (is_file($f) ? @fopen($f, 'r') : false);   // flock works on a read-only handle too
        if ($fh) {
            if ($isNew) { @chmod($f, 0664); $this->ownIfRoot($f); }
            $until = microtime(true) + 15;
            while (!@flock($fh, LOCK_EX | LOCK_NB)) {
                if (microtime(true) > $until) { @fclose($fh); $fh = null; break; }
                usleep(15000);
            }
        }
        $this->lockDepth = 1;
        try { return $fn(); }
        finally {
            $this->lockDepth = 0;
            if ($fh) { @flock($fh, LOCK_UN); @fclose($fh); }
        }
    }

    // ─── Internals ──────────────────────────────────────────────────

    private function loadStore(): array
    {
        if (!is_file($this->storeFile)) {
            return ['articles' => [], 'updated_at' => null];
        }
        $raw = @file_get_contents($this->storeFile);
        if ($raw === false) return ['articles' => [], 'updated_at' => null];
        $data = json_decode($raw, true);
        if (!is_array($data)) return ['articles' => [], 'updated_at' => null];
        if (!isset($data['articles']) || !is_array($data['articles'])) $data['articles'] = [];
        return $data;
    }

    private function writeStore(array $data): void
    {
        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $tmp  = $this->storeFile . '.tmp';
        file_put_contents($tmp, $json, LOCK_EX);
        rename($tmp, $this->storeFile);
        @chmod($this->storeFile, 0664);
        if (function_exists('posix_getuid') && posix_getuid() === 0) {
            @chown($this->storeFile, 'www-data');
            @chgrp($this->storeFile, 'www-data');
        }
        // Where draft pages are hidden, the published llms files follow the article list.
        if (defined('SITE_ROOT') && is_file(SITE_ROOT . '/includes/llms.php')) {
            $ss = json_decode((string)@file_get_contents(SITE_ROOT . '/admin/data/site-settings.json'), true);
            if (is_array($ss) && ($ss['hide_draft_pages'] ?? null) === true) {
                require_once SITE_ROOT . '/includes/llms.php';
                llms_refresh_published();
            }
        }
    }

    private function normalize(array $a): array
    {
        $slug = $a['slug'] ?? '';
        if ($slug === '' && !empty($a['title'])) {
            $slug = strtolower(preg_replace('/[^a-z0-9]+/i', '-', trim((string)$a['title'])));
            $slug = trim(preg_replace('/-+/', '-', $slug), '-');
        }
        $out = [
            'slug'         => $slug,
            'title'        => (string)($a['title']        ?? ''),
            'eyebrow'      => strtoupper(trim((string)($a['eyebrow'] ?? ''))),
            'excerpt'      => (string)($a['excerpt']      ?? ''),
            'body_html'    => (string)($a['body_html']    ?? ''),
            'hero_image'   => (string)($a['hero_image']   ?? ''),
            'tags'         => array_values(array_filter(array_map('trim', (array)($a['tags'] ?? [])))),
            'category'     => (string)($a['category']     ?? ''),
            'author'       => (string)($a['author']       ?? ''),
            'author_slug'  => (string)($a['author_slug']  ?? ''),
            'published'    => !empty($a['published']),
            'pinned'       => !empty($a['pinned']),
            'featured_home' => !empty($a['featured_home']),
            'date'         => (string)($a['date']         ?? ''),
            'updated_at'   => (string)($a['updated_at']   ?? ''),
            'source'       => (string)($a['source']       ?? 'manual'),
            'external_url' => (string)($a['external_url'] ?? ''),
        ];
        // the article's own CSS and JS. Only when the caller sent them, so a save that does not know about
        // them (a pin, a publish, the Migrator) leaves what is stored untouched: save() merges over the old record.
        foreach (['css', 'js'] as $k) {
            if (array_key_exists($k, $a)) $out[$k] = is_scalar($a[$k]) ? (string)$a[$k] : '';
        }
        // hero_locked / hero_locked_at — also only when the caller sent them (a partial save never clears the lock).
        if (array_key_exists('hero_locked', $a))    $out['hero_locked']    = !empty($a['hero_locked']) && $a['hero_locked'] !== 'false';
        if (array_key_exists('hero_locked_at', $a)) $out['hero_locked_at'] = is_scalar($a['hero_locked_at']) ? (string)$a['hero_locked_at'] : '';
        return $out;
    }

    public function getStoreFile(): string { return $this->storeFile; }
    public function getDataDir(): string { return $this->dataDir; }
}
