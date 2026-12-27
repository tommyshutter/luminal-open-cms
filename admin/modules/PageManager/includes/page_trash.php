<?php
/**
 * Luminal CMS — Page Manager: Page Trash (move to Trash, list, restore, delete for good)
 *
 * One shared library for every code path that deletes a page, and for the Trash panel's own API
 * (api/page-trash.php). Pure functions: no output, no exit, no session writes. Needs no shell
 * commands (rename / mkdir / file_put_contents only), so it runs on shared hosting, PHP 8.0+.
 *
 * What a delete does (verified against PageManager.php, api.php, api/delete_page_dir.php):
 *   1. admin/data/pages/<slug>/  ->  admin/data/pages/pages_trash/<slug>--YYYYMMDD-HHMMSS/   (rename, never a copy)
 *   2. menu items whose "slug" is <slug> leave admin/data/menu/menu_items.json
 *   3. NEW: a small record, <trash folder>/.trash-meta.json, keeps what the delete changed (the menu item exactly as
 *      it was, with its place in the list, whether it was the home page, who and when), so Restore can put it back.
 * Nothing else changes: the sitemap, llms.txt and the page lists read the folder live; the home page setting
 * (site-settings.json home_page_slug) is NOT touched by a delete, and a restore never changes it either.
 *
 * The dot-file is hidden from every glob("*.json") and from the page lists; Restore removes it, so a restored
 * folder holds exactly the files it held when it was deleted.
 *
 * @module PageManager
 * @file   /admin/modules/PageManager/includes/page_trash.php
 */
declare(strict_types=1);

if (!defined('SITE_ROOT')) {
    define('SITE_ROOT', realpath(__DIR__ . '/../../../..') ?: dirname(__DIR__, 4));
}

if (!defined('PMT_META')) define('PMT_META', '.trash-meta.json');

