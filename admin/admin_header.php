<?php
declare(strict_types=1);
/**
 * @file /admin/includes/admin_header.php
 * @desc Canonical admin header: domain badge, menu include, shared toaster.
 *       Include this once per admin page (immediately after <body> or right
 *       after </head> if that’s your convention).
 
 
 */
//if (!defined('SITE_ROOT')) define('SITE_ROOT', realpath(__DIR__ . '/../..') ?: dirname(__DIR__));

require_once __DIR__ . '/auth.php';
requireAuth();

// Lightweight perm fixer — ensures admin/data/ tree is writable by web server
// Runs once per session to avoid repeated filesystem scans
if (empty($_SESSION['_perms_checked'])) {
    $dataRoot = (defined('SITE_ROOT') ? SITE_ROOT : dirname(__DIR__)) . '/admin/data';
    if (is_dir($dataRoot) && !is_writable($dataRoot)) @chmod($dataRoot, 0777);
    // One level deep — covers all module data dirs
    foreach (glob($dataRoot . '/*', GLOB_ONLYDIR) as $d) {
        if (!is_writable($d)) @chmod($d, 0777);
        // Two levels for nested dirs (products/, leads/, etc.)
        foreach (glob($d . '/*', GLOB_ONLYDIR) as $sd) {
            if (!is_writable($sd)) @chmod($sd, 0777);
        }
    }
    $_SESSION['_perms_checked'] = time();
}

function _eh_scheme(): string {
  $https = $_SERVER['HTTPS'] ?? '';
  $proto = $_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '';
  if ($https && strtolower($https) !== 'off') return 'https';
  if ($proto) return strtolower($proto);
  return 'http';
}

// Admin pages must not be cached by the browser — stale JS/HTML can show wrong toggle
// state after we push module updates. Content/data pages can still cache normally; this
// only runs inside the admin shell.
if (!headers_sent()) {
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
    header('Expires: 0');
}

$ADMIN_HOST   = $_SERVER['HTTP_HOST'] ?? ($_SERVER['SERVER_NAME'] ?? 'localhost');

$ADMIN_ORIGIN = _eh_scheme() . '://' . $ADMIN_HOST;

$reqUri   = $_SERVER['REQUEST_URI'] ?? '';
$basename = strtolower(basename(parse_url($reqUri, PHP_URL_PATH) ?: ''));

/* this person's Admin Panel Dark / Light (default Dark = no attribute, the page as before). Guarded. */
$__am_lib = (defined('SITE_ROOT') ? SITE_ROOT : dirname(__DIR__)) . '/admin/includes/admin_mode.php';
if (is_file($__am_lib)) require_once $__am_lib;

?>
<!DOCTYPE html>
<html lang="en"<?= function_exists('am_mode_html_attr') ? am_mode_html_attr() : '' ?>>
<head>
    
    <meta charset="UTF-8">
    
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    
    <title><?php echo htmlspecialchars($ADMIN_HOST, ENT_QUOTES); ?>  - Admin Utils </title>
    
     <?php
       /* These two shipped as bare hrefs with no version query, so a browser held
          whatever it cached the first time it saw them. Every global admin CSS
          change was invisible to returning users until a manual hard refresh --
          including rules that had never existed before, which is the worst case:
          the page looks unstyled and the stylesheet looks broken. Module assets
          already went through sc_asset(); these did not.
          Guarded two ways: admin_header.php is included by pages that may not
          have loaded site_config.php yet, and a stylesheet that fails to link is
          a far worse outcome than one that is stale. */
       $__css = function (string $p): string {
           return (function_exists('sc_asset') && defined('SITE_ROOT')) ? sc_asset($p) : $p;
       };
     ?>
     <link rel="stylesheet" href="<?= htmlspecialchars($__css('/admin/css/admin-styles.css'), ENT_QUOTES) ?>">
     
     <link rel="stylesheet" href="<?= htmlspecialchars($__css('/admin/css/admin_menu.css'), ENT_QUOTES) ?>">

   <?php /* AdminThemes — per-user admin theming. Guarded so sites without the module are unaffected. */
   $__at_hook = SITE_ROOT . '/admin/modules/AdminThemes/theme_head.inc.php';
   if (is_file($__at_hook)) include $__at_hook;
   if (function_exists('am_mode_head')) am_mode_head();   /* Light, when chosen (printed once) */

   /* CMS-wide Ctrl+S / Cmd+S = press this screen's Save. Loaded HERE, not only in admin_footer.php:
      HTML Blocks, Site Settings, Podcast Manager and ~20 other modules never include the footer, so on those
      screens the key opened the browser's "Save page as" dialog. The footer include stands down once this ran. */
   $__shk = SITE_ROOT . '/admin/shared/save-hotkey/save-hotkey.js';
   if (is_file($__shk)) {
       $GLOBALS['__lum_save_hotkey_done'] = true;
       echo '<script src="/admin/shared/save-hotkey/save-hotkey.js?v=' . ((int)@filemtime($__shk) ?: time()) . '"></script>' . "\n";
   }
   /* the admin Zoom setting in <head>, so a zoomed page never flashes full size first (admin_menu.php prints it only if this didn't) */
   $__azh = SITE_ROOT . '/admin/includes/admin_zoom.php';
   if (is_file($__azh)) { require_once $__azh; if (function_exists('am_zoom_head')) am_zoom_head(); } ?>
</head>
<body>

<?php include SITE_ROOT . '/admin/includes/admin-bg-apply.inc.php'; ?>
               
    <div class="admin-container">
                   
     <?php include SITE_ROOT . '/admin/admin_menu.php'; ?>
     
               <div id="admin-messages" style="display:none;"></div>
               <div id="toast-notification" aria-live="polite"></div>
               <div class="content-area">

