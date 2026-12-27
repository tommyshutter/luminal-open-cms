<?php
/**
 * Luminal CMS — BlogManager 2.0: the public reader pages and JSON API
 * @file /admin/modules/BlogManager/lib/public.php
 *
 * Developed for & licensed to Brightborn Group for Luminal CMS by Tim Morgan & Morphient AI
 *
 *   /blog/api?a=state|comments|counts       GET, JSON, no-store, Vary: Cookie (sets the bmr_c CSRF cookie)
 *   /blog/api?a=signup|verify|comment|delete|react|profile|subs|signout
 *                                           POST, JSON, same Origin + X-BMR-CSRF == cookie bmr_c
 *   /blog/account?t=<link>                  GET shows a button (changes nothing); POST uses the link
 *   /blog/account                           the member dashboard: profile,
 *                                           Subscriptions (Newsletter + Blog, two separate toggles), My comments,
 *                                           an ads/offers slot and a marketplace section the site owner fills
 *   /blog/unsubscribe?u=<rid>&x=<key>       GET shows a button; POST stops BLOG emails only; RFC 8058 one-click
 * And the pieces pages print: the sign-up box ([[blog-signup]] and under each post), the comment thread
 * under each post (and, 12-05, under an ArticlesManager article: bmr_article_comments_html), and the podcast-episode
 * comment hook. They are static HTML (safe in any page cache);
 * blog-readers.js asks /blog/api for who is signed in.
 *
 * threads hold replies ('parent'); the state and comments calls hand the composer a signed
 * form-time token ('ft'); a comment POST carries it plus the honeypot field ('website'). A [[comments]] thread
 * (key cm--…) also carries the signature its shortcode printed ('tsig' over key, page and title), checked by the
 * module before the first comment creates it. Member sign-in, the API, the dashboard and unsubscribe answer when
 * readers OR the Comments module are on (bmr_identity_on). The dashboard gains "Replies to my comments" emails.
 */
declare(strict_types=1);

require_once __DIR__ . '/comments.php';
require_once __DIR__ . '/notify.php';

/* ══════════════════════════════════════════════════════════════════════
 * What pages print
 * ═══════════════════════════════════════════════════════════════════ */

function bmr_assets(): string
{
    static $done = false;
    if ($done) return '';
    $done = true;
    $js = dirname(__DIR__) . '/js/blog-readers.js';
    $v = is_file($js) ? (string) filemtime($js) : '1';
    return bmr_css() . '<script src="/admin/modules/BlogManager/js/blog-readers.js?v=' . $v . '" defer></script>';
}

