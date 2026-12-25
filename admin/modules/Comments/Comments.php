<?php
/**
 * Luminal CMS — Comments: the admin page
 * @file /admin/modules/Comments/Comments.php
 *
 * Staff + admins: the queue (every comment on the site: pages, articles, blog posts, podcast episodes; held first),
 * approve / delete in place, ban (admin), and the [[comments]] threads on this site (open / closed / hidden).
 * Admins: the settings. No browser popups: buttons turn into "Processing…" and questions appear where the click was
 * (/js/inplace-ui.js). Deep links: #pending #approved #all #threads #settings #help.
 *
 * Developed for & licensed to Brightborn Group for Luminal CMS by Tim Morgan & Morphient AI
 */
declare(strict_types=1);

if (!defined('SITE_ROOT')) define('SITE_ROOT', realpath(__DIR__ . '/../../..') ?: dirname(__DIR__, 3));

require_once SITE_ROOT . '/admin/config/site_config.php';
require_once SITE_ROOT . '/admin/modules/UserManager/guard.php';
guard_require_auth();
$cmtRole = (function_exists('hasRole') && hasRole('admin')) ? 'admin' : ((function_exists('hasRole') && hasRole('staff')) ? 'staff' : '');
if ($cmtRole === '') { header('Location: /admin/modules/Dashboard/Dashboard.php?error=not_authorized'); exit; }
if (session_status() !== PHP_SESSION_ACTIVE) @session_start();
if (empty($_SESSION['bm2_csrf'])) $_SESSION['bm2_csrf'] = bin2hex(random_bytes(16));   // the same token BlogManager's API checks
$cmtCsrf = (string) $_SESSION['bm2_csrf'];
$cmtHasBlog = is_file(SITE_ROOT . '/admin/modules/BlogManager/blog_api.php');

require_once SITE_ROOT . '/admin/admin_header.php';
$cmtV = static function (string $rel): string { $f = __DIR__ . '/' . $rel; return '/admin/modules/Comments/' . $rel . (is_file($f) ? '?v=' . filemtime($f) : ''); };
$cmtCoreV = is_file(SITE_ROOT . '/js/inplace-ui.js') ? '?v=' . filemtime(SITE_ROOT . '/js/inplace-ui.js') : '';
?>
<link rel="stylesheet" href="<?= htmlspecialchars($cmtV('css/comments-admin.css')) ?>">
<script src="/js/inplace-ui.js<?= $cmtCoreV ?>"></script>

<div class="cmt" id="cmt-app" data-role="<?= htmlspecialchars($cmtRole) ?>" data-csrf="<?= htmlspecialchars($cmtCsrf) ?>" data-blog="<?= $cmtHasBlog ? '1' : '0' ?>">
  <header class="cmt-head">
    <h1 class="cmt-title">Comments</h1>
    <span class="cmt-sub" id="cmt-status" role="status" aria-live="polite">Loading…</span>
  </header>
<?php if (!$cmtHasBlog): ?>
  <p class="cmt-warn">Comments use the Blog module's member sign-in and comment store, and the Blog module is not installed on this site.</p>
<?php else: ?>
  <nav class="cmt-tabs" role="tablist" aria-label="Comments">
    <button type="button" role="tab" data-tab="queue" aria-selected="true" id="cmt-tab-queue">Queue</button>
    <button type="button" role="tab" data-tab="threads" aria-selected="false" id="cmt-tab-threads">Page threads</button>
    <?php if ($cmtRole === 'admin'): ?><button type="button" role="tab" data-tab="settings" aria-selected="false" id="cmt-tab-settings">Settings</button><?php endif; ?>
    <button type="button" role="tab" data-tab="help" aria-selected="false" id="cmt-tab-help">How to use</button>
  </nav>

  <section class="cmt-pane" id="cmt-pane-queue" role="tabpanel" aria-labelledby="cmt-tab-queue">
    <div class="cmt-bar">
      <label>Show <select id="cmt-f-status" class="cmt-input"><option value="pending">Waiting for approval</option><option value="approved">Approved</option><option value="">All</option></select></label>
      <label>On <select id="cmt-f-type" class="cmt-input"><option value="">Everything</option><option value="page">Pages</option><option value="article">Articles</option><option value="post">Blog posts</option><option value="episode">Podcast episodes</option></select></label>
      <span class="cmt-sub" id="cmt-q-summary" role="status" aria-live="polite"></span>
    </div>
    <div id="cmt-list" class="cmt-list"><p class="cmt-hint">Loading…</p></div>
  </section>

  <section class="cmt-pane" id="cmt-pane-threads" role="tabpanel" aria-labelledby="cmt-tab-threads" hidden>
    <p class="cmt-hint">A thread from a <code>[[comments]]</code> shortcode appears here after its first comment. Closed: shown, no new comments. Hidden: not shown at all.</p>
    <div id="cmt-threads" class="cmt-list"></div>
  </section>

