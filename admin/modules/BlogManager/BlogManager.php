<?php
/**
 * Luminal CMS — Blog (BlogManager 2.0)
 * @file /admin/modules/BlogManager/BlogManager.php
 *
 * Developed for & licensed to Brightborn Group for Luminal CMS by Tim Morgan & Morphient AI
 *
 * Phase 1: the writing desk of SiteBlog 1.1.5 (SiteBlogAdmin.php + siteblog-admin.js), trimmed to
 * what Phase 1 ships: Posts (TipTap editor, drafts, scheduling, preview links), Series & courses, Authors,
 * Import & Export, Settings, About. Readers (admin) and Comments (staff + admin) tabs; reader settings in
 * Settings. There is no paid tier.
 * No browser popups: buttons turn into "Processing…" in place and answers appear where the click was
 * (/js/inplace-ui.js, loaded by this page itself).
 * Style guide tab: every part of a post drawn as this site shows it (styleguide.php, in an iframe).
 * fix: Preview pane in the post editor, like Articles and PageManager: the post's page in an
 * iframe (drafts at /blog/<slug>?preview=1 for signed-in editors), refreshed on every save, with Open in new tab.
 * UI: a sticky header with the counters and red badges (lib/counts.php, the same rack as the
 * Dashboard panel); Posts as a list or grid cards with sort tools; Save draft / Publish / Preview as distinct,
 * high-contrast buttons in a sticky bar; autosave of drafts (Settings, off by default); the first picture becomes
 * the featured image (lib/featured.php); contrast raised to WCAG AA across the page (luminal, Auria dark + light).
 */
declare(strict_types=1);

if (!defined('SITE_ROOT')) {
    define('SITE_ROOT', realpath(__DIR__ . '/../../..') ?: dirname(__DIR__, 3));
}

require_once SITE_ROOT . '/admin/config/site_config.php';
require_once SITE_ROOT . '/admin/modules/UserManager/guard.php';
guard_require_auth();
$bmRole = (function_exists('hasRole') && hasRole('admin')) ? 'admin' : ((function_exists('hasRole') && hasRole('staff')) ? 'staff' : '');
if ($bmRole === '') { header('Location: /admin/modules/Dashboard/Dashboard.php?error=not_authorized'); exit; }
if (session_status() !== PHP_SESSION_ACTIVE) @session_start();
if (empty($_SESSION['bm2_csrf'])) $_SESSION['bm2_csrf'] = bin2hex(random_bytes(16));
$bmCsrf = (string) $_SESSION['bm2_csrf'];

require_once SITE_ROOT . '/admin/admin_header.php';
$bmV = static function (string $rel): string {
    $f = __DIR__ . '/' . $rel;
    return '/admin/modules/BlogManager/' . $rel . (is_file($f) ? '?v=' . filemtime($f) : '');
};
$bmCoreV = is_file(SITE_ROOT . '/js/inplace-ui.js') ? '?v=' . filemtime(SITE_ROOT . '/js/inplace-ui.js') : '';
$tabs = ['posts' => 'Posts', 'series' => 'Series', 'authors' => 'Authors', 'comments' => 'Comments'];
if ($bmRole === 'admin') $tabs += ['readers' => 'Readers', 'io' => 'Import & Export', 'settings' => 'Settings'];
$tabs['guide'] = 'Style guide';
$tabs['about'] = 'About';
/* the header's rack of counters + red badges, drawn now (no flash), refreshed by the script. */
$bmRack = ''; $bmRackCss = '';
if (is_file(__DIR__ . '/lib/counts.php')) {
    require_once __DIR__ . '/lib/counts.php';
    try { $bmRack = bm_counts_load() ? bm_rack_html(bm_counts_data(), '', ['posts', 'comments']) : ''; $bmRackCss = bm_rack_css(); } catch (\Throwable $e) { $bmRack = ''; }
}
?>
<link rel="stylesheet" href="<?= htmlspecialchars($bmV('css/blog-admin.css')) ?>">
<script src="/js/inplace-ui.js<?= $bmCoreV ?>"></script>
<?php if ($bmRackCss !== ''): ?><style id="bm-rack-css"><?= $bmRackCss ?></style><?php endif; ?>

