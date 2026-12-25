# BlogManager 2.1 — the site blog

Developed for & licensed to Brightborn Group for Luminal CMS by Tim Morgan & Morphient AI

The blog engine comes from Tim Morgan's SiteBlog (v1.1.5, Morphient AI), ported into Luminal CMS for card
(Phase 1). It covers posts, the TipTap editor, drafts, scheduling, series and courses, authors, import and export,
an RSS feed and widgets. Every public page is drawn inside the site's own header and footer. Phase 1 shows public
posts only; 2.1 adds free readers, the member dashboard, comments with reactions and the new-post email.
There is no paid tier: the blog and the newsletter are free, and sites earn from ads.

## Addresses

| Address | What it shows |
|---|---|
| `/blog` (any page holding `[[blog]]`) | The hero carousel (newest first) at the top, then category tabs and a paged grid of cards |
| `/blog/<slug>` | One post, served by the site's own `article.php`. ArticlesManager is checked first, then the blog, then the old `admin/data/articles/` file |
| `/blog/series/<key>` | A series or course, in reading order |
| `/blog/tag/<tag>` | Posts carrying a tag |
| `/blog/author/<key>` | An author's card and their posts |
| `/blog/feed` and `/blog/feed.xml` | RSS 2.0 of the public posts, full text |
| `/blog/post/<slug>` | 301 to `/blog/<slug>` |
| `/blog/account` | Readers: the email-link page (GET shows a button, POST signs in), and the reader's own page |
| `/blog/api` | Readers' JSON API (state, comments, sign-up, comment, profile, sign out); 404 while readers are off |
| `/blog/unsubscribe` | Stop new-post emails (GET shows a button, POST acts, RFC 8058 one-click honoured) |

The rewrite rules are in the root `.htaccess`. A site served by nginx needs the same rules (see the report).

## Shortcodes

- `[[blog]]`: the blog index. Its registration stays in `includes/renderers/blog.renderer.php`.
- `[[blog-latest count="3" tag="" series="" category=""]]`: the newest public posts as cards.
- `[[blog-post slug="…"]]`: one post as a card. A gated post shows only its teaser.
- `[[blog-series key="…"]]`: one series with its posts in order.
- `[[article-showcase source="blog" hero="carousel"]]`: the hero carousel fed by blog posts.
- `[[blog-signup heading="…" text="…" button="…"]]`: the free sign-up box (nothing while readers are off).

## Readers, comments, new-post email

All off until an admin turns them on in Settings. Everything is free: there is no paid tier, and a post, series
or default stored as "paid" reads as **members (free)** (post files are not rewritten).
- **Readers** sign up with an email address. One email carries a **6-digit code** (typed into the page, in place)
  and a one-time link; either confirms them (double opt-in). Returning members sign in the same way. No passwords.
  Codes go through the Newsletter's hashed OTP store as identity-only codes (`nl_otp_issue_identity` /
  `nl_otp_verify_identity`: 10 minutes, 5 tries, 20 tries an hour per IP; they never subscribe anyone), with a
  local hashed fallback where the Newsletter module is absent. Links work once, for 30 minutes. One answer for
  every address (no account enumeration).
- **Both lists, left separately**: signing up puts a person on the newsletter and the blog (new-post emails). They
  stay on each until they opt out of either, both or neither, any time, from the dashboard. Each email's own
  unsubscribe link (and its RFC 8058 one-click) removes only that list; an admin "remove reader" is blog-only. The
  newsletter is joined on a reader's FIRST confirmation only (`lib/newsletter_bridge.php`).
- **Member dashboard** at `/blog/account`: profile (name shown with comments, email), Subscriptions (Newsletter and
  Blog toggles, saved in place), My comments (link, status, delete), and two places the site owner fills in
  Settings → Member dashboard, each hidden while empty: an ads/offers slot (the site's display-ad slot,
  AffiliateProducts `afp_render_slot`) and a marketplace section (heading, text, and the site's own ad / product
  shortcodes only).
- **Free (members) posts** open to signed-in readers; signed-out visitors see the excerpt and the sign-up box.
- **Comments** on posts and podcast episodes, signed-in readers only, plain text with emoji (kept whole; only
  invisible and direction characters are removed). **Reactions**: 👍 ❤️ 😂 😮 😢 🔥, one per member per comment,
  approved comments in open threads, stored as HMACs of the reader id. A reader's first comment waits for approval
  (setting). Staff moderate in the Comments tab; only admins ban and remove (Readers tab).