<?php if ($cmtRole === 'admin'): ?>
  <section class="cmt-pane" id="cmt-pane-settings" role="tabpanel" aria-labelledby="cmt-tab-settings" hidden>
    <form id="cmt-settings" class="cmt-form" novalidate>
      <fieldset><legend>Where comments appear</legend>
        <label class="cmt-check"><input type="checkbox" name="enabled"> <span><b>Comments on this site</b> (the master switch)</span></label>
        <label class="cmt-check"><input type="checkbox" name="articles"> <span><b>Under every article</b>: a thread at the foot of each published article</span></label>
        <label class="cmt-check"><input type="checkbox" name="pages"> <span><b>[[comments]] shortcodes</b> on pages, stacks and blocks</span></label>
        <p class="cmt-hint">Blog posts and podcast episodes keep their own switches in Blog &gt; Settings.</p>
      </fieldset>
      <fieldset><legend>Moderation and spam</legend>
        <label>Hold for approval <select name="comment_moderation" class="cmt-input">
          <option value="first">A member's first comment (recommended)</option><option value="all">Every comment</option><option value="none">Nothing (spam rules still hold some)</option></select></label>
        <label>Words that hold a comment for review (one per line)<textarea name="blocklist" rows="4" class="cmt-input" maxlength="8000"></textarea></label>
        <label>Time trap: seconds a comment box must be open before posting <input type="number" name="min_seconds" min="0" max="60" class="cmt-input cmt-input--n"></label>
        <p class="cmt-hint">Always on: members only (emailed code), a hidden bot field, rate limits per member, network and site, at most 2 links, link shorteners, shouting and long character runs held, duplicates refused, banned members silently dropped.</p>
      </fieldset>
      <fieldset><legend>Replies and email</legend>
        <label>Reply levels <select name="max_depth" class="cmt-input"><option value="1">1 (no replies)</option><option value="2">2</option><option value="3">3</option><option value="4">4</option><option value="5">5</option><option value="6">6</option></select></label>
        <label class="cmt-check"><input type="checkbox" name="reply_notify"> <span><b>Email a member when someone replies to them</b> (once per reply, with a one-click unsubscribe)</span></label>
        <label class="cmt-check"><input type="checkbox" name="notify_held"> <span><b>Email me when a comment waits for approval</b></span></label>
        <label>Send those to <input type="email" name="owner_email" class="cmt-input" maxlength="254" placeholder="the site's contact email"></label>
        <p class="cmt-hint" id="cmt-mail-line"></p>
      </fieldset>
      <div class="cmt-bar"><button type="submit" class="cmt-btn cmt-btn--primary">Save settings</button><span class="cmt-sub" id="cmt-s-msg" role="status" aria-live="polite"></span></div>
    </form>
  </section>
<?php endif; ?>

  <section class="cmt-pane" id="cmt-pane-help" role="tabpanel" aria-labelledby="cmt-tab-help" hidden>
    <h2>Put a conversation anywhere</h2>
    <p>Type the shortcode into a page, a content stack or an HTML block:</p>
    <pre class="cmt-code">[[comments allow="member-only"]]</pre>
    <ul>
      <li><code>id="cafe-question"</code> names the thread, so it stays put when you move other things on the page. Recommended.</li>
      <li><code>scope="block"</code> with an id: one thread that follows its stack or block onto every page that shows it.</li>
      <li><code>title="Your thoughts"</code> changes the heading.</li>
    </ul>
    <p>Visitors join with their email and a 6-digit code (no passwords). Joining makes them a subscriber of this site's blog list (and the newsletter, where it is linked); they can leave either list any time from their dashboard. Every article gets a thread at its foot while "Under every article" is on.</p>
  </section>
<?php endif; ?>
</div>
<script src="<?= htmlspecialchars($cmtV('js/comments-admin.js')) ?>" defer></script>
