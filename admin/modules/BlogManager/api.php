<?php
/**
 * Luminal CMS — Blog Manager API
 *
 * JSON API for blog article CRUD operations.
 *
 * Reads (GET is fine): list_articles, get_article, list_categories.
 * Writes (save_article, delete_article) Phase 0 / 12: only a POST from this
 * site's own admin page, carrying the X-CSRF-Token that BlogManager.php prints from $_SESSION['bm_csrf'].
 * A write never reads $_GET, so a crafted link opened by a signed-in editor (a top-level GET carries the
 * Lax admin cookie) can no longer save or delete a post. Replaces the shaggahs.com stop-gap (f0432fe6),
 * which checked method + Origin/Referer but had no token.
 *
 * @package    LuminalCMS
 * @module     BlogManager
 * @version    1.0.1
 * @file       /admin/modules/BlogManager/api.php
 *
 * Developed for & licensed to Brightborn Group for Luminal CMS by Tim Morgan & Morphient AI
 */
declare(strict_types=1);

if (!defined('SITE_ROOT')) {
    define('SITE_ROOT', realpath(__DIR__ . '/../../..') ?: dirname(__DIR__, 3));
}

require_once SITE_ROOT . '/admin/auth.php';
requireAuth();
header('Content-Type: application/json');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

$ARTICLES_DIR = SITE_ROOT . '/admin/data/articles/';

const BM_READS  = ['list_articles', 'get_article', 'list_categories'];
const BM_WRITES = ['save_article', 'delete_article'];

function bm_refuse(int $code, string $msg): never {
    http_response_code($code);
    echo json_encode(['success' => false, 'error' => $msg]);
    exit;
}

/**
 * The write guard. Returns null when the request may write, else [http code, message].
 * Pure function of its inputs so selftest.php can drive it without a web server.
 *   method   REQUEST_METHOD
 *   host     HTTP_HOST (port stripped here)
 *   origin   HTTP_ORIGIN, or HTTP_REFERER when the browser sent no Origin
 *   sent     X-CSRF-Token header
 *   expected $_SESSION['bm_csrf'] ('' when the page never minted one)
 */
function bm_write_refusal(string $method, string $host, string $origin, string $sent, string $expected): ?array {
    if (strtoupper($method) !== 'POST') return [405, 'POST required: changes must be made from this site\'s admin page.'];
    $me = strtolower((string)preg_replace('/:\d+$/', '', trim($host)));
    $from = strtolower((string)(parse_url($origin, PHP_URL_HOST) ?? ''));
    // Fail closed: no Origin and no Referer is refused too (the stop-gap's rule; every browser sends
    // Origin on a same-origin fetch POST, so the admin page always passes).
    if ($me === '' || $from === '' || $from !== $me) return [403, 'Refused: changes must be made from this site\'s admin page.'];
    if ($expected === '' || $sent === '' || !hash_equals($expected, $sent)) return [403, 'Your session expired. Reload the page.'];
    return null;
}

// Parse request. Reads take their parameters from the query string; writes only from the POST body.
$isPost = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
$data = [];
if ($isPost) {
    $ct = (string)($_SERVER['CONTENT_TYPE'] ?? '');
    if (stripos($ct, 'application/json') !== false || $_POST === []) {
        $parsed = json_decode((string)file_get_contents('php://input'), true);
        $data = is_array($parsed) ? $parsed : [];
    } else {
        $data = $_POST;
    }
    $action = (string)($data['action'] ?? $_GET['action'] ?? '');
} else {
    $data = $_GET;
    $action = (string)($_GET['action'] ?? '');
}

if (in_array($action, BM_WRITES, true)) {
    if (session_status() !== PHP_SESSION_ACTIVE) @session_start();
    $origin = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
    if ($origin === '' || $origin === 'null') $origin = (string)($_SERVER['HTTP_REFERER'] ?? '');
    $why = bm_write_refusal(
        (string)($_SERVER['REQUEST_METHOD'] ?? 'GET'),
        (string)($_SERVER['HTTP_HOST'] ?? ''),
        $origin,
        (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''),
        (string)($_SESSION['bm_csrf'] ?? '')
    );
    if ($why !== null) bm_refuse($why[0], $why[1]);
    // Only a write may create the data folder (reads used to mkdir it on every site).
    if (!is_dir($ARTICLES_DIR) && !@mkdir($ARTICLES_DIR, 0775, true) && !is_dir($ARTICLES_DIR)) {
        bm_refuse(500, 'Could not create the articles folder.');
    }
} elseif (!in_array($action, BM_READS, true)) {
    bm_refuse(400, 'Invalid action specified.');
}

switch ($action) {
    case 'list_articles':    bm_list_articles();   break;
    case 'get_article':      bm_get_article($data); break;
    case 'save_article':     bm_save_article($data); break;
    case 'delete_article':   bm_delete_article($data); break;
    case 'list_categories':  bm_list_categories(); break;
}

// ── List all articles ────────────────────────────────────────────────────────