if (!function_exists('pmt_pages_dir')) {

function pmt_pages_dir(): string { return SITE_ROOT . '/admin/data/pages'; }
function pmt_trash_dir(): string { return pmt_pages_dir() . '/pages_trash'; }
function pmt_menu_file(): string { return SITE_ROOT . '/admin/data/menu/menu_items.json'; }

/** A page address: letters, digits, hyphen, underscore. "pages_trash" is the Trash itself, never an address. */
function pmt_slug_ok(string $s): bool {
    return (bool)preg_match('/^[A-Za-z0-9_-]{1,120}$/', $s) && strtolower($s) !== 'pages_trash';
}

function pmt_err(string $msg, array $more = []): array { return ['ok' => false, 'error' => $msg] + $more; }

/* ───────────────────────── who is asking ───────────────────────── */

function pmt_actor(): array {
    $uid = (string)($_SESSION['user_id'] ?? '');
    $role = function_exists('getUserRole') ? (string)getUserRole() : '';
    return ['uid' => $uid, 'role' => $role];
}
/** May this person delete for good, restore under any address and read the whole Trash? (admin and above) */
function pmt_is_admin(): bool { return function_exists('hasRole') && hasRole('admin'); }

/**
 * Cross-site check for writes that arrive through PageManager.php, using the same verdict function as
 * admin/includes/csrf_gate.php. Returns a reason or null.
 */
function pmt_csrf_reason(): ?string {
    if (!function_exists('lum_csrf_verdict') || !function_exists('lum_csrf_self_host')) return null;   // no gate on this install
    if (defined('LUM_CSRF_GATE') && in_array(strtolower((string)LUM_CSRF_GATE), ['off', 'report'], true)) return null;
    return lum_csrf_verdict((string)($_SERVER['REQUEST_METHOD'] ?? 'POST'), lum_csrf_self_host(),
        (string)($_SERVER['HTTP_SEC_FETCH_SITE'] ?? ''), (string)($_SERVER['HTTP_ORIGIN'] ?? ''), (string)($_SERVER['HTTP_REFERER'] ?? ''));
}

/* ───────────────────────── small file helpers ───────────────────────── */

/** Write a file atomically: unique temp file beside it, mode and owner copied from $like (or 0664), then rename. */
function pmt_write_atomic(string $path, string $data, ?string $like = null): bool {
    $dir = dirname($path);
    try { $rnd = bin2hex(random_bytes(5)); } catch (\Throwable $e) { $rnd = (string)mt_rand(100000, 999999); }
    $tmp = $dir . '/.' . basename($path) . '.' . $rnd . '.tmp';
    if (@file_put_contents($tmp, $data) === false) { @unlink($tmp); return false; }
    $src = ($like !== null && is_file($like)) ? $like : (is_file($path) ? $path : null);
    if ($src !== null) {
        $st = @stat($src);
        if ($st) {
            @chmod($tmp, $st['mode'] & 0777);
            if (function_exists('posix_geteuid') && @posix_geteuid() === 0) { @chown($tmp, $st['uid']); @chgrp($tmp, $st['gid']); }
        }
    } else {
        @chmod($tmp, 0664);
    }
    if (!@rename($tmp, $path)) { @unlink($tmp); return false; }
    return true;
}

/** An exclusive lock on a file in $dir for the length of a read-modify-write. Returns a handle (or null if locks are unavailable). */
function pmt_lock(string $dir, string $name = '.pmt.lock') {
    if (!is_dir($dir)) return null;
    $h = @fopen($dir . '/' . $name, 'c');
    if ($h) { @flock($h, LOCK_EX); return $h; }
    return null;
}
function pmt_unlock($h): void { if ($h) { @flock($h, LOCK_UN); @fclose($h); } }

/** Remove a folder and everything in it. Never follows a symlink (a link is unlinked, its target is left alone). */
function pmt_rrmdir(string $dir): bool {
    if (is_link($dir)) return @unlink($dir);
    if (!is_dir($dir)) return true;
    $ok = true;
    foreach (scandir($dir) ?: [] as $f) {
        if ($f === '.' || $f === '..') continue;
        $p = $dir . '/' . $f;
        if (is_dir($p) && !is_link($p)) { if (!pmt_rrmdir($p)) $ok = false; }
        elseif (!@unlink($p)) $ok = false;
    }
    return @rmdir($dir) && $ok;
}

/* ───────────────────────── names ───────────────────────── */

/**
 * Read a Trash folder name. "<slug>--20261220-153000" (the normal form), with an optional "-2" when the same page was
 * trashed twice in one second; older odd forms such as "<slug>--dedupe-20260826" (a date, no time) and names with no
 * date at all. Returns slug, and the stamp as 'Ymd', 'His' (null when absent).
 */
function pmt_parse_name(string $n): array {
    $out = ['slug' => $n, 'date' => null, 'time' => null];
    $p = strrpos($n, '--');
    if ($p !== false && $p > 0) {
        $right = substr($n, $p + 2);
        if (preg_match('/^(?:(.*?)-)?(\d{8})(?:-(\d{6}))?(?:-(\d{1,3}))?$/', $right, $m)) {
            $d = $m[2];
            if (checkdate((int)substr($d, 4, 2), (int)substr($d, 6, 2), (int)substr($d, 0, 4))) {
                $out['slug'] = substr($n, 0, $p);
                $out['date'] = $d;
                $out['time'] = (isset($m[3]) && $m[3] !== '' && (int)substr($m[3], 0, 2) < 24 && (int)substr($m[3], 2, 2) < 60 && (int)substr($m[3], 4, 2) < 60) ? $m[3] : null;
            }
        }
    }
    return $out;
}

/** Every Trash folder name (dot names, files and links skipped). */
function pmt_folders(): array {
    $t = pmt_trash_dir();
    $out = [];
    if (!is_dir($t)) return $out;
    foreach (scandir($t) ?: [] as $f) {
        if ($f === '' || $f[0] === '.') continue;
        if (strpbrk($f, "/\\\0") !== false) continue;
        $p = $t . '/' . $f;
        if (is_link($p) || !is_dir($p)) continue;
        $out[] = $f;
    }
    return $out;
}

/**
 * A folder name the caller sent, checked by EXACT match against what is really in the Trash: no path is ever built from
 * request text that is not in that list, so "../", slashes, dots, NUL bytes and look-alikes all fail the same way.
 * Returns the full path or null.
 */
function pmt_folder_path(string $name): ?string {
    if ($name === '' || strlen($name) > 255 || strpbrk($name, "/\\\0") !== false || $name[0] === '.') return null;
    if (!in_array($name, pmt_folders(), true)) return null;
    return pmt_trash_dir() . '/' . $name;
}

function pmt_site_tz(): \DateTimeZone {
    $f = SITE_ROOT . '/admin/data/site-settings.json';
    $ss = is_file($f) ? json_decode((string)@file_get_contents($f), true) : null;
    $tz = is_array($ss) ? (string)($ss['timezone'] ?? '') : '';
    if ($tz !== '' && in_array($tz, \DateTimeZone::listIdentifiers(), true)) return new \DateTimeZone($tz);
    return new \DateTimeZone(date_default_timezone_get());
}

/** "Today at 3:42 pm", "Yesterday at 9:05 am", "Mon 14 Dec 2026, 1:30 pm" in the site's own time. */
function pmt_when_text(?int $epoch, ?string $dateOnly = null): string {
    $tz = pmt_site_tz();
    if ($epoch === null && $dateOnly !== null) {
        $d = \DateTimeImmutable::createFromFormat('!Ymd', $dateOnly, new \DateTimeZone(date_default_timezone_get()));
        return $d ? $d->format('j M Y') . ' (time not recorded)' : 'Date not recorded';
    }
    if ($epoch === null) return 'Date not recorded';
    $now = new \DateTimeImmutable('now', $tz);
    $t = (new \DateTimeImmutable('@' . $epoch))->setTimezone($tz);
    $clock = ltrim($t->format('g:i a'), '0');
    $days = (int)$now->setTime(0, 0)->diff($t->setTime(0, 0))->format('%r%a');
    if ($days === 0) return 'Today at ' . $clock;
    if ($days === -1) return 'Yesterday at ' . $clock;
    return $t->format('D j M Y') . ', ' . $clock;
}

function pmt_size_text(int $b): string {
    if ($b < 1024) return $b . ' B';
    if ($b < 1048576) return number_format($b / 1024, $b < 10240 ? 1 : 0) . ' KB';
    return number_format($b / 1048576, 1) . ' MB';
}

/* ───────────────────────── reading a trashed folder ───────────────────────── */

function pmt_read_meta(string $dir): ?array {
    $f = $dir . '/' . PMT_META;
    if (!is_file($f) || is_link($f)) return null;
    $j = json_decode((string)@file_get_contents($f), true);
    return is_array($j) ? $j : null;
}

/** [size in bytes, file count] of a trashed folder, the record file not counted. Capped so a huge folder cannot stall the list. */
function pmt_dir_size(string $dir): array {
    $size = 0; $n = 0; $seen = 0;
    try {
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $fi) {
            if (++$seen > 5000) break;
            if (!$fi->isFile() || $fi->isLink() || $fi->getFilename() === PMT_META) continue;
            $size += (int)$fi->getSize(); $n++;
        }
    } catch (\Throwable $e) { /* unreadable folder: show what we have */ }
    return [$size, $n];
}

