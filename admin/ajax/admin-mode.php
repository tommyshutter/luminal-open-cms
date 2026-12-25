<?php
/**
 * the rail's Dark / Light switch saves here. POST only: token (the session's admin_mode_csrf token) + mode.
 * Same store and rules as My Account: own user only, atomic write. Answers JSON; the page never pops a dialog.
 * Under /admin/ajax/, so the cross-site guard (csrf_gate.php) also covers it.
 */
declare(strict_types=1);
require_once __DIR__ . '/../config/site_config.php';
require_once SITE_ROOT . '/admin/modules/UserManager/guard.php';
require_once SITE_ROOT . '/admin/includes/admin_mode.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
function amm_out(array $a, int $code = 200): void { http_response_code($code); echo json_encode($a, JSON_UNESCAPED_SLASHES); exit; }

if (session_status() !== PHP_SESSION_ACTIVE) @session_start();
if (!guard_is_authenticated()) amm_out(['ok' => false, 'error' => 'Sign in first.'], 401);
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') amm_out(['ok' => false, 'error' => 'Use POST.'], 405);
if (!hash_equals(am_mode_token(), (string)($_POST['token'] ?? ''))) amm_out(['ok' => false, 'error' => 'This page had gone stale. Please reload it and try again.'], 403);
$res = am_mode_set((string)($_POST['mode'] ?? ''));
amm_out($res, $res['ok'] ? 200 : 400);