function bm_list_articles(): void {
    global $ARTICLES_DIR;
    $files = glob($ARTICLES_DIR . '*.json') ?: [];
    $articles = [];
    foreach ($files as $file) {
        $raw = file_get_contents($file);
        $a = json_decode($raw, true);
        if (!is_array($a)) continue;
        $articles[] = [
            'slug'           => $a['slug'] ?? '',
            'title'          => $a['title'] ?? '',
            'category'       => $a['category'] ?? '',
            'is_published'   => (bool)($a['is_published'] ?? false),
            'published_date' => $a['published_date'] ?? '',
            'author'         => $a['author'] ?? '',
        ];
    }
    // Sort newest first
    usort($articles, fn($a, $b) => strcmp($b['published_date'], $a['published_date']));
    echo json_encode(['success' => true, 'articles' => $articles]);
}

// ── Get single article ───────────────────────────────────────────────────────

function bm_get_article(array $data): void {
    global $ARTICLES_DIR;
    $slug = bm_sanitize_slug($data['slug'] ?? '');
    if ($slug === '') { echo json_encode(['error' => 'Missing slug.']); exit; }
    $file = $ARTICLES_DIR . $slug . '.json';
    if (!is_file($file)) { echo json_encode(['error' => 'Blog post not found.']); exit; }
    $a = json_decode(file_get_contents($file), true);
    if (!is_array($a)) { echo json_encode(['error' => 'Corrupt article file.']); exit; }
    echo json_encode(['success' => true, 'article' => $a]);
}

// ── Save article (create or update) ─────────────────────────────────────────

function bm_save_article(array $data): void {
    global $ARTICLES_DIR;
    $title = trim($data['title'] ?? '');
    if ($title === '') { echo json_encode(['error' => 'Title is required.']); exit; }

    // Generate slug from title if not provided
    $slug = trim($data['slug'] ?? '');
    if ($slug === '') {
        $slug = bm_title_to_slug($title);
    } else {
        $slug = bm_sanitize_slug($slug);
    }
    if ($slug === '') { echo json_encode(['error' => 'Could not generate valid slug.']); exit; }

    // Build tags array
    $tags = [];
    if (!empty($data['tags'])) {
        if (is_array($data['tags'])) {
            $tags = array_values(array_filter(array_map('trim', $data['tags'])));
        } else {
            $tags = array_values(array_filter(array_map('trim', explode(',', (string)$data['tags']))));
        }
    }

    $is_published = filter_var($data['is_published'] ?? false, FILTER_VALIDATE_BOOLEAN);

    $article = [
        'slug'             => $slug,
        'title'            => $title,
        'meta_description' => trim($data['meta_description'] ?? ''),
        'category'         => trim($data['category'] ?? ''),
        'tags'             => $tags,
        'published_date'   => trim($data['published_date'] ?? date('Y-m-d')),
        'hero_image_url'   => trim($data['hero_image_url'] ?? ''),
        'body_html'        => $data['body_html'] ?? '',
        'author'           => trim($data['author'] ?? 'Admin'),
        'read_time'        => trim($data['read_time'] ?? '3 min read'),
        'is_published'     => $is_published,
    ];

    $file = $ARTICLES_DIR . $slug . '.json';
    $bytes = file_put_contents($file, json_encode($article, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    if ($bytes === false) {
        echo json_encode(['error' => 'Failed to write article file.']);
        exit;
    }
    echo json_encode(['success' => true, 'slug' => $slug, 'message' => 'Article saved.']);
}

// ── Delete article ───────────────────────────────────────────────────────────

function bm_delete_article(array $data): void {
    global $ARTICLES_DIR;
    $slug = bm_sanitize_slug($data['slug'] ?? '');
    if ($slug === '') { echo json_encode(['error' => 'Missing slug.']); exit; }
    $file = $ARTICLES_DIR . $slug . '.json';
    if (!is_file($file)) { echo json_encode(['error' => 'Blog post not found.']); exit; }
    if (!unlink($file)) { echo json_encode(['error' => 'Failed to delete article.']); exit; }
    echo json_encode(['success' => true, 'message' => 'Article deleted.']);
}

// ── List distinct categories ─────────────────────────────────────────────────

function bm_list_categories(): void {
    global $ARTICLES_DIR;
    $files = glob($ARTICLES_DIR . '*.json') ?: [];
    $cats = [];
    foreach ($files as $file) {
        $a = json_decode(file_get_contents($file), true);
        $cat = trim($a['category'] ?? '');
        if ($cat !== '') $cats[$cat] = true;
    }
    $list = array_keys($cats);
    sort($list);
    echo json_encode(['success' => true, 'categories' => $list]);
}

// ── Helpers ──────────────────────────────────────────────────────────────────

function bm_title_to_slug(string $title): string {
    $slug = strtolower($title);
    $slug = preg_replace('/[^a-z0-9\s-]/', '', $slug);
    $slug = preg_replace('/[\s-]+/', '-', $slug);
    return trim($slug, '-');
}

function bm_sanitize_slug(string $slug): string {
    $slug = strtolower(trim($slug));
    $slug = preg_replace('/[^a-z0-9-]/', '', $slug);
    return trim($slug, '-');
}