/** The page JSON of a trashed folder: <slug>.json first, else the newest *.rev.json, else the newest *.json. Null when there is none. */
function pmt_page_json(string $dir, string $slug): ?array {
    $cand = [];
    if ($slug !== '' && is_file($dir . '/' . $slug . '.json')) $cand[] = $dir . '/' . $slug . '.json';
    $revs = glob($dir . '/*.rev.json') ?: [];
    usort($revs, fn($a, $b) => ((int)@filemtime($b)) <=> ((int)@filemtime($a)));
    $all = glob($dir . '/*.json') ?: [];
    usort($all, fn($a, $b) => ((int)@filemtime($b)) <=> ((int)@filemtime($a)));
    foreach (array_merge($cand, $revs, $all) as $f) {
        if (!is_file($f) || is_link($f)) continue;
        $j = json_decode((string)@file_get_contents($f), true);
        if (is_array($j)) return $j;
    }
    return null;
}

function pmt_title_of(?array $pj, string $fallback): string {
    $t = is_array($pj) ? trim((string)($pj['page_title'] ?? $pj['title'] ?? '')) : '';
    $t = html_entity_decode($t, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $t = trim(preg_replace('/\s+/u', ' ', strip_tags($t)) ?? $t);
    if ($t === '') $t = $fallback;
    return function_exists('mb_substr') ? mb_substr($t, 0, 200) : substr($t, 0, 200);
}

/** Pages folder names, lowercased, for the "is this address taken" test (also catches a case-only clash). */
function pmt_taken_set(): array {
    $set = [];
    foreach (scandir(pmt_pages_dir()) ?: [] as $d) { if ($d !== '.' && $d !== '..') $set[strtolower($d)] = true; }
    return $set;
}
function pmt_taken(string $slug): bool { return isset(pmt_taken_set()[strtolower($slug)]); }

/** The Trash, newest first. */
function pmt_list(): array {
    $t = pmt_trash_dir();
    $taken = is_dir(pmt_pages_dir()) ? pmt_taken_set() : [];
    $rows = [];
    foreach (pmt_folders() as $name) {
        $dir = $t . '/' . $name;
        $pn = pmt_parse_name($name);
        $meta = pmt_read_meta($dir);
        $slug = $pn['slug'];
        if ($meta && isset($meta['slug']) && is_string($meta['slug']) && pmt_slug_ok($meta['slug'])) $slug = $meta['slug'];
        $pj = pmt_page_json($dir, $slug);
        [$size, $files] = pmt_dir_size($dir);
        $epoch = null; $precision = 'none';
        if ($meta && isset($meta['trashed_at']) && is_int($meta['trashed_at'])) { $epoch = $meta['trashed_at']; $precision = 'second'; }
        elseif ($pn['date'] !== null && $pn['time'] !== null) {
            $d = \DateTimeImmutable::createFromFormat('!YmdHis', $pn['date'] . $pn['time'], new \DateTimeZone(date_default_timezone_get()));
            if ($d) { $epoch = $d->getTimestamp(); $precision = 'second'; }
        } elseif ($pn['date'] !== null) $precision = 'day';
        $when = pmt_when_text($epoch, $precision === 'day' ? $pn['date'] : null);
        $mt = (int)@filemtime($dir);
        $menuRecorded = $meta && isset($meta['menu']['items']) && is_array($meta['menu']['items']);
        $rows[] = [
            'folder'        => $name,
            'slug'          => $slug,
            'slug_ok'       => pmt_slug_ok($slug),
            'title'         => pmt_title_of($pj, $slug),
            'has_page_file' => $pj !== null,
            'trashed_at'    => $epoch,
            'when'          => $when,
            'when_precision'=> $precision,
            'size'          => $size,
            'size_text'     => pmt_size_text($size),
            'files'         => $files,
            'taken'         => pmt_slug_ok($slug) && isset($taken[strtolower($slug)]),
            'was_home'      => (bool)($meta['home'] ?? false),
            'menu_recorded' => $menuRecorded,
            'was_in_menu'   => $menuRecorded && count($meta['menu']['items']) > 0,
            'has_record'    => $meta !== null,
            'suggest'       => pmt_slug_ok($slug) ? pmt_suggest($slug) : pmt_suggest(preg_replace('/[^A-Za-z0-9_-]+/', '-', $slug) ?: 'page'),
            '_sort'         => $epoch ?? ($pn['date'] !== null ? (int)strtotime($pn['date']) : 0),
            '_mt'           => $mt,
        ];
    }
    usort($rows, fn($a, $b) => [$b['_sort'], $b['_mt'], $b['folder']] <=> [$a['_sort'], $a['_mt'], $a['folder']]);
    $count = [];
    foreach ($rows as $r) $count[strtolower($r['slug'])] = ($count[strtolower($r['slug'])] ?? 0) + 1;
    foreach ($rows as &$r) { $r['same_slug_total'] = $count[strtolower($r['slug'])]; unset($r['_sort'], $r['_mt']); }
    unset($r);
    return $rows;
}

/* ───────────────────────── home page and menu ───────────────────────── */

function pmt_home_slug(): string {
    $f = SITE_ROOT . '/admin/data/site-settings.json';
    $ss = is_file($f) ? json_decode((string)@file_get_contents($f), true) : null;
    $h = is_array($ss) ? trim((string)($ss['home_page_slug'] ?? '')) : '';
    return $h !== '' ? $h : 'home';   // page.php / the header fall back to "home" when nothing is set
}

/** Read the menu file. [list, wrapped, raw]. null when the file exists but cannot be read as JSON (we never overwrite that). */
function pmt_menu_read(): ?array {
    $f = pmt_menu_file();
    if (!is_file($f)) return [[], false, []];
    $raw = json_decode((string)@file_get_contents($f), true);
    if (!is_array($raw)) return null;
    $wrapped = isset($raw['items']) && is_array($raw['items']);
    return [array_values($wrapped ? $raw['items'] : $raw), $wrapped, $raw];
}
function pmt_menu_write(array $list, bool $wrapped, array $raw): bool {
    $f = pmt_menu_file();
    if (!is_dir(dirname($f)) && !@mkdir(dirname($f), 0775, true)) return false;
    $save = $wrapped ? array_merge($raw, ['items' => array_values($list)]) : array_values($list);
    return pmt_write_atomic($f, json_encode($save, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $f);
}
function pmt_item_ref($it): array {
    return is_array($it) ? ['slug' => (string)($it['slug'] ?? ''), 'url' => (string)($it['url'] ?? ($it['href'] ?? '')), 'title' => (string)($it['title'] ?? '')] : ['slug' => '', 'url' => '', 'title' => ''];
}
function pmt_ref_matches(array $ref, $it): bool {
    if (!is_array($it)) return false;
    $c = pmt_item_ref($it);
    if ($ref['slug'] !== '' && $c['slug'] === $ref['slug'] && ($ref['url'] === '' || $c['url'] === $ref['url'])) return true;
    return $ref['slug'] === '' && $ref['url'] !== '' && $c['url'] === $ref['url'] && $c['title'] === $ref['title'];
}

/**
 * Take a page's menu item(s) out of the menu (same rule the old delete used: the item's "slug" is the page's slug) and return
 * a record of exactly what was removed and where: the item as it was, its place in the list, and its neighbours.
 * $write=false only reads the record (used by paths that never touched the menu).
 */
function pmt_menu_take(string $slug, bool $write = true): array {
    $rec = ['items' => [], 'count_before' => 0, 'wrapped' => false, 'removed' => 0, 'error' => null];
    $lock = $write ? pmt_lock(dirname(pmt_menu_file()), '.menu.lock') : null;
    try {
        $m = pmt_menu_read();
        if ($m === null) { $rec['error'] = 'The menu file could not be read, so the menu was left alone.'; return $rec; }
        [$list, $wrapped, $raw] = $m;
        $rec['count_before'] = count($list); $rec['wrapped'] = $wrapped;
        $gone = [];
        foreach ($list as $i => $it) if (is_array($it) && (string)($it['slug'] ?? '') === $slug) $gone[$i] = true;
        if (!$gone) return $rec;
        foreach ($gone as $i => $_) {
            $prev = null; for ($j = $i - 1; $j >= 0; $j--) if (!isset($gone[$j])) { $prev = pmt_item_ref($list[$j]); break; }
            $next = null; for ($j = $i + 1; $j < count($list); $j++) if (!isset($gone[$j])) { $next = pmt_item_ref($list[$j]); break; }
            $rec['items'][] = ['index' => $i, 'item' => $list[$i], 'after' => $prev, 'before' => $next];
        }
        $rec['removed'] = count($gone);
        if ($write) {
            $kept = [];
            foreach ($list as $i => $it) if (!isset($gone[$i])) $kept[] = $it;
            if (!pmt_menu_write($kept, $wrapped, $raw)) { $rec['error'] = 'The menu item could not be removed (the menu file is not writable).'; $rec['removed'] = 0; }
        }
        return $rec;
    } finally { pmt_unlock($lock); }
}

/** Retarget a recorded menu item to a new address: only a link that points at the old page is changed. */
function pmt_retarget_item(array $it, string $old, string $new): array {
    if ((string)($it['slug'] ?? '') === $old) $it['slug'] = $new;
    foreach (['url', 'href'] as $k) {
        if (!isset($it[$k]) || !is_string($it[$k])) continue;
        $u = $it[$k];
        $u2 = preg_replace('~([?&]p=)' . preg_quote(rawurlencode($old), '~') . '(?=$|[&#])~', '${1}' . $new, $u);
        if ($u2 === $u && $u === '/' . $old) $u2 = '/' . $new;
        $it[$k] = (string)$u2;
    }
    return $it;
}

/**
 * Put a page's menu item back. With a record: the item as it was, after its old neighbour (else before the next one,
 * else at its old number, clamped). Without one: a plain page item at the end. Never adds a second item for the same page.
 * Returns ['mode'=>'position'|'index'|'added'|'already'|'failed', 'position'=>int, 'of'=>int, 'error'=>?string]
 */
function pmt_menu_put_back(?array $meta, string $oldSlug, string $newSlug, string $title): array {
    $lock = pmt_lock(dirname(pmt_menu_file()), '.menu.lock');
    try {
        $m = pmt_menu_read();
        if ($m === null) return ['mode' => 'failed', 'error' => 'The menu file could not be read, so the menu was left alone.'];
        [$list, $wrapped, $raw] = $m;
        foreach ($list as $it) if (is_array($it) && (string)($it['slug'] ?? '') === $newSlug) return ['mode' => 'already', 'position' => 0, 'of' => count($list)];
        $recs = ($meta && isset($meta['menu']['items']) && is_array($meta['menu']['items'])) ? $meta['menu']['items'] : [];
        $mode = 'added'; $first = null;
        if ($recs) {
            $mode = 'index';
            foreach ($recs as $r) {
                if (!is_array($r) || !isset($r['item']) || !is_array($r['item'])) continue;
                $item = $newSlug === $oldSlug ? $r['item'] : pmt_retarget_item($r['item'], $oldSlug, $newSlug);
                $at = null;
                if (!empty($r['after']) && is_array($r['after'])) foreach ($list as $i => $it) if (pmt_ref_matches($r['after'], $it)) { $at = $i + 1; $mode = 'position'; break; }
                if ($at === null && !empty($r['before']) && is_array($r['before'])) foreach ($list as $i => $it) if (pmt_ref_matches($r['before'], $it)) { $at = $i; $mode = 'position'; break; }
                if ($at === null) $at = max(0, min((int)($r['index'] ?? count($list)), count($list)));
                array_splice($list, $at, 0, [$item]);
                if ($first === null) $first = $at;
            }
        }
        if ($first === null) {
            $list[] = ['title' => $title !== '' ? $title : $newSlug, 'url' => '/page.php?p=' . $newSlug, 'slug' => $newSlug, 'type' => 'page'];
            $first = count($list) - 1; $mode = 'added';
        }
        if (!pmt_menu_write($list, $wrapped, $raw)) return ['mode' => 'failed', 'error' => 'The menu file is not writable, so the page was restored but not added to the menu.'];
        return ['mode' => $mode, 'position' => $first + 1, 'of' => count($list)];
    } finally { pmt_unlock($lock); }
}

/* ───────────────────────── move to Trash ───────────────────────── */

/**
 * Move a page to the Trash and record what the delete changed.
 * $o: unlink_menu (default true: take its menu items out, as the old delete did), protect (slugs refused, any case).
 * Returns ok, moved_to, slug, unlinked (menu items removed), was_home, warnings[].
 */
function pmt_trash_page(string $slug, array $o = []): array {
    $o += ['unlink_menu' => true, 'protect' => []];
    if (!pmt_slug_ok($slug)) return pmt_err('Invalid page name.');
    foreach ((array)$o['protect'] as $p) if (strtolower((string)$p) === strtolower($slug)) return pmt_err('Protected page');
    $src = pmt_pages_dir() . '/' . $slug;
    if (is_link($src) || !is_dir($src)) return pmt_err('Page folder not found');
    $trash = pmt_trash_dir();
    if (!is_dir($trash) && !@mkdir($trash, 0775, true) && !is_dir($trash)) return pmt_err('Could not create trash dir');
    $lock = pmt_lock($trash);
    try {
        $stamp = date('Ymd-His');
        $name = $slug . '--' . $stamp; $dst = $trash . '/' . $name; $n = 1; $claimed = false;
        for ($try = 0; $try < 60 && !$claimed; $try++) {
            if (!file_exists($dst) && @mkdir($dst, 0775)) { $claimed = true; break; }   // mkdir is the atomic claim: only one caller gets the name
            $n++; $name = $slug . '--' . $stamp . '-' . $n; $dst = $trash . '/' . $name;
        }
        if (!$claimed) return pmt_err('Could not reserve a Trash folder name.');
        $wasHome = strtolower(pmt_home_slug()) === strtolower($slug);
        if (!@rename($src, $dst)) {   // replaces our empty claim; the page folder itself moves (mtimes, owner and mode untouched)
            $e = error_get_last(); @rmdir($dst);
            return pmt_err('Move to trash failed: ' . ($e['message'] ?? 'unknown'));
        }
        $warn = [];
        $rec = pmt_menu_take($slug, (bool)$o['unlink_menu']);
        if ($rec['error']) $warn[] = $rec['error'];
        $meta = [
            'v' => 1, 'slug' => $slug, 'trashed_at' => time(), 'trashed_tz' => date_default_timezone_get(),
            'by' => pmt_actor(), 'home' => $wasHome,
            'menu' => ['items' => $rec['items'], 'count_before' => $rec['count_before'], 'wrapped' => $rec['wrapped'], 'removed' => (bool)$o['unlink_menu']],
        ];
        $likeFile = null; foreach (glob($dst . '/*.json') ?: [] as $g) { $likeFile = $g; break; }
        if (!pmt_write_atomic($dst . '/' . PMT_META, json_encode($meta, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $likeFile))
            $warn[] = 'The page is in the Trash, but its menu details could not be saved, so Restore cannot put it back in the same menu spot.';
        return ['ok' => true, 'moved_to' => $name, 'slug' => $slug, 'unlinked' => $rec['removed'], 'was_home' => $wasHome, 'warnings' => $warn];
    } finally { pmt_unlock($lock); }
}

/* ───────────────────────── restore ───────────────────────── */

/** Copy a folder, giving files new names ($map(name) => new name), keeping each file's mode and modified time. */
function pmt_copy_renamed(string $from, string $to, callable $map): bool {
    if (!@mkdir($to, 0775, true) && !is_dir($to)) return false;
    foreach (scandir($from) ?: [] as $f) {
        if ($f === '.' || $f === '..' || $f === PMT_META) continue;
        $p = $from . '/' . $f;
        if (is_link($p)) continue;
        $q = $to . '/' . $map($f);
        if (is_dir($p)) { if (!pmt_copy_renamed($p, $q, fn($x) => $x)) return false; continue; }
        if (!@copy($p, $q)) return false;
        $st = @stat($p); if ($st) { @chmod($q, $st['mode'] & 0777); @touch($q, $st['mtime'], $st['atime']); }
    }
    return true;
}

/**
 * Restore a trashed page.
 * $o: slug (target address; default the original), menu (bool: put it back / add it to the menu), actor_check (callable|null).
 * Never overwrites: the target is claimed with mkdir (atomic) first, and a taken address is refused.
 */
function pmt_restore(string $folder, array $o = []): array {
    $o += ['slug' => null, 'menu' => false];
    $dir = pmt_folder_path($folder);
    if ($dir === null) return pmt_err('That page is not in the Trash (it may already have been restored or deleted).');
    $meta = pmt_read_meta($dir);
    $pn = pmt_parse_name($folder);
    $orig = ($meta && isset($meta['slug']) && is_string($meta['slug']) && pmt_slug_ok($meta['slug'])) ? $meta['slug'] : $pn['slug'];
    $target = $o['slug'] === null || $o['slug'] === '' ? $orig : (string)$o['slug'];
    if (!pmt_slug_ok($target)) return pmt_err('That address is not allowed. Use letters, numbers, hyphens and underscores only.', ['code' => 'bad_slug']);
    $pagesDir = pmt_pages_dir();
    if (!is_dir($pagesDir) && !@mkdir($pagesDir, 0775, true)) return pmt_err('The pages folder is missing.');
    $trash = pmt_trash_dir();
    $lock = pmt_lock($trash);
    try {
        if (!is_dir($dir)) return pmt_err('That page is not in the Trash (it may already have been restored or deleted).');   // lost a race with another admin
        if (pmt_taken($target)) return pmt_err('A page already exists at /' . $target . '. Nothing was changed.', ['code' => 'taken', 'suggest' => pmt_suggest($orig)]);
        $dest = $pagesDir . '/' . $target;
        if (!@mkdir($dest, 0775)) return pmt_err('A page already exists at /' . $target . '. Nothing was changed.', ['code' => 'taken', 'suggest' => pmt_suggest($orig)]);   // the claim
        $pj = pmt_page_json($dir, $orig);
        $title = pmt_title_of($pj, $target);
        $warn = [];
        if ($target === $orig) {
            if (!@rename($dir, $dest)) { $e = error_get_last(); @rmdir($dest); return pmt_err('Restore failed: ' . ($e['message'] ?? 'the folder could not be moved.')); }
            if (is_file($dest . '/' . PMT_META) && !@unlink($dest . '/' . PMT_META)) $warn[] = 'A small hidden file (' . PMT_META . ') could not be removed from the restored page folder. It is harmless.';
        } else {
            $stage = $trash . '/.restoring-' . bin2hex(random_bytes(5));
            $map = function (string $f) use ($orig, $target): string {
                if ($f === $orig . '.json' || $f === $orig . '.css' || $f === $orig . '.js') return $target . substr($f, strlen($orig));
                if (strpos($f, $orig . '.') === 0) return $target . substr($f, strlen($orig));                        // <slug>.<ts>.rev.json
                if (preg_match('/^(.*)\.' . preg_quote($orig, '/') . '(\.rev\.json)$/', $f, $m)) return $m[1] . '.' . $target . $m[2];   // <ts>.<slug>.rev.json
                return $f;
            };
            if (!pmt_copy_renamed($dir, $stage, $map)) { pmt_rrmdir($stage); @rmdir($dest); return pmt_err('Restore failed while copying the page files. Nothing was changed.'); }
            foreach (glob($stage . '/*.json') ?: [] as $jf) {   // the page's own name inside its JSON follows the new address
                $txt = (string)@file_get_contents($jf); $new = $txt;
                foreach (['page_name', 'slug'] as $k) $new = preg_replace('/("' . $k . '"\s*:\s*")' . preg_quote($orig, '/') . '(")/', '${1}' . $target . '${2}', $new, 1) ?? $new;
                if ($new !== $txt) { $st = @stat($jf); @file_put_contents($jf, $new); if ($st) { @chmod($jf, $st['mode'] & 0777); @touch($jf, $st['mtime']); } }
            }
            if (!@rename($stage, $dest)) { pmt_rrmdir($stage); @rmdir($dest); return pmt_err('Restore failed while putting the page in place. Nothing was changed.'); }
            if (!pmt_rrmdir($dir)) $warn[] = 'The page is restored, but its old copy could not be fully cleared from the Trash.';
        }
        $out = ['ok' => true, 'slug' => $target, 'original_slug' => $orig, 'title' => $title, 'folder' => $folder, 'notes' => [], 'warnings' => $warn, 'menu' => null];
        if (!empty($o['menu'])) {
            $out['menu'] = pmt_menu_put_back($meta, $orig, $target, $title);
            if (($out['menu']['mode'] ?? '') === 'failed') $out['warnings'][] = (string)$out['menu']['error'];
        }
        // The home page: tell the person, never switch it.
        $home = pmt_home_slug();
        $wasHome = (bool)($meta['home'] ?? false);
        if ($wasHome || strtolower($home) === strtolower($orig)) {
            if ($target === $orig && strtolower($home) === strtolower($orig)) $out['notes'][] = 'This was the home page, and the home page setting still points at it, so it is the home page again.';
            elseif ($target !== $orig && strtolower($home) === strtolower($orig)) $out['notes'][] = 'This was the home page, and the home page setting still points at /' . $orig . '. I did not change it. Pick /' . $target . ' in the Home Page list if you want it to be the home page.';
            elseif ($wasHome) $out['notes'][] = 'This was the home page. The home page is now /' . $home . '; I left that as it is. Use the Home Page list if you want to change it back.';
        }
        return $out;
    } finally { pmt_unlock($lock); }
}

/** A free address for a restore under a new name: <slug>-restored, then -restored-2, -3 ... */
function pmt_suggest(string $slug): string {
    $base = preg_replace('/[^A-Za-z0-9_-]/', '-', $slug) ?: 'page';
    $base = substr($base, 0, 100);
    $c = $base . '-restored'; $i = 2;
    while (pmt_taken($c) && $i < 500) { $c = $base . '-restored-' . $i; $i++; }
    return $c;
}

/** Delete one trashed page for good. The folder is first renamed to a hidden name (so it leaves the list at once), then removed. */
function pmt_purge(string $folder): array {
    $dir = pmt_folder_path($folder);
    if ($dir === null) return pmt_err('That page is not in the Trash (it may already have been restored or deleted).');
    $lock = pmt_lock(pmt_trash_dir());
    try {
        if (!is_dir($dir)) return pmt_err('That page is not in the Trash (it may already have been restored or deleted).');
        $hid = pmt_trash_dir() . '/.deleting-' . bin2hex(random_bytes(5));
        if (!@rename($dir, $hid)) return pmt_err('The page could not be deleted (the Trash folder is not writable).');
        $ok = pmt_rrmdir($hid);
        return $ok ? ['ok' => true, 'folder' => $folder] : ['ok' => true, 'folder' => $folder, 'warnings' => ['Some leftover files could not be removed from the server.']];
    } finally { pmt_unlock($lock); }
}

/* ───────────────────────── preview ───────────────────────── */

/** A standalone HTML document of a trashed page for a sandboxed iframe (no scripts, no same-origin). */
function pmt_preview_doc(string $folder): ?array {
    $dir = pmt_folder_path($folder);
    if ($dir === null) return null;
    $meta = pmt_read_meta($dir);
    $pn = pmt_parse_name($folder);
    $slug = ($meta && isset($meta['slug']) && is_string($meta['slug']) && pmt_slug_ok($meta['slug'])) ? $meta['slug'] : $pn['slug'];
    $pj = pmt_page_json($dir, $slug);
    $title = pmt_title_of($pj, $slug);
    if ($pj === null) return ['title' => $title, 'doc' => '<!doctype html><meta charset="utf-8"><body style="font:16px system-ui;padding:2rem;color:#555">There is no page file in this Trash folder, so there is nothing to preview. It can still be restored.</body>', 'has_page' => false];
    $main = (string)($pj['components']['main_content']['content'] ?? ($pj['left_content'] ?? ''));
    $right = (string)($pj['components']['right_column']['content'] ?? ($pj['right_content'] ?? ''));
    $css = '';
    foreach ([$slug . '.css'] as $cf) { $p = $dir . '/' . $cf; if (is_file($p) && !is_link($p)) $css .= (string)@file_get_contents($p); }
    $cap = function (string $s): string { return strlen($s) > 400000 ? substr($s, 0, 400000) : $s; };
    $css = str_ireplace('</style', '<\/style', $cap($css));
    $doc = '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
         . '<meta http-equiv="Content-Security-Policy" content="default-src \'none\'; img-src https: http: data:; style-src \'unsafe-inline\' https:; font-src https: data:; media-src https: http: data:">'
         . '<style>body{margin:0;padding:16px;font:16px/1.55 system-ui,sans-serif;color:#222;background:#fff}h1.pmt-pv-title{font-size:1.4rem;margin:0 0 12px}'
         . '.pmt-pv-cols{display:flex;gap:20px;flex-wrap:wrap}.pmt-pv-main{flex:2 1 320px;min-width:0}.pmt-pv-right{flex:1 1 200px;min-width:0}img,video{max-width:100%;height:auto}</style>'
         . '<style>' . $css . '</style></head><body><h1 class="pmt-pv-title">' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '</h1>'
         . '<div class="pmt-pv-cols"><div class="pmt-pv-main">' . $cap($main) . '</div>' . ($right !== '' ? '<div class="pmt-pv-right">' . $cap($right) . '</div>' : '') . '</div></body></html>';
    return ['title' => $title, 'doc' => $doc, 'has_page' => true];
}

}