/** Inherits the site's own font and colours (currentColor), so it sits in any theme; 390 px safe. */
function bmr_css(): string
{
    return '<style id="bmr-css">
.bmr-box{margin:32px 0 0;padding:18px;border:1px solid color-mix(in srgb,currentColor 22%,transparent);border-radius:12px;box-sizing:border-box;max-width:100%}
.bmr-box h2,.bmr-box h3{margin:0 0 6px;font-size:1.15rem;line-height:1.3}
.bmr-box p{margin:6px 0;line-height:1.55}
.bmr-note{opacity:.75;font-size:.88rem}
.bmr-form{display:flex;flex-wrap:wrap;gap:8px;margin:12px 0 0}
.bmr-form input[type=email],.bmr-form input[type=text],.bmr-form textarea{flex:1 1 220px;min-width:0;min-height:44px;padding:10px 12px;font:inherit;color:inherit;background:color-mix(in srgb,currentColor 6%,transparent);border:1px solid color-mix(in srgb,currentColor 60%,transparent);border-radius:8px;box-sizing:border-box}
.bmr-form textarea{flex-basis:100%;min-height:96px;resize:vertical}
.bmr-btn{min-height:44px;padding:8px 18px;font:inherit;font-weight:600;color:inherit;background:color-mix(in srgb,currentColor 12%,transparent);border:1px solid currentColor;border-radius:8px;cursor:pointer}
.bmr-btn:disabled{opacity:.6;cursor:progress}
.bmr-btn--quiet{font-weight:400;border-color:color-mix(in srgb,currentColor 35%,transparent);background:none}
.bmr-btn:focus-visible,.bmr-form :focus-visible{outline:3px solid #60a5fa;outline-offset:2px}
.bmr-box [hidden],.bmr-ep[hidden]{display:none!important}
.bmr-hp{position:absolute!important;left:-9999px!important;width:1px;height:1px;overflow:hidden}
.bmr-sr{position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0);white-space:nowrap}
.bmr-msg{margin:10px 0 0;font-size:.95rem}.bmr-msg[data-kind=error]{color:color-mix(in srgb,#ef4444 70%,currentColor)}
.bmr-list{margin:10px 0 0}
.bmr-c{padding:12px 0;border-top:1px solid color-mix(in srgb,currentColor 15%,transparent);overflow-wrap:anywhere}
.bmr-c-head{display:flex;flex-wrap:wrap;gap:4px 10px;align-items:baseline;font-size:.9rem}
.bmr-c-head b{font-size:1rem}.bmr-c-head time,.bmr-c-held{opacity:.7}
.bmr-c-body p{margin:6px 0;white-space:pre-wrap}
.bmr-c-body a{color:inherit;text-decoration:underline}
.bmr-replies{margin:6px 0 0 18px;padding-left:12px;border-left:2px solid color-mix(in srgb,currentColor 18%,transparent)}
.bmr-replies .bmr-c{padding:10px 0}
.bmr-replies .bmr-c:first-child{border-top:0}
.bmr-c[data-depth="3"] .bmr-replies,.bmr-c[data-depth="4"] .bmr-replies,.bmr-c[data-depth="5"] .bmr-replies{margin-left:8px;padding-left:8px}
.bmr-c-re{opacity:.75;font-style:italic}
.bmr-c--gone>.bmr-c-gone{margin:4px 0;font-style:italic}
.bmr-c--hit{outline:2px solid color-mix(in srgb,currentColor 45%,transparent);outline-offset:4px;border-radius:4px}
.bmr-c-tools{margin:6px 0 0}
.bmr-replyform{margin:8px 0 4px}
.bmr-replyform textarea{min-height:72px}
.bmr-box .bmr-rx button,.bmr-box .bmr-c-tools .bmr-btn{width:auto;max-width:none}   /* core mobile-master.css makes every button 100% wide on phones */
.bmr-box .bmr-rx button{padding:4px 10px;font-size:.95rem}
.bmr-row{display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin:8px 0 0}
.bmr-ep{margin:8px 0 0}.bmr-ep .bmr-box{margin:8px 0 0}
.bmr-box.bmr-ep-thread{margin:12px 0 6px;grid-column:1/-1;scroll-margin-top:80px}   /* an episode thread is a full-width block below its card */
.bmr-lists{margin:10px 0 0;padding:10px 12px;border-left:3px solid color-mix(in srgb,currentColor 35%,transparent);font-size:.9rem;line-height:1.5;opacity:.9}
.bmr-form input.bmr-code{flex:0 1 11em;font:600 1.35rem/1 ui-monospace,Menlo,Consolas,monospace;letter-spacing:.3em;text-align:center}
.bmr-link{padding:0;border:0;background:none;color:inherit;font:inherit;text-decoration:underline;cursor:pointer;min-height:44px}
.bmr-rx{display:flex;flex-wrap:wrap;gap:6px;margin:8px 0 0}
.bmr-rx button{min-width:44px;min-height:36px;padding:4px 10px;font:inherit;font-size:.95rem;color:inherit;background:none;border:1px solid color-mix(in srgb,currentColor 25%,transparent);border-radius:999px;cursor:pointer}
.bmr-rx button[aria-pressed=true]{background:color-mix(in srgb,currentColor 14%,transparent);border-color:currentColor;font-weight:600}
.bmr-rx button:disabled{opacity:.6;cursor:progress}
.bmr-dash{display:grid;gap:18px;grid-template-columns:minmax(0,1fr)}
.bmr-dash .bmr-box{margin:0}
.bmr-dash h2{font-size:1.15rem;margin:0 0 8px}
.bmr-tg{display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:8px 14px;padding:12px 0;border-top:1px solid color-mix(in srgb,currentColor 15%,transparent)}
.bmr-tg:first-of-type{border-top:0}
.bmr-tg-text{flex:1 1 220px;min-width:0}.bmr-tg-text b{display:block}
.bmr-switch{min-width:7.5em}
.bmr-switch[aria-pressed=true]{background:color-mix(in srgb,currentColor 18%,transparent)}
.bmr-mine{list-style:none;margin:0;padding:0}
.bmr-mine li{padding:12px 0;border-top:1px solid color-mix(in srgb,currentColor 15%,transparent);overflow-wrap:anywhere}
.bmr-mine li:first-child{border-top:0}
.bmr-mine .bmr-c-body p{margin:4px 0;white-space:pre-wrap}
.bmr-tag{display:inline-block;padding:1px 8px;border-radius:999px;font-size:.8rem;border:1px solid color-mix(in srgb,currentColor 30%,transparent)}
.bmr-offers{position:relative}
.bmr-offers-label{margin:0 0 6px;font-size:.75rem;letter-spacing:.06em;text-transform:uppercase;opacity:.65}
.bmr-offers img{max-width:100%;height:auto}
@media(min-width:900px){.bmr-dash{grid-template-columns:minmax(0,2fr) minmax(0,1fr)}.bmr-dash-main{grid-column:1}.bmr-dash-side{grid-column:2;grid-row:1/span 4;align-self:start}}
@media(max-width:600px){.bmr-box{padding:14px}.bmr-form .bmr-btn{flex:1 1 100%}.bmr-switch{flex:1 1 100%}.bmr-replies{margin-left:6px;padding-left:8px}.bmr-c-tools .bmr-btn{flex:0 0 auto}}
</style>';
}

/** The sign-up box: [[blog-signup heading="…" text="…" button="…"]] and under each post.
 *  $attrs (internal): ret (where the link brings them back), intent (subscribe | signin), gate (a free post's gate:
 *  the page reloads after the code so the body shows). */
function bmr_signup_box_html(array $attrs = []): string
{
    if (!bmr_enabled()) return '';
    $cfg = bmr_config();
    $head = trim((string) ($attrs['heading'] ?? '')) ?: ($cfg['signup_heading'] !== '' ? $cfg['signup_heading'] : 'Get new posts by email');
    $text = trim((string) ($attrs['text'] ?? '')) ?: 'Free, always. Enter your email and we send you a 6-digit code: new posts in your inbox, and you can join the conversation in the comments.';
    $btn = trim((string) ($attrs['button'] ?? '')) ?: 'Join free';
    $ret = bmr_safe_path((string) ($attrs['ret'] ?? ''), '');
    $intent = ($attrs['intent'] ?? 'subscribe') === 'signin' ? 'signin' : 'subscribe';
    $id = 'bmr-e-' . substr(bin2hex(random_bytes(4)), 0, 8);
    return bmr_assets() . '<div class="bmr-box bmr-signup" data-bmr="signup" data-intent="' . $intent . '"' . ($ret !== '' ? ' data-ret="' . bm_h($ret) . '"' : '') . (!empty($attrs['gate']) ? ' data-gate="1"' : '') . '>'
        . '<h3>' . bm_h($head) . '</h3><p class="bmr-note">' . bm_h($text) . '</p>'
        . '<form class="bmr-form" novalidate><label class="bmr-sr" for="' . $id . '">Email address</label>'
        . '<input type="email" id="' . $id . '" name="email" required maxlength="254" autocomplete="email" inputmode="email" placeholder="you@example.com">'
        . '<input type="text" name="website" class="bmr-hp" tabindex="-1" autocomplete="off" aria-hidden="true">'
        . '<button type="submit" class="bmr-btn">' . bm_h($btn) . '</button></form>'
        . '<p class="bmr-lists" data-f="lists">' . bm_h(bmr_lists_message()) . '</p>'
        . '<p class="bmr-msg" role="status" aria-live="polite"></p></div>';
}

/**
 * The comment thread placeholder under a post (blog-readers.js fills it). '' when comments are off for it.
 * one thread is drawn once per page (an article's own thread and a [[comments]] in its body never double);
 * the first thread on a page keeps id="comments" (the links in emails and the dashboard), later ones get their own id.
 * $attrs (Comments module): 'tsig', 'tpath', 'ttitle' (the signed claim for a cm-- thread).
 */
function bmr_comments_html(string $key, string $title = 'Comments', array $attrs = []): string
{
    static $drawn = [];
    $once = empty($GLOBALS['BMR_TEST_COOKIES']);                             // (the CLI tests draw threads many times)
    if ($once && isset($drawn[$key])) return '';
    $t = bmc_target($key);
    if (!$t || $t['state'] === 'off') return '';
    $hid = (!$once || !$drawn) ? 'comments' : 'comments-' . substr(hash('sha256', $key), 0, 8);
    if ($once) $drawn[$key] = true;
    $n = bmc_count_public($key);
    $extra = '';
    foreach (['tsig', 'tpath', 'ttitle'] as $a) if (isset($attrs[$a]) && $attrs[$a] !== '') $extra .= ' data-' . $a . '="' . bm_h((string) $attrs[$a]) . '"';
    return bmr_assets() . '<section class="bmr-box bmr-comments" id="' . $hid . '" data-bmr="comments" data-thread="' . bm_h($key) . '" data-state="' . bm_h($t['state']) . '"' . $extra . '>'
        . '<h2>' . bm_h($title) . ($n ? ' <span class="bmr-note">(' . $n . ')</span>' : '') . '</h2>'
        . '<div class="bmr-list"><p class="bmr-note">Loading comments…</p></div><div class="bmr-compose"></div>'
        . '<noscript><p class="bmr-note">Turn on JavaScript to read and write comments.</p></noscript></section>';
}

/** Everything that goes under a live post: the sign-up box (setting) and its thread. */
function bmr_post_footer_html(array $post): string
{
    if (!bmr_enabled()) return '';
    $out = '';
    if (bmr_config()['signup_under_posts']) $out .= bmr_signup_box_html(['ret' => '/blog/' . (string) $post['slug']]);
    return $out . bmr_comments_html((string) $post['slug']);
}

/**
 * the same thread under an ArticlesManager article (article.php calls this for an article that is
 * not a blog post). '' unless readers, comments and "Comments on articles" are on and the article is live. The
 * thread only, no sign-up box: its composer is the sign-in prompt, as under a post.
 */
function bmr_article_comments_html(string $slug): string
{
    if (!bmr_identity_on() || !bmc_article_threads_on()) return '';
    $k = bmc_article_key($slug);
    return $k === '' ? '' : bmr_comments_html($k);
}

/** A "free" post for a visitor who is not signed in: the excerpt + the sign-up box (in place of the body). */
function bmr_free_gate_html(array $post): string
{
    return bmr_signup_box_html(['heading' => 'This post is free for members', 'text' => 'Enter your email and we send you a 6-digit code: type it here and you can read it (and every members\' post). Free, always.',
                                'button' => 'Send my code', 'ret' => '/blog/' . (string) $post['slug'], 'gate' => true, 'intent' => 'signin']);   // reading never turns an opted-out member's blog emails back on
}

/**
 * The podcast hook (called from PodcastManager's render_podcast_feed): one comment thread per episode card
 * on the page, keyed like . Returns '' unless blog readers own episode comments on this site.
 */
function bmr_episode_threads_html(string $feedHtml): string
{
    if (!bmc_episode_threads_on()) return '';
    $rows = [];
    foreach (bmc_episodes() as $id => $e) {
        if (!str_contains($feedHtml, 'data-pf-src="' . htmlspecialchars($e['src'], ENT_QUOTES, 'UTF-8') . '"')) continue;
        $rows[] = [$e['src'], 'ep--' . $id, $e['title'], bmc_count_public('ep--' . $id)];
    }
    if (!$rows) return '';
    return bmr_assets() . '<script type="application/json" class="bmr-eps">' . json_encode($rows, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES) . '</script>';
}

/* ══════════════════════════════════════════════════════════════════════
 * /blog/api
 * ═══════════════════════════════════════════════════════════════════ */

function bmr_json(array $d, int $code = 200): void
{
    if (!headers_sent()) {
        http_response_code($code);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store, private');
        header('Vary: Cookie');
        header('X-Robots-Tag: noindex');
        header('X-Content-Type-Options: nosniff');
    }
    echo json_encode($d, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
}

/** The reader as the page may see it (never the unsub key, the cookie version or the ban flag). */
function bmr_public_me(?array $r): ?array
{
    if (!$r) return null;
    $e = (string) $r['email'];
    $at = strpos($e, '@');
    return ['name' => (string) ($r['name'] ?? ''), 'email' => $at > 1 ? substr($e, 0, 1) . str_repeat('•', min(6, $at - 1)) . substr($e, $at) : $e, 'subscribed' => !empty($r['subscribed'])];
}

/** The two lists for the dashboard: blog (bool) and newsletter (bool, or null when no newsletter is linked). */
function bmr_subs_state(array $r): array
{
    $nl = bmr_nl_status((string) $r['email']);
    return ['blog' => !empty($r['subscribed']), 'newsletter' => $nl === '' ? null : $nl === 'active', 'newsletter_status' => $nl,
            'replies' => ($r['reply_mail'] ?? true) !== false];                // "someone replied to you" emails
}

/**
 * The API. Pure: request in, [status, body] out (tests call it with arrays; bm_route prints it).
 * $server: $_SERVER-like; $get; $raw: the POST body; $cookies: $_COOKIE-like.
 */
function bmr_api(string $method, array $get, string $raw, array $server, array $cookies): array
{
    if (!bmr_identity_on()) return [404, ['ok' => false, 'error' => 'Not available on this site.']];
    $a = is_string($get['a'] ?? null) ? $get['a'] : '';
    $me = bmr_current();
    $cfg = bmr_config();

    if ($method === 'GET') {
        if ($a === 'state') {
            return [200, ['ok' => true, 'csrf' => bmr_csrf_token(), 'comments' => $cfg['comments_enabled'], 'reader' => bmr_public_me($me), 'reactions' => BMC_REACTIONS, 'lists' => bmr_lists_message(),
                          'ft' => bmc_ft_issue(), 'depth' => max(1, min(BMC_MAX_DEPTH, (int) bmc_opts()['max_depth']))]];
        }
        if ($a === 'comments') {
            $k = is_string($get['thread'] ?? null) ? $get['thread'] : '';
            $t = bmc_target($k);
            if (!$t || $t['state'] === 'off') return [404, ['ok' => false, 'error' => 'No comments here.']];
            return [200, ['ok' => true, 'state' => $t['state'], 'comments' => bmc_public($k, $me), 'reader' => bmr_public_me($me), 'reactions' => BMC_REACTIONS, 'ft' => bmc_ft_issue()]];
        }
        if ($a === 'counts') {
            $out = [];
            foreach (array_slice(explode(',', substr(is_string($get['threads'] ?? null) ? $get['threads'] : '', 0, 2000)), 0, 60) as $k) {
                if (bmc_key_ok($k) && bmc_is_episode($k) && isset(bmc_episodes()[substr($k, 4)])) $out[$k] = bmc_count_public($k);
            }
            return [200, ['ok' => true, 'counts' => (object) $out]];
        }
        return [400, ['ok' => false, 'error' => 'Unknown request.']];
    }

    if ($method !== 'POST') return [405, ['ok' => false, 'error' => 'Method not allowed.']];
    if (stripos((string) ($server['CONTENT_TYPE'] ?? ''), 'application/json') !== 0) return [415, ['ok' => false, 'error' => 'Use the form on the page.']];
    if (!bmr_csrf_ok($server, $cookies)) {
        $noCookie = !is_string($cookies[BMR_CSRF_COOKIE] ?? null) || $cookies[BMR_CSRF_COOKIE] === '';
        bmr_log_csrf($server, $noCookie);
        return [403, ['ok' => false, 'stale' => true, 'error' => $noCookie
            ? 'Your browser did not keep the small cookie this form needs (some privacy settings block it). Allow cookies for this site, reload the page and try again.'
            : 'This page was open too long. Please press the button again.']];
    }
    $in = json_decode(substr($raw, 0, 16384), true);
    if (!is_array($in)) return [400, ['ok' => false, 'error' => 'Something went wrong. Please try again.']];
    $ip = (string) ($server['REMOTE_ADDR'] ?? '0.0.0.0');
    $s = fn(string $k): string => is_string($in[$k] ?? null) ? $in[$k] : '';

    if ($a === 'signup') {
        /* The shared spam guard. A hit goes down the hidden-field path: the normal answer and timing, no email. */
        $trap = $s('website');
        $sgf = sb_site_root() . '/admin/lib/SpamGuard.php';
        if (!function_exists('spamguard_check') && is_file($sgf)) require_once $sgf;
        if (function_exists('spamguard_check')) {
            /* a member signing in again is never judged by name or address: only the hidden field and the browser name */
            $known = (bmr_find_email($s('email'))['status'] ?? '') === 'active';
            $ua = (string) ($server['HTTP_USER_AGENT'] ?? '');
            $why = $trap !== '' ? 'honeypot' : ($known ? spamguard_signals($in, $ua) : spamguard_check(['name' => $s('name'), 'email' => $s('email'), 'fields' => $in, 'ua' => $ua]));
            if ($why !== null) { spamguard_log($why, 'blog-signup', $s('name'), $s('email')); $trap = $trap !== '' ? $trap : $why; }
        }
        $r = bmr_request_link($s('email'), $s('name'), $s('intent'), $ip, $s('ret') ?: '/blog', $trap);
        return [(int) ($r['code'] ?? 200), array_diff_key($r, ['code' => 1])];
    }
    if ($a === 'verify') {
        $r = bmr_verify_code($s('email'), $s('code'), $ip);
        if (empty($r['ok'])) return [(int) ($r['code'] ?? 400), array_diff_key($r, ['code' => 1])];
        return [200, ['ok' => true, 'first' => !empty($r['first']), 'ret' => $r['ret'], 'reader' => bmr_public_me($r['reader']),
                      'message' => !empty($r['first']) ? 'You are in. ' . bmr_lists_message() : 'You are signed in.']];
    }
    if ($a === 'signout') { bmr_sign_out(); return [200, ['ok' => true]]; }
    if (!$me) return [401, ['ok' => false, 'signin' => true, 'error' => 'Please sign in first.']];

    if ($a === 'comment') {
        $k = $s('thread');
        if (bmc_key_ok($k) && bmc_is_page($k)) {                              // a [[comments]] thread proves where it lives
            if (!function_exists('cmt_claim') || !cmt_claim($k, $s('tsig'), $s('tpath'), $s('ttitle'))) return [403, ['ok' => false, 'error' => 'This page is out of date. Reload it and try again.']];
        }
        $r = bmc_post($k, $me, $in['body'] ?? '', $in['name'] ?? '', $s('page'), $ip, $s('parent'), ['hp' => $in['website'] ?? '', 'ft' => $in['ft'] ?? null]);
        if (!empty($r['ok'])) $r['ft'] = bmc_ft_issue();                      // a fresh token for the next one
        return [(int) ($r['code'] ?? 200), array_diff_key($r, ['code' => 1])];
    }
    if ($a === 'delete') {
        return bmc_delete_own($s('thread'), $s('id'), $me) ? [200, ['ok' => true]] : [404, ['ok' => false, 'error' => 'That comment is not there any more.']];
    }
    if ($a === 'react') {
        $r = bmc_react($s('thread'), $s('id'), $me, $s('emoji'), $ip);
        return [(int) ($r['code'] ?? 200), array_diff_key($r, ['code' => 1])];
    }
    if ($a === 'profile' || $a === 'subs') {
        if (bmr_rate_hit('profile', $me['id'], 30, 3600)) return [429, ['ok' => false, 'error' => 'Too many changes. Please wait a while.']];
    }
    if ($a === 'subs') {
        /* one list per call; the other is never touched */
        $list = $s('list');
        $on = ($in['on'] ?? null) === true;
        if ($list === 'newsletter') {
            $r = bmr_nl_set($me, $on);
            $state = bmr_subs_state($me);
            if (empty($r['ok'])) return [(int) ($r['code'] ?? 400), ['ok' => false, 'error' => (string) ($r['error'] ?? 'It could not be saved.'), 'subs' => $state]];
            return [200, ['ok' => true, 'subs' => $state]];
        }
        if ($list === 'replies') {                                           //
            $r = bmr_update($me['id'], function (array &$x) use ($on) { $x['reply_mail'] = $on; });
            if (!$r) return [500, ['ok' => false, 'error' => 'It could not be saved.']];
            $GLOBALS['BMR_ME'] = $r;
            return [200, ['ok' => true, 'subs' => bmr_subs_state($r)]];
        }
        if ($list !== 'blog') return [400, ['ok' => false, 'error' => 'Unknown list.']];
        $in = ['subscribed' => $on];
        $a = 'profile';
    }
    if ($a === 'profile') {
        $name = array_key_exists('name', $in) ? bmr_clean_name($in['name']) : null;
        if (array_key_exists('name', $in) && $name === '') return [400, ['ok' => false, 'error' => 'Use a name of 2 to 40 letters, not an email address or a link.']];
        $sub = array_key_exists('subscribed', $in) ? ($in['subscribed'] === true) : null;
        $r = bmr_update($me['id'], function (array &$x) use ($name, $sub) {
            if ($name !== null) $x['name'] = $name;
            if ($sub !== null && $sub !== !empty($x['subscribed'])) { $x['subscribed'] = $sub; $x['unsubscribed_at'] = $sub ? null : bmr_now(); }
        });
        if (!$r) return [500, ['ok' => false, 'error' => 'It could not be saved.']];
        $GLOBALS['BMR_ME'] = $r;
        return [200, ['ok' => true, 'reader' => bmr_public_me($r), 'subs' => bmr_subs_state($r)]];
    }
    return [400, ['ok' => false, 'error' => 'Unknown request.']];
}

/* ══════════════════════════════════════════════════════════════════════
 * /blog/account and /blog/unsubscribe (pages in the site's own header/footer)
 * ═══════════════════════════════════════════════════════════════════ */

function bmr_page_headers(): void
{
    if (headers_sent()) return;
    header('Cache-Control: no-store, private');
    header('X-Robots-Tag: noindex, nofollow');
    header('Referrer-Policy: same-origin');              // the link's token never leaks to another site (no-referrer would make the form's Origin "null")
}

/** Returns ['redirect' => path] or ['title','html','status']. */
function bmr_account(string $method, array $get, array $post, array $server): array
{
    if (!bmr_identity_on()) return ['status' => 404, 'title' => 'Not found', 'html' => '<h1>Not found</h1>'];
    $site = bmr_site_name();
    $again = fn(): string => bmr_signup_box_html(['heading' => 'Get a new code', 'text' => 'Enter your email and we send a fresh code (and link).', 'button' => 'Send my code', 'intent' => 'signin', 'ret' => '/blog/account']);
    $t = is_string($post['t'] ?? null) ? $post['t'] : (is_string($get['t'] ?? null) ? $get['t'] : '');
    if ($method === 'POST') {
        if (!bmr_same_origin($server)) return ['status' => 403, 'title' => 'Please try again', 'html' => '<h1>Please try again</h1><p>Open the link from your email again and press the button.</p>'];
        $r = bmr_consume_link($t, (string) ($server['REMOTE_ADDR'] ?? ''));
        if (!empty($r['ok'])) {
            [$path, $frag] = array_pad(explode('#', $r['ret'], 2), 2, '');
            return ['redirect' => $path . (str_contains($path, '?') ? '&' : '?') . 'joined=' . ($r['first'] ? '1' : '0') . ($frag !== '' ? '#' . $frag : '')];
        }
        return ['status' => 400, 'title' => 'Link not valid', 'html' => '<h1>That link did not work</h1><p>' . bm_h($r['error'] ?? '') . '</p>' . $again()];
    }
    if ($t !== '') {
        $p = bmr_peek_link($t);
        if (!$p['ok']) return ['status' => 200, 'title' => 'Link not valid', 'html' => '<h1>That link has expired or was already used</h1>' . $again()];
        $new = ($p['reader']['status'] ?? '') !== 'active';
        $label = $new ? 'Confirm my email and sign in' : 'Sign me in';
        return ['status' => 200, 'title' => $new ? 'Confirm your email' : 'Sign in',
                'html' => '<h1>' . ($new ? 'One click to join ' . bm_h($site) : 'Sign in to ' . bm_h($site)) . '</h1>'
                    . '<p>' . ($new ? 'Joining is free, and you can comment.' : 'Press the button to finish signing in.') . '</p>'
                    . ($new ? '<p class="bmr-lists">' . bm_h(bmr_lists_message()) . '</p>' : '')
                    . '<form method="post" action="/blog/account" class="bmr-form" data-bmr="link"><input type="hidden" name="t" value="' . bm_h($t) . '">'
                    . '<button type="submit" class="bmr-btn">' . bm_h($label) . '</button></form>' . bmr_assets()];
    }
    $me = bmr_current();
    if (!$me) return ['status' => 200, 'title' => 'Sign in', 'html' => '<h1>Your dashboard on ' . bm_h($site) . '</h1>'
        . bmr_signup_box_html(['heading' => 'Sign in or join, free', 'text' => 'Enter your email and we send you a 6-digit code. No password.', 'button' => 'Send my code', 'intent' => 'signin', 'ret' => '/blog/account'])];
    return ['status' => 200, 'title' => 'Your dashboard', 'html' => bmr_dashboard_html($me, !empty($get['joined']))];
}

/**
 * The member dashboard. Static HTML for the signed-in member (the page is
 * no-store, private); blog-readers.js wires the buttons. A page read: nothing is written.
 */
function bmr_dashboard_html(array $me, bool $joined = false): string
{
    $site = bmr_site_name();
    $subs = bmr_subs_state($me);
    $toggle = function (string $list, string $title, string $what, ?bool $on, string $extra = ''): string {
        if ($on === null) return '';
        return '<div class="bmr-tg" data-list="' . $list . '"><div class="bmr-tg-text"><b>' . bm_h($title) . '</b><span class="bmr-note">' . bm_h($what) . '</span>' . $extra . '</div>'
            . '<button type="button" class="bmr-btn bmr-switch" data-f="sub-' . $list . '" aria-pressed="' . ($on ? 'true' : 'false') . '">'
            . ($on ? 'Subscribed' : 'Not subscribed') . '</button></div>';
    };
    $nlNote = '';
    if (in_array($subs['newsletter_status'], ['bounced', 'complained'], true)) $nlNote = '<span class="bmr-note" style="display:block">Mail to this address bounced or was reported, so the newsletter cannot be sent to it. Please contact the site.</span>';

    $out = bmr_assets() . '<h1>Your dashboard</h1>'
        . ($joined ? '<p class="bmr-msg" role="status">You are in. Welcome to ' . bm_h($site) . '.</p>' : '')
        . '<div class="bmr-dash" data-bmr="account">';

    /* main column */
    $out .= '<section class="bmr-box bmr-dash-main" aria-labelledby="bmr-h-profile"><h2 id="bmr-h-profile">Profile</h2>'
        . '<p>Signed in as <b data-f="email">' . bm_h((string) $me['email']) . '</b></p>'
        . '<form class="bmr-form" novalidate data-f="name-form"><label for="bmr-name" style="flex-basis:100%">Name shown with your comments</label>'
        . '<input type="text" id="bmr-name" name="name" maxlength="40" autocomplete="nickname" value="' . bm_h($me['name'] ?? '') . '">'
        . '<button type="submit" class="bmr-btn">Save name</button></form><p class="bmr-msg" data-f="msg-profile" role="status" aria-live="polite"></p></section>';

    $out .= '<section class="bmr-box bmr-dash-main" aria-labelledby="bmr-h-subs"><h2 id="bmr-h-subs">Subscriptions</h2>'
        . '<p class="bmr-lists">' . bm_h(bmr_lists_message()) . '</p>'
        . $toggle('newsletter', 'Newsletter', 'The site\'s newsletter by email.', $subs['newsletter'], $nlNote)
        . $toggle('blog', 'Blog', 'An email when a new post goes live.', $subs['blog'])
        . $toggle('replies', 'Replies to my comments', 'An email when someone answers one of your comments.', $subs['replies'])
        . '<p class="bmr-msg" data-f="msg-subs" role="status" aria-live="polite"></p></section>';

    $mine = function_exists('bmc_by_reader') ? bmc_by_reader((string) $me['id']) : [];
    $out .= '<section class="bmr-box bmr-dash-main" aria-labelledby="bmr-h-comments"><h2 id="bmr-h-comments">My comments</h2>';
    if (!$mine) $out .= '<p class="bmr-note">You have not commented yet.</p>';
    else {
        $out .= '<ul class="bmr-mine">';
        foreach ($mine as $c) {
            $rx = '';
            foreach ($c['rx'] as $e => $n) $rx .= ' <span class="bmr-tag" title="Reactions">' . bm_h($e) . ' ' . (int) $n . '</span>';
            $where = $c['url'] !== '' ? '<a href="' . bm_h($c['url'] . '#c-' . $c['id']) . '">' . bm_h($c['title']) . '</a>' : bm_h($c['title']);
            $out .= '<li data-thread="' . bm_h($c['thread']) . '" data-id="' . bm_h($c['id']) . '"><div class="bmr-c-head"><b>' . $where . '</b>'
                . '<time datetime="' . bm_h(gmdate('c', $c['at'])) . '">' . bm_h(gmdate('M j, Y', $c['at'])) . '</time>'
                . '<span class="bmr-tag">' . ($c['status'] === 'approved' ? 'Approved' : 'Waiting for approval') . '</span>' . $rx . '</div>'
                . '<div class="bmr-c-body">' . bmc_render_html(mb_substr($c['body'], 0, 600) . (mb_strlen($c['body']) > 600 ? '…' : '')) . '</div>'
                . '<div class="bmr-row"><button type="button" class="bmr-btn bmr-btn--quiet" data-f="del">Delete</button></div></li>';
        }
        $out .= '</ul>';
    }
    $out .= '</section>';

    /* side column: offers + marketplace (each only when it has something to show) */
    $offers = bmr_dash_offers_html();
    $market = bmr_dash_market_html();
    if ($offers !== '' || $market !== '') {
        $out .= '<div class="bmr-dash-side" style="display:grid;gap:18px">';
        if ($offers !== '') $out .= '<aside class="bmr-box bmr-offers" aria-label="Offers" data-f="offers"><p class="bmr-offers-label">Sponsored</p>' . $offers . '</aside>';
        if ($market !== '') $out .= $market;
        $out .= '</div>';
    }

    $out .= '<section class="bmr-box bmr-dash-main"><div class="bmr-row"><button type="button" class="bmr-btn bmr-btn--quiet" data-f="signout">Sign out</button>'
        . '<a href="/blog" style="margin-left:6px">Back to the blog</a></div><p class="bmr-msg" data-f="msg-out" role="status" aria-live="polite"></p></section>';
    return $out . '</div>';
}

/** The dashboard's ads/offers slot: the site's own display-ad slot (AffiliateProducts afp_render_slot, ), or ''. */
function bmr_dash_offers_html(): string
{
    $slot = bmr_config()['dashboard_ad_slot'];
    if ($slot === '') return '';
    if (!function_exists('afp_render_slot')) {
        $f = sb_site_root() . '/admin/modules/AffiliateProducts/lib/afp_slots.php';
        if (!is_file($f)) return '';
        try { require_once $f; } catch (\Throwable $e) { return ''; }
        if (!function_exists('afp_render_slot')) return '';
    }
    try { $html = (string) afp_render_slot($slot, []); } catch (\Throwable $e) { error_log('[BlogManager dashboard] ad slot: ' . $e->getMessage()); return ''; }
    return trim(strip_tags($html, '<img><video><iframe><svg>')) === '' ? '' : $html;
}

/**
 * The marketplace section the site owner fills (Settings → Member dashboard): a heading, a plain-text intro, and
 * the site's own ad / product shortcodes (BMR_DASH_SHORTCODES only, checked again here). '' when empty or when
 * nothing renders. Never prints a raw [[shortcode]].
 */
function bmr_dash_market_html(): string
{
    $c = bmr_config();
    $codes = bmr_dash_shortcodes_clean($c['dashboard_market_shortcodes']);
    $body = '';
    if ($codes !== '' && function_exists('apply_shortcodes')) {
        try { $body = (string) apply_shortcodes($codes); } catch (\Throwable $e) { error_log('[BlogManager dashboard] market: ' . $e->getMessage()); $body = ''; }
        $body = (string) preg_replace('/\[\[[^\]]*\]\]/', '', $body);
        if (trim(strip_tags($body, '<img><video><iframe><svg>')) === '') $body = '';
    }
    $text = trim($c['dashboard_market_text']);
    if ($body === '' && $text === '') return '';
    $head = trim($c['dashboard_market_heading']) !== '' ? trim($c['dashboard_market_heading']) : 'Marketplace';
    return '<section class="bmr-box bmr-market" aria-labelledby="bmr-h-market" data-f="market"><h2 id="bmr-h-market">' . bm_h($head) . '</h2>'
        . ($text !== '' ? '<p>' . nl2br(bm_h($text), false) . '</p>' : '') . $body . '</section>';
}

/** Keep only whole [[name …]] shortcodes from the allowed list, one per line; '' when none. */
function bmr_dash_shortcodes_clean(string $raw): string
{
    $out = [];
    if (preg_match_all('/\[\[\s*([a-z][a-z0-9-]*)((?:\s+[a-z_][a-z0-9_-]*="[^"\[\]<>]{0,200}")*)\s*\]\]/i', $raw, $m, PREG_SET_ORDER)) {
        foreach ($m as $x) if (in_array(strtolower($x[1]), BMR_DASH_SHORTCODES, true)) $out[] = '[[' . strtolower($x[1]) . $x[2] . ']]';
    }
    return implode("\n", array_slice($out, 0, 6));
}

function bmr_unsubscribe_page(string $method, array $get, array $post, string $raw): array
{
    $rid = is_string($get['u'] ?? null) ? $get['u'] : (is_string($post['u'] ?? null) ? $post['u'] : '');
    $key = is_string($get['x'] ?? null) ? $get['x'] : (is_string($post['x'] ?? null) ? $post['x'] : '');
    $site = bmr_site_name();
    $r = bmr_unsub_lookup($rid, $key);
    if (!$r) return ['status' => 404, 'title' => 'Unsubscribe', 'html' => '<h1>This unsubscribe link is not valid any more</h1><p>If you still get email from us, use the link in the newest one, or manage your emails from <a href="/blog/account">your dashboard</a>.</p>'];
    $nl = bmr_nl_linked();
    $l = is_string($get['l'] ?? null) ? $get['l'] : (is_string($post['l'] ?? null) ? $post['l'] : '');
    if ($l === 'replies') {                                                            // reply emails only
        if ($method === 'POST') {
            bmr_unsubscribe($rid, $key, 'replies');
            if (str_contains($raw, 'List-Unsubscribe=One-Click')) return ['status' => 200, 'plain' => 'Unsubscribed'];
            return ['status' => 200, 'title' => 'Unsubscribed', 'html' => '<h1>Done</h1><p>You will not get emails about replies to your comments on ' . bm_h($site) . ' any more. Nothing else changed.</p>'
                . '<p class="bmr-note">Turn them back on any time from <a href="/blog/account">your dashboard</a>.</p>'];
        }
        return ['status' => 200, 'title' => 'Unsubscribe', 'html' => '<h1>Stop reply emails from ' . bm_h($site) . '?</h1>'
            . '<p>This stops the emails that tell you someone answered one of your comments. Nothing else changes.</p>'
            . '<form method="post" class="bmr-form" data-bmr="link">'
            . '<input type="hidden" name="u" value="' . bm_h($rid) . '"><input type="hidden" name="x" value="' . bm_h($key) . '"><input type="hidden" name="l" value="replies">'
            . '<button type="submit" class="bmr-btn">Stop reply emails</button></form>' . bmr_assets()];
    }
    if ($method === 'POST') {
        $oneClick = str_contains($raw, 'List-Unsubscribe=One-Click');                  // RFC 8058 (mail providers)
        bmr_unsubscribe($rid, $key);                                                   // the blog's list only, always
        if ($oneClick) return ['status' => 200, 'plain' => 'Unsubscribed'];
        return ['status' => 200, 'title' => 'Unsubscribed', 'html' => '<h1>Done</h1><p>You will not get new-post emails from the blog on ' . bm_h($site) . ' any more.</p>'
            . ($nl ? '<p>This did not change the newsletter: it has its own unsubscribe link in every newsletter email.</p>' : '')
            . '<p class="bmr-note">You can still sign in and comment, and turn either list on or off any time from <a href="/blog/account">your dashboard</a>.</p>'];
    }
    return ['status' => 200, 'title' => 'Unsubscribe', 'html' => '<h1>Stop the blog\'s emails from ' . bm_h($site) . '?</h1>'
        . '<p>This stops new-post emails from the blog only.' . ($nl ? ' The newsletter is separate: it has its own unsubscribe link, and both are on your dashboard.' : '') . '</p>'
        . '<form method="post" class="bmr-form" data-bmr="link">'
        . '<input type="hidden" name="u" value="' . bm_h($rid) . '"><input type="hidden" name="x" value="' . bm_h($key) . '">'
        . '<button type="submit" class="bmr-btn">Unsubscribe from the blog</button></form>'
        . '<p class="bmr-note"><a href="/blog/account">Manage both lists on your dashboard</a></p>' . bmr_assets()];
}

/** Print one of the reader routes (called by bm_route for r = api | account | unsubscribe). */
function bmr_route(string $r): void
{
    $method = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');
    $raw = $method === 'POST' ? (string) file_get_contents('php://input', false, null, 0, 16384) : '';
    if ($r === 'api') { [$code, $body] = bmr_api($method, $_GET, $raw, $_SERVER, $_COOKIE); bmr_json($body, $code); return; }
    bmr_page_headers();
    $page = $r === 'account' ? bmr_account($method, $_GET, $_POST, $_SERVER) : bmr_unsubscribe_page($method, $_GET, $_POST, $raw);
    if (isset($page['redirect'])) { header('Location: ' . bmr_safe_path($page['redirect']), true, 303); return; }
    if (isset($page['plain'])) { http_response_code((int) $page['status']); header('Content-Type: text/plain; charset=utf-8'); echo $page['plain']; return; }
    bm_shell((string) $page['title'], '', '', $page['html'], (int) $page['status']);
}
