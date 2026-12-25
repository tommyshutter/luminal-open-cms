<?php
/**
 * the rail's Zoom slider saves here. POST only: token (the session's admin_mode_csrf token) + zoom (50..120, step 5).
 * Same rules as admin-mode.php: own user only, atomic write, JSON answer, no dialogs. Under /admin/ajax/, so csrf_gate.php also covers it.
 */
declare(strict_types=1);
require_once __DIR__ . '/../config/site_config.php';
require_once SITE_ROOT . '/admin/modules/UserManager/guard.php';
require_once SITE_ROOT . '/admin/includes/admin_mode.php';
require_once SITE_ROOT . '/admin/includes/admin_zoom.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
function amz_out(array $a, int $code = 200): void { http_response_code($code); echo json_encode($a, JSON_UNESCAPED_SLASHES); exit; }

if (session_status() !== PHP_SESSION_ACTIVE) @session_start();
if (!guard_is_authenticated()) amz_out(['ok' => false, 'error' => 'Sign in first.'], 401);
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') amz_out(['ok' => false, 'error' => 'Use POST.'], 405);
if (!hash_equals(am_mode_token(), (string)($_POST['token'] ?? ''))) amz_out(['ok' => false, 'error' => 'This page had gone stale. Please reload it and try again.'], 403);
$res = am_zoom_set($_POST['zoom'] ?? '');
amz_out($res, $res['ok'] ? 200 : 400);
