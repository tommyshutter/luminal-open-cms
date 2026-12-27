# Comments

Member comments anywhere on a Luminal site.

- `[[comments allow="member-only"]]` puts a thread on a page, in a content stack or in an HTML block.
  - `id="name"` names the thread. Recommended, because it stays put when other things on the page move.
  - `scope="block"` with an id gives one thread that follows its block onto every page.
  - `title="..."` sets the heading.
- Every published article gets a thread at its foot while "Under every article" is on. That is the default.

## Who can comment

Members only. A visitor enters an email address and types the 6-digit code sent to it (or presses the link). There are no passwords.

The first confirmation joins the blog's list, and the newsletter where it is linked. A commenter is therefore a subscriber. Each list can be left separately from the member dashboard (`/blog/account`).

## How it is built

- **One engine.** BlogManager's readers and comments (`admin/modules/BlogManager/lib/readers.php`, `lib/comments.php`) hold every comment on the site: blog posts, podcast episodes, articles and these threads.
  - There is one store, one moderation queue, one ban list and one member identity.
  - This module adds the shortcode, the article switch, the page-thread register, its settings and the admin page.
  - It needs BlogManager, which ships in Luminal Open. It calls no hub or outside service.
- **Thread keys.**
  - `cm--p.<page>.<id>` is a thread on one page.
  - `cm--b.<id>` is a thread that follows a block.
  - Articles use `art--<slug>`, posts use their slug and episodes use `ep--<id>`.
  - A page thread is registered by its first comment. That comment must carry the signature the shortcode printed (an HMAC over key, page and title), so nobody can create threads at made-up keys.
- **Threads.**
  - A reply carries `parent`; records without it are top level (nothing to migrate).
  - Reply depth is a setting (default 4). A deeper reply joins the level above and keeps who it answers.
  - A deleted comment that still has replies stays as "Comment removed".
- **Antispam.**
  - Members only, with first comments held by default.
  - A hidden bot field.
  - A signed form-time token: a post made sooner than 4 s after the box opened is refused.
  - Rate limits per member, network and site, and duplicates refused.
  - These are held for review: more than 2 links, link shorteners, listed words, shouting and long character runs.
  - Machine-made display names are refused (core SpamGuard).
  - Banned members are silently dropped.
- **Email.**
  - Someone answered: one email per approved reply, never about your own reply, with a one-click unsubscribe for reply emails only.
  - A comment waiting for approval: the owner is emailed at the setting address, or the site contact email.
  - Reply-by-email is not built yet (v2).

## Data

These live only under `admin/data/`, never in this folder:

- `admin/data/Comments/config.json` holds the settings.
- `admin/data/Comments/threads.json` holds the page threads (page, title, open / closed / hidden).
- `admin/data/BlogManager/comments/<key>.json` holds the comments themselves, shared with the blog.
- `admin/data/BlogManager/readers/` holds the members.

## Admin

The admin page is **Comments** (staff and admins):

- the queue (approve, delete, ban), with filters by kind
- page threads (open, close, hide)
- settings (admins)
- a how-to

There are no browser popups.

## Tests

`php -d sendmail_path=/bin/false admin/modules/Comments/tests/comments_test.php`

---
Developed for & licensed to Brightborn Group for Luminal CMS by Tim Morgan & Morphient AI