<div class="bm2" id="bm2-app" data-role="<?= htmlspecialchars($bmRole) ?>">
  <header class="bm2-head" id="bm2-head">
    <div class="bm2-head-main">
      <h1 class="bm2-title">Blog</h1>
      <span class="bm2-sub" id="bm2-status" role="status" aria-live="polite">Loading…</span>
    </div>
    <?= $bmRack /* escaped inside bm_rack_html() */ ?>
  </header>

  <nav class="bm2-tabs" role="tablist" aria-label="Blog">
    <?php $first = true; foreach ($tabs as $k => $label): ?>
      <button type="button" role="tab" id="bm2-tab-<?= $k ?>" data-tab="<?= $k ?>" aria-controls="bm2-pane-<?= $k ?>" aria-selected="<?= $first ? 'true' : 'false' ?>"><?= $label ?></button>
    <?php $first = false; endforeach; ?>
  </nav>

  <!-- POSTS -->
  <section class="bm2-pane" id="bm2-pane-posts" role="tabpanel" aria-labelledby="bm2-tab-posts">
    <div id="bm2-list-view">
      <div class="bm2-bar">
        <button type="button" class="bm2-btn bm2-btn--primary" id="bm2-new">+ New post</button>
        <input type="search" id="bm2-filter" class="bm2-input bm2-input--sm" placeholder="Search title or tag" aria-label="Search posts by title or tag">
        <label class="bm2-inline"><span>Show</span><select id="bm2-filter-status" class="bm2-input bm2-input--sm">
          <option value="">All</option><option value="published">Published</option><option value="draft">Drafts</option><option value="scheduled">Scheduled</option>
        </select></label>
        <label class="bm2-inline"><span>Sort</span><select id="bm2-sort" class="bm2-input bm2-input--sm" aria-describedby="bm2-sort-note">
          <option value="newest">Newest first</option><option value="oldest">Oldest first</option><option value="title">Title A–Z</option><option value="updated">Last updated</option><option value="status">Status</option>
        </select></label>
        <div class="bm2-seg" role="group" aria-label="View">
          <button type="button" class="bm2-btn bm2-btn--small" id="bm2-view-list" data-view="list" aria-pressed="true">List</button>
          <button type="button" class="bm2-btn bm2-btn--small" id="bm2-view-grid" data-view="grid" aria-pressed="false">Grid cards</button>
        </div>
      </div>
      <div class="bm2-bulk" id="bm2-bulk" hidden><strong id="bm2-bulk-n">0 selected</strong>
        <button type="button" class="bm2-btn bm2-btn--small bm2-btn--danger" id="bm2-bulk-del">Delete selected</button>
        <button type="button" class="bm2-btn bm2-btn--small bm2-btn--outline" id="bm2-bulk-clear">Clear selection</button></div>
      <p class="bm2-hint" id="bm2-sort-note">Newest / Oldest use the date a post went live (published date, or its scheduled time); drafts use the date they were last saved.</p>
      <div class="bm2-table-wrap"><table class="bm2-table" id="bm2-posts">
        <thead><tr><th class="bm2-sel"><input type="checkbox" id="bm2-sel-all" aria-label="Select every post shown"></th><th>Title</th><th>Status</th><th class="bm2-hide-sm">Access</th><th class="bm2-hide-sm">Series</th><th class="bm2-hide-sm">Updated</th><th>Actions</th></tr></thead>
        <tbody><tr><td colspan="7">Loading…</td></tr></tbody>
      </table></div>
      <div class="bm2-cards" id="bm2-cards" hidden></div>
    </div>

    <form id="bm2-editor" class="bm2-editor" hidden autocomplete="off">
      <div class="bm2-bar bm2-actbar" id="bm2-actbar">
        <button type="button" class="bm2-btn bm2-btn--ghost" id="bm2-back">&larr; All posts</button>
        <span class="bm2-grow"></span>
        <span class="bm2-autosave" id="bm2-autosave" role="status" aria-live="polite"></span>
        <a class="bm2-btn bm2-btn--outline" id="bm2-view" href="#" target="_blank" rel="noopener" hidden>View</a>
        <button type="button" class="bm2-btn bm2-btn--outline" id="bm2-pv-toggle" aria-controls="bm2-pv" aria-expanded="false">Preview</button>
        <button type="button" class="bm2-btn bm2-btn--save" id="bm2-save" title="Save (Ctrl+S, or Cmd+S on a Mac)" aria-keyshortcuts="Control+S Meta+S">Save draft</button>
        <button type="button" class="bm2-btn bm2-btn--publish" id="bm2-publish" hidden>Publish</button>
      </div>
      <div id="bm2-pv" class="bm2-pv" hidden>
        <div class="bm2-pv-bar">
          <strong>Preview</strong>
          <span class="bm2-hint" id="bm2-pv-note">The post as this site shows it, from the last save.</span>
          <span class="bm2-grow"></span>
          <button type="button" class="bm2-btn bm2-btn--small bm2-btn--ghost" id="bm2-pv-refresh">Refresh</button>
          <a class="bm2-btn bm2-btn--small bm2-btn--ghost" id="bm2-pv-open" href="#" target="_blank" rel="noopener">Open in new tab</a>
          <button type="button" class="bm2-btn bm2-btn--small bm2-btn--ghost" id="bm2-pv-hide">Hide preview</button>
        </div>
        <iframe id="bm2-pv-frame" class="bm2-pv-frame" title="Post preview" src="about:blank"></iframe>
      </div>
      <div id="bm2-legacy-note" class="bm2-note" hidden>This post came from the old blog. Its styling is kept until you change the text: the editor then saves it in the new format, and you will be asked first.</div>
      <div class="bm2-grid">
        <div class="bm2-main">
          <label class="bm2-field"><span>Title</span><input type="text" id="bm2-f-title" class="bm2-input bm2-input--lg" maxlength="300" placeholder="Post title"></label>
          <label class="bm2-field"><span>Address <small id="bm2-slug-hint"></small></span>
            <span class="bm2-slug"><span>/blog/</span><input type="text" id="bm2-f-slug" class="bm2-input bm2-mono" pattern="[a-z0-9]+(-[a-z0-9]+)*" placeholder="follows-the-title"></span></label>
          <label class="bm2-field"><span>Excerpt <small>(listings, search results, and what a gated post shows)</small></span><textarea id="bm2-f-excerpt" class="bm2-input" rows="2" maxlength="2000"></textarea></label>
          <div class="bm2-field"><span>Body</span>
            <div id="bm2-body-mount" class="bm2-body"></div>
            <textarea id="bm2-f-body" hidden></textarea>
          </div>
        </div>
        <aside class="bm2-side">
          <fieldset class="bm2-box"><legend>Publishing</legend>
            <label class="bm2-field"><span>Status</span><select id="bm2-f-status" class="bm2-input">
              <option value="draft">Draft</option><option value="scheduled">Scheduled</option><option value="published">Published</option></select></label>
            <label class="bm2-field" id="bm2-when-wrap" hidden><span>Publish at <small>(your local time)</small></span><input type="datetime-local" id="bm2-f-publish-at" class="bm2-input"></label>
            <label class="bm2-field"><span>Who can read it</span><select id="bm2-f-tier" class="bm2-input">
              <option value="open">Everyone</option><option value="free">Members (free sign-up)</option></select></label>
            <p class="bm2-hint" id="bm2-tier-hint" hidden>Members posts show their excerpt and the free sign-up box until a reader signs in (Settings → Readers must be on), and stay out of the feed and site map. Everything is free.</p>
            <label class="bm2-field"><span>Comments</span><select id="bm2-f-comments" class="bm2-input">
              <option value="">As the site setting</option><option value="open">Open</option><option value="closed">Closed (shown, no new ones)</option><option value="off">Off (hidden)</option></select></label>
            <p class="bm2-hint" id="bm2-preview-wrap" hidden>Preview link (not listed, not indexed): <a id="bm2-preview" href="#" target="_blank" rel="noopener">open</a></p>
          </fieldset>
          <fieldset class="bm2-box"><legend>Organise</legend>
            <label class="bm2-field"><span>Category</span><input type="text" id="bm2-f-category" class="bm2-input" list="bm2-cats" maxlength="80"><datalist id="bm2-cats"></datalist></label>
            <label class="bm2-field"><span>Tags <small>(comma-separated)</small></span><input type="text" id="bm2-f-tags" class="bm2-input"></label>
            <label class="bm2-field"><span>Author</span><select id="bm2-f-author-id" class="bm2-input"><option value="">— name only —</option></select></label>
            <label class="bm2-field"><span>Author name</span><input type="text" id="bm2-f-author" class="bm2-input" maxlength="120"></label>
            <label class="bm2-field"><span>Series</span><select id="bm2-f-series" class="bm2-input"><option value="">— none —</option></select></label>
            <label class="bm2-field"><span>Position in series</span><input type="number" min="1" id="bm2-f-series-order" class="bm2-input"></label>
          </fieldset>
          <fieldset class="bm2-box"><legend>Picture</legend>
            <label class="bm2-field"><span>Featured image</span><input type="text" id="bm2-f-image" class="bm2-input" placeholder="/media/… or https://…"></label>
            <button type="button" class="bm2-btn bm2-btn--small" id="bm2-image-upload">Upload…</button>
            <input type="file" id="bm2-image-file" accept="image/jpeg,image/png,image/gif,image/webp" hidden>
            <button type="button" class="bm2-btn bm2-btn--small bm2-btn--outline" id="bm2-image-first" hidden>Use the first picture</button>
            <p class="bm2-hint" id="bm2-image-note" hidden></p>
            <img id="bm2-image-preview" class="bm2-thumb" alt="" hidden>
          </fieldset>
          <fieldset class="bm2-box"><legend>Search &amp; sharing</legend>
            <label class="bm2-field"><span>Title for search</span><input type="text" id="bm2-f-seo-title" class="bm2-input" maxlength="200"></label>
            <label class="bm2-field"><span>Description</span><textarea id="bm2-f-seo-desc" class="bm2-input" rows="2" maxlength="400"></textarea></label>
            <label class="bm2-field"><span>Share image</span><input type="text" id="bm2-f-seo-og" class="bm2-input" placeholder="defaults to the featured image"></label>
            <label class="bm2-field"><span>Canonical address</span><input type="text" id="bm2-f-seo-canon" class="bm2-input" placeholder="https://… (only for a post first published elsewhere)"></label>
          </fieldset>
          <p class="bm2-licences-link"><button type="button" class="bm2-linkbtn" id="bm2-licences-open" aria-haspopup="dialog">Editor licences</button></p>
        </aside>
      </div>
    </form>
  </section>

  <!-- SERIES -->
  <section class="bm2-pane" id="bm2-pane-series" role="tabpanel" aria-labelledby="bm2-tab-series" hidden>
    <p class="bm2-hint">A series groups posts in order with Previous / Next links. A course also shows "Lesson N of M". Readers find them at /blog/series/&lt;key&gt;.</p>
    <div class="bm2-two">
      <div><table class="bm2-table" id="bm2-series"><thead><tr><th>Series</th><th>Type</th><th>Posts</th><th></th></tr></thead><tbody></tbody></table></div>
      <form id="bm2-series-form" class="bm2-box" autocomplete="off">
        <h3 id="bm2-series-h">New series</h3>
        <label class="bm2-field"><span>Title</span><input type="text" id="bm2-s-title" class="bm2-input" maxlength="200"></label>
        <label class="bm2-field"><span>Key <small>(address; set once)</small></span><input type="text" id="bm2-s-key" class="bm2-input bm2-mono"></label>
        <label class="bm2-field"><span>Type</span><select id="bm2-s-type" class="bm2-input"><option value="blog-series">Series</option><option value="course">Course</option></select></label>
        <label class="bm2-field"><span>Description</span><textarea id="bm2-s-desc" class="bm2-input" rows="3"></textarea></label>
        <label class="bm2-field"><span>Gate every post in it</span><select id="bm2-s-tier" class="bm2-input"><option value="">No (each post decides)</option><option value="free">Members (free sign-up)</option></select></label>
        <div id="bm2-s-members" class="bm2-members"></div>
        <div class="bm2-bar"><button type="button" class="bm2-btn" id="bm2-s-save">Save series</button><button type="button" class="bm2-btn bm2-btn--ghost" id="bm2-s-new">Clear</button></div>
      </form>
    </div>
  </section>

  <!-- AUTHORS -->
  <section class="bm2-pane" id="bm2-pane-authors" role="tabpanel" aria-labelledby="bm2-tab-authors" hidden>
    <p class="bm2-hint">An author can be a person or a brand voice. Each has a page at /blog/author/&lt;key&gt;.</p>
    <div class="bm2-two">
      <div><table class="bm2-table" id="bm2-authors"><thead><tr><th>Author</th><th>Type</th><th></th></tr></thead><tbody></tbody></table></div>
      <form id="bm2-author-form" class="bm2-box" autocomplete="off">
        <h3 id="bm2-author-h">New author</h3>
        <label class="bm2-field"><span>Name</span><input type="text" id="bm2-a-name" class="bm2-input" maxlength="120"></label>
        <label class="bm2-field"><span>Key <small>(address)</small></span><input type="text" id="bm2-a-key" class="bm2-input bm2-mono"></label>
        <label class="bm2-field"><span>Type</span><select id="bm2-a-type" class="bm2-input"><option value="person">Person</option><option value="brand">Brand</option></select></label>
        <label class="bm2-field"><span>Role</span><input type="text" id="bm2-a-role" class="bm2-input" maxlength="120"></label>
        <label class="bm2-field"><span>Short bio</span><textarea id="bm2-a-bio" class="bm2-input" rows="2" maxlength="600"></textarea></label>
        <label class="bm2-field"><span>About <small>(longer, simple HTML allowed)</small></span><textarea id="bm2-a-about" class="bm2-input" rows="4"></textarea></label>
        <label class="bm2-field"><span>Picture</span><input type="text" id="bm2-a-avatar" class="bm2-input" placeholder="/media/… or https://…"></label>
        <button type="button" class="bm2-btn bm2-btn--small" id="bm2-a-upload">Upload…</button><input type="file" id="bm2-a-file" accept="image/jpeg,image/png,image/gif,image/webp" hidden>
        <label class="bm2-check"><input type="checkbox" id="bm2-a-logo"> Use the site logo as the picture</label>
        <label class="bm2-field"><span>Links <small>(one per line: Label | https://…)</small></span><textarea id="bm2-a-links" class="bm2-input" rows="3"></textarea></label>
        <div class="bm2-bar"><button type="button" class="bm2-btn" id="bm2-a-save">Save author</button><button type="button" class="bm2-btn bm2-btn--ghost" id="bm2-a-new">Clear</button></div>
      </form>
    </div>
  </section>

<?php if ($bmRole === 'admin'): ?>
  <!-- IMPORT & EXPORT -->
  <section class="bm2-pane" id="bm2-pane-io" role="tabpanel" aria-labelledby="bm2-tab-io" hidden>
    <div class="bm2-two">
      <div class="bm2-box">
        <h3>Import</h3>
        <p class="bm2-hint">From WordPress (WXR .xml), Substack (export .zip), Ghost (.json) or a Luminal blog export (.zip). Imported posts arrive as drafts unless you choose otherwise. Nothing is written until you press Import.</p>
        <input type="file" id="bm2-imp-file" accept=".xml,.json,.zip" class="bm2-input">
        <label class="bm2-check"><input type="checkbox" id="bm2-imp-publish"> Keep posts published when the source had them published</label>
        <label class="bm2-check"><input type="checkbox" id="bm2-imp-images" checked> Copy the posts' pictures to this site</label>
        <div class="bm2-bar"><button type="button" class="bm2-btn" id="bm2-imp-analyze">Check file</button><button type="button" class="bm2-btn bm2-btn--primary" id="bm2-imp-commit" hidden>Import</button></div>
        <div id="bm2-imp-result" class="bm2-pre" hidden></div>
      </div>
      <div class="bm2-box">
        <h3>Export</h3>
        <p class="bm2-hint">A Luminal blog export (every post, series and author; re-importable here or on another site) or Markdown files.</p>
        <div class="bm2-bar"><a class="bm2-btn" id="bm2-exp-native" href="blog_api.php?action=export_native">Download blog export (.zip)</a><a class="bm2-btn" id="bm2-exp-md" href="blog_api.php?action=export_markdown">Download Markdown (.zip)</a></div>
      </div>
    </div>
  </section>

  <!-- SETTINGS -->
  <section class="bm2-pane" id="bm2-pane-settings" role="tabpanel" aria-labelledby="bm2-tab-settings" hidden>
    <form id="bm2-settings" class="bm2-box bm2-narrow" autocomplete="off">
      <label class="bm2-field"><span>Blog title</span><input type="text" id="bm2-c-title" class="bm2-input" maxlength="120"></label>
      <label class="bm2-field"><span>Tagline</span><input type="text" id="bm2-c-tagline" class="bm2-input" maxlength="200"></label>
      <label class="bm2-field"><span>Description <small>(feed)</small></span><textarea id="bm2-c-desc" class="bm2-input" rows="2" maxlength="600"></textarea></label>
      <label class="bm2-field"><span>Posts per page</span><input type="number" min="1" max="60" id="bm2-c-per" class="bm2-input"></label>
      <label class="bm2-check"><input type="checkbox" id="bm2-c-hero"> The blog page opens with the hero carousel</label>
      <label class="bm2-field"><span>Posts in the carousel</span><input type="number" min="1" max="12" id="bm2-c-hero-n" class="bm2-input"></label>
      <label class="bm2-field"><span>Posts in the feed</span><input type="number" min="1" max="100" id="bm2-c-feed" class="bm2-input"></label>
      <label class="bm2-field"><span>New posts are readable by</span><select id="bm2-c-tier" class="bm2-input"><option value="open">Everyone</option><option value="free">Members (free sign-up)</option></select></label>
      <label class="bm2-field"><span>Blog engine</span><select id="bm2-c-engine" class="bm2-input"><option value="on">On</option><option value="off">Off (the site serves the old blog files, as before)</option></select></label>
      <fieldset class="bm2-box"><legend>Readers (free sign-up)</legend>
        <label class="bm2-check"><input type="checkbox" id="bm2-c-readers"> Readers can sign up and sign in with a 6-digit email code or link (always free; no passwords)</label>
        <label class="bm2-check"><input type="checkbox" id="bm2-c-signup-under"> Show the sign-up box under each post</label>
        <label class="bm2-field"><span>Sign-up box heading</span><input type="text" id="bm2-c-signup-head" class="bm2-input" maxlength="120" placeholder="Get new posts by email"></label>
        <label class="bm2-check"><input type="checkbox" id="bm2-c-nl-sync"> Link the blog and the newsletter: signing up joins both; members leave each one separately</label>
        <label class="bm2-check"><input type="checkbox" id="bm2-c-notify"> Email subscribers when a post goes live (only posts published after you turn this on)</label>
      </fieldset>
      <fieldset class="bm2-box"><legend>Comments</legend>
        <label class="bm2-check"><input type="checkbox" id="bm2-c-comments"> Signed-in readers can comment on posts</label>
        <label class="bm2-check"><input type="checkbox" id="bm2-c-pod-comments"> …and on podcast episodes</label>
        <?php if (is_file(SITE_ROOT . '/admin/modules/Comments/lib/comments_lib.php')): /* the Comments module owns the article switch */ ?>
        <p class="bm2-hint">Comments on articles and [[comments]] on pages: <a href="/admin/modules/Comments/Comments.php#settings">Comments &gt; Settings</a> (the same members, approval and bans).</p>
        <?php else: ?>
        <label class="bm2-check"><input type="checkbox" id="bm2-c-art-comments"> …and on articles (the same members, approval and bans)</label>
        <?php endif; ?>
        <label class="bm2-field"><span>Approval</span><select id="bm2-c-moderation" class="bm2-input">
          <option value="first">Hold a reader's first comment for approval</option><option value="all">Hold every comment for approval</option><option value="none">Show comments at once</option></select></label>
        <label class="bm2-check"><input type="checkbox" id="bm2-c-cnotify"> Email me about new comments</label>
        <label class="bm2-field"><span>Send comment emails to</span><input type="email" id="bm2-c-cnotify-to" class="bm2-input" maxlength="254" placeholder="you@yoursite.com"></label>
      </fieldset>
      <fieldset class="bm2-box"><legend>Member dashboard (/blog/account)</legend>
        <p class="bm2-hint">Every signed-in member gets a dashboard: profile, Newsletter and Blog subscriptions (separate), and their comments. These two places are yours to fill; each is hidden while empty.</p>
        <label class="bm2-field"><span>Ads / offers slot</span><select id="bm2-c-dash-slot" class="bm2-input">
          <option value="home-break">Banner (the site's home-break ad slot)</option><option value="article-end">Article-end ad slot</option><option value="rail">Rail ad (card)</option><option value="footer">Footer ad slot</option><option value="">None</option></select></label>
        <label class="bm2-field"><span>Marketplace heading</span><input type="text" id="bm2-c-market-head" class="bm2-input" maxlength="80" placeholder="Marketplace"></label>
        <label class="bm2-field"><span>Marketplace text <small>(plain text)</small></span><textarea id="bm2-c-market-text" class="bm2-input" rows="2" maxlength="600"></textarea></label>
        <label class="bm2-field"><span>Marketplace items <small>(shortcodes only: <code>[[affiliate-products]]</code>, <code>[[affiliate-product id="…"]]</code>, <code>[[recommended]]</code>, <code>[[ad-slot name="…"]]</code>)</small></span><textarea id="bm2-c-market-codes" class="bm2-input bm2-mono" rows="3" maxlength="1500"></textarea></label>
      </fieldset>
      <fieldset class="bm2-box"><legend>Editor</legend>
        <label class="bm2-check"><input type="checkbox" id="bm2-c-autosave"> Autosave drafts while editing</label>
        <label class="bm2-field"><span>Autosave every</span><select id="bm2-c-autosave-iv" class="bm2-input">
          <option value="30">30 seconds</option><option value="60">1 minute</option><option value="120">2 minutes</option></select></label>
        <p class="bm2-hint">Autosave only saves drafts, and only when something changed. A published or scheduled post is never autosaved: press Save to update it. Ctrl+S (Cmd+S) saves at any time.</p>
      </fieldset>
      <p class="bm2-hint">Put <code>[[blog]]</code> on the page at /blog. Widgets: <code>[[blog-latest count="3"]]</code>, <code>[[blog-post slug="…"]]</code>, <code>[[blog-series key="…"]]</code>. Sign-up box anywhere: <code>[[blog-signup]]</code>. Member dashboard: /blog/account. Feed: /blog/feed.xml</p>
      <div class="bm2-bar"><button type="button" class="bm2-btn" id="bm2-c-save">Save settings</button></div>
    </form>
  </section>
<?php endif; ?>

<?php if ($bmRole === 'admin'): ?>
  <!-- READERS (admin) — ->
  <section class="bm2-pane" id="bm2-pane-readers" role="tabpanel" aria-labelledby="bm2-tab-readers" hidden>
    <div class="bm2-bar">
      <p class="bm2-hint bm2-grow" id="bm2-r-summary">Loading…</p>
      <input type="search" id="bm2-r-filter" class="bm2-input bm2-input--sm" placeholder="Filter by email or name" aria-label="Filter readers">
      <a class="bm2-btn bm2-btn--small" id="bm2-r-export" href="blog_api.php?action=readers_export">Export CSV</a>
    </div>
    <p class="bm2-hint" id="bm2-r-nl"></p>
    <div class="bm2-table-wrap"><table class="bm2-table" id="bm2-readers">
      <thead><tr><th>Reader</th><th>Status</th><th class="bm2-hide-sm">Emails</th><th class="bm2-hide-sm">Joined</th><th class="bm2-hide-sm">Comments</th><th>Actions</th></tr></thead>
      <tbody><tr><td colspan="6">Loading…</td></tr></tbody>
    </table></div>
    <div class="bm2-box" id="bm2-r-outbox-box" hidden><h3>New-post emails</h3><div id="bm2-r-outbox"></div>
      <div class="bm2-bar"><button type="button" class="bm2-btn bm2-btn--small" id="bm2-r-send">Send the next batch now</button></div></div>
  </section>
<?php endif; ?>

  <!-- COMMENTS (staff and admin) — ->
  <section class="bm2-pane" id="bm2-pane-comments" role="tabpanel" aria-labelledby="bm2-tab-comments" hidden>
    <div class="bm2-bar">
      <p class="bm2-hint bm2-grow" id="bm2-cm-summary">Loading…</p>
      <select id="bm2-cm-filter" class="bm2-input bm2-input--sm" aria-label="Show">
        <option value="pending">Waiting for approval</option><option value="">All comments</option><option value="approved">Approved</option>
      </select>
      <select id="bm2-cm-type" class="bm2-input bm2-input--sm" aria-label="On">
        <option value="">Posts, articles and episodes</option><option value="post">Posts</option><option value="article">Articles</option><option value="episode">Podcast episodes</option>
      </select>
    </div>
    <div id="bm2-comments-list" class="bm2-cm-list"></div>
  </section>

  <!-- STYLE GUIDE (staff and admin) -->
  <section class="bm2-pane" id="bm2-pane-guide" role="tabpanel" aria-labelledby="bm2-tab-guide" hidden>
    <div class="bm2-bar">
      <p class="bm2-hint bm2-grow">How each part of a post looks on this site, with a note on when to use it. Drawn exactly like a published post.</p>
      <div class="bm2-seg" role="group" aria-label="Width">
        <button type="button" class="bm2-btn bm2-btn--small" data-guide-width="full" aria-pressed="true">Full width</button>
        <button type="button" class="bm2-btn bm2-btn--small" data-guide-width="390" aria-pressed="false">Phone</button>
      </div>
      <button type="button" class="bm2-btn bm2-btn--small" id="bm2-guide-notes" aria-pressed="true">Notes: on</button>
      <a class="bm2-btn bm2-btn--small bm2-btn--ghost" href="styleguide.php" target="_blank" rel="noopener">Open in a new tab</a>
    </div>
    <div class="bm2-guide-stage" id="bm2-guide-stage">
      <iframe id="bm2-guide-frame" class="bm2-guide-frame" title="Blog style guide" data-src="styleguide.php"></iframe>
    </div>
  </section>

  <!-- ABOUT -->
  <section class="bm2-pane" id="bm2-pane-about" role="tabpanel" aria-labelledby="bm2-tab-about" hidden>
    <div class="bm2-box bm2-narrow">
      <h3>Blog — BlogManager 2.0</h3>
      <p><strong>Developed for &amp; licensed to Brightborn Group for Luminal CMS by Tim Morgan &amp; Morphient AI</strong></p>
      <p>The engine and writing desk are Tim Morgan's SiteBlog 1.1.5 (Morphient AI), ported to Luminal CMS: posts, the editor (TipTap, MIT licence), drafts, scheduling, preview links, series and courses, authors, import from WordPress, Substack and Ghost, export, feed and widgets. Blog pages render inside this site's own header and footer.</p>
      <p>Readers and comments: free sign-up and sign-in by email link, subscriber posts, comments on posts and podcast episodes with a moderation queue, new-post emails, and the link to this site's newsletter. Every subscription is free.</p>
    </div>
  </section>
<?php $bmLicFile = __DIR__ . '/js/vendor/THIRD-PARTY-LICENSES.txt'; $bmLic = is_readable($bmLicFile) ? (string) file_get_contents($bmLicFile) : ''; ?>
<dialog id="bm2-licences" class="bm2-licences" aria-labelledby="bm2-licences-title">
  <div class="bm2-licences-head"><h2 id="bm2-licences-title">Editor licences</h2><button type="button" class="bm2-btn bm2-btn--small bm2-btn--outline" id="bm2-licences-close">Close</button></div>
  <p class="bm2-licences-note">The writing editor is built on open-source TipTap and ProseMirror packages, all under the MIT licence. Their notices travel with the software:</p>
  <pre class="bm2-licences-text"><?= $bmLic !== '' ? htmlspecialchars($bmLic, ENT_QUOTES, 'UTF-8') : 'The licence file is missing from js/vendor/.' ?></pre>
</dialog>
</div>

<script>window.SB_BOOT = { api: '/admin/modules/BlogManager/blog_api.php', csrf: <?= json_encode($bmCsrf) ?>, role: <?= json_encode($bmRole) ?>,
  user: <?= json_encode(substr(hash('sha256', (string) ($_SESSION['user_id'] ?? 'legacy')), 0, 12)) /* per-user list/sort preferences */ ?>,
  adminPreview: <?= json_encode(is_file(SITE_ROOT . '/admin/modules/ArticlesManager/lib/draft_preview.php')) /* fix: /blog/<slug>?preview=1 needs its guard */ ?> };</script>
<script src="<?= htmlspecialchars($bmV('js/vendor/tiptap.bundle.min.js')) ?>"></script>
<script src="<?= htmlspecialchars($bmV('js/siteblog-editor.js')) ?>"></script>
<script src="<?= htmlspecialchars($bmV('js/blog-admin.js')) ?>"></script>
<?php if (is_file(SITE_ROOT . '/admin/admin_footer.php')) require_once SITE_ROOT . '/admin/admin_footer.php'; ?>