- **New-post email**: a post the editor publishes, or a scheduled post whose time comes, after the setting is
  switched on. Sent in batches from admin requests (or `cli/notify_run.php` from a cron; none installed).
- Data: `admin/data/BlogManager/readers/` (readers, links, limits, `.secret`, outbox) and `comments/`.
- **Dashboard Blog panel** (`DashPanel.php`, on the Admin Dashboard for staff and admins. Quick links
  (New post, Posts, Comments, and Settings for admins) and the post counts; a **red badge** with the number of
  comments waiting for approval (hidden at 0, "99+" above 99, hidden while comments are off) that opens the Comments
  tab filtered to waiting. Read-only. Deep links into this page: `#new`, `#posts`, `#comments`, `#comments/pending`,
  `#settings` (a tab the role lacks is ignored).

## Who can do what

- **Staff and admins:** write, edit, schedule, duplicate and delete posts; manage series and authors; upload pictures.
- **Admins only:** Settings, Import and Export.
- All admin work goes through `blog_api.php`:
  - reads are GET;
  - every change is a POST from this site's own page (same-host Origin or Referer) carrying the `X-CSRF-Token`
    that `BlogManager.php` prints.

## Visibility

There is one rule, `bm_public_posts()` / `bm_post_is_public()`, used by the post page, the index, the feed,
widgets, the showcase and the sitemap. A post is public when all of these hold:

- the engine is on;
- the post is published, or scheduled with `publish_at` in the past (lazy publish: no cron is needed);
- it is not a future-dated post;
- its tier is **open**. Members (free) posts fail closed: the page shows the excerpt and a note, and they stay out
  of the feed, the widgets and the showcase.

Drafts and scheduled posts can be previewed through the private link `/blog/<slug>?bp=<token>`, which is noindex.

## Data (never inside the module folder)

    admin/data/BlogManager/config.json        settings ("engine":"off" hands /blog/<slug> back to the old files)
    admin/data/BlogManager/posts/<slug>.json  one post
    admin/data/BlogManager/posts/index.json   generated list (sitemap + lists read it)
    admin/data/BlogManager/series.json        series and courses
    admin/data/BlogManager/authors.json       authors
    admin/data/BlogManager/import-jobs/       import log + uploads waiting to be imported (kept a day)
    media/images/blog/posts/                  post pictures (re-encoded, our own names)
    media/images/blog/authors/                author pictures

Posts moved over from the old `admin/data/articles/` files carry `legacy_markup: true`, which keeps their original
styling classes, and a `legacy` block holding the original record. Saving a changed body in the editor turns the
old styling off; the editor asks first. A migrated post cannot be deleted while its old file still exists (set it
to Draft instead). The migration itself is `cli/migrate_legacy.php`.

## Import and export

- **Import formats:** WordPress (.xml), Substack (.zip), Ghost (.json) and this blog's own export (.zip).
- **How it runs:** inside the request, with no background worker.
- **Defaults:** posts arrive as drafts, a post that already exists is skipped, and a slug already used on the site
  gets a new address.
- **Archive checks:** an upload over 64 MB, an archive with too many files, too much unpacked data, or a path
  leading outside the archive is refused before anything reads it.
- **Pictures:** remote pictures are copied only when Settings allow it. Each address is resolved once and the
  download is pinned to that IP. Private, loopback, link-local and CGNAT addresses are refused, every
  redirect is checked the same way, and every picture is re-encoded.
- **Export:** a complete .zip (posts, series, authors, pictures; never `config.json`) or a portable Markdown .zip.

## Tests

    php admin/modules/BlogManager/tests/selftest.php
    php -d sendmail_path=/bin/false admin/modules/BlogManager/tests/readers_test.php

This runs in a throw-away folder under the system temp directory and uses no network. It exits 0 when every
check passes.

## Credits

The engine, editor, importer and exporter are by Tim Morgan / Morphient AI (SiteBlog). Tim's file headers are kept
in every ported file, with the licence line added. The Luminal glue (`lib/`, `blog_api.php`, `BlogManager.php`,
`js/blog-admin.js`) was written for .

## Licence exception

Everything here is Apache-2.0 (see LICENSE and NOTICE) except the BlogManager files listed in NOTICE under "Exception to the Apache License 2.0". Included in Luminal Open by special permission: you may use, change and share this file as part of Luminal Open. No other rights are granted.
