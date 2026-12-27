<?php
/**
 * Luminal CMS — BlogManager 2.0: the newsletter link
 * @file /admin/modules/BlogManager/lib/newsletter_bridge.php
 *
 * Developed for & licensed to Brightborn Group for Luminal CMS by Tim Morgan & Morphient AI
 *
 * subscribing to the newsletter subscribes you to that site's blog, and subscribing to the blog
 * subscribes you to the newsletter. All free. This file is the only place the blog talks to a newsletter, and it
 * does so through the newsletter module's OWN functions (never its files):
 *
 *   Adapter "luminal-newsletter-2" — admin/modules/Newsletter (v2.0.0, optional). Functions used: nl_subscribe(), nl_subscribers(), nl_token_action(),
 *   nl_mail_check(), nl_send_one(), nl_config().
 *   Adapter "none" — no Newsletter module: the blog keeps its own readers and says so in the admin.
 *
 * Directions (both idempotent):
 *   blog → newsletter: when a reader CONFIRMS for the FIRST time (their code or link; round 2: not on a later
 *       sign-up-box use by an existing reader, who may have left the newsletter on purpose),
 *       nl_subscribe(email, name, 'blog', ['confirmed' => true]). Never on a plain sign-in, never in a sweep:
 *       nl_subscribe() re-activates an unsubscribed person and may send their welcome mail, so it only runs on
 *       that person's own fresh consent. Bounced/complained addresses stay as they are (nl_subscribe's rule).
 *   newsletter → blog: an ACTIVE newsletter subscriber is a confirmed blog reader. Derived from nl_subscribers()
 *       (bmr_nl_reconcile, run by the admin Readers tab and before each new-post send; bmr_nl_adopt_one for one
 *       address when it asks for a link), not hooked into the newsletter, so it also covers people who joined
 *       with double opt-in off or by import. A blog-side opt-out (unsubscribed_at), a ban, or an admin removal
 *       always outranks it.
 *   Unsubscribing: each list on its own, everywhere. The blog's unsubscribe link and its
 *       RFC 8058 one-click stop blog emails only; the newsletter's own link (panels/newsletter.php) stops the
 *       newsletter only and this file never reads it back into the blog; an admin "remove reader" is blog-only.
 *       The member dashboard has one toggle per list: Newsletter (bmr_nl_set: nl_subscribe confirmed / the
 *       newsletter's own nl_token_action 'unsub') and Blog (the reader's own flag; never this file).
 */
declare(strict_types=1);

/** Load the Newsletter library for THIS site root, or false. Never loads another root's copy. */
function bmr_nl_lib(): bool
{
    static $state = null;
    if ($state !== null && empty($GLOBALS['SB_NO_MEMO'])) return $state;
    $root = sb_site_root();
    $f = $root . '/admin/modules/Newsletter/lib/newsletter.php';
    if (!is_file($f)) return $state = false;
    if (defined('SITE_ROOT') && realpath((string) SITE_ROOT) !== realpath($root)) return $state = false;   // the newsletter keys off SITE_ROOT
    if (!function_exists('nl_subscribe')) {
        if (!defined('SITE_ROOT')) define('SITE_ROOT', $root);
        require_once $f;
    }
    return $state = function_exists('nl_subscribe') && function_exists('nl_subscribers') && function_exists('nl_token_action');
}

/** Which newsletter this site uses, for the admin and the report. */
function bmr_nl_adapter(): string
{
    if (!is_file(sb_site_root() . '/admin/modules/Newsletter/lib/newsletter.php')) return 'none';
    return 'luminal-newsletter-2';
}

/** The sync is on and the Newsletter module is here (does not touch its data). */
function bmr_nl_available(): bool
{
    return bmr_config()['newsletter_sync'] && bmr_nl_lib();
}

/** The newsletter can send mail now (Amazon SES set up). */
function bmr_nl_ready(): bool
{
    static $ok = null;
    if ($ok !== null && empty($GLOBALS['SB_NO_MEMO'])) return $ok;
    if (!bmr_nl_lib() || !function_exists('nl_mail_check')) return $ok = false;
    try { return $ok = !empty(nl_mail_check()['ok']); } catch (\Throwable $e) { return $ok = false; }
}

/** blog → newsletter, on the reader's own confirmation. Never throws. */
function bmr_nl_on_confirm(array $reader): array
{
    if (!bmr_nl_available()) return ['ok' => false, 'why' => 'no newsletter sync'];
    try {
        $r = nl_subscribe((string) $reader['email'], (string) ($reader['name'] ?? ''), 'blog', ['confirmed' => true]);
        return ['ok' => true, 'status' => (string) ($r['status'] ?? '')];
    } catch (\Throwable $e) {
        error_log('[BlogManager newsletter] subscribe: ' . $e->getMessage());
        return ['ok' => false, 'why' => 'error'];
    }
}

/** The newsletter's own unsubscribe for this address (asked for on the blog's unsubscribe page). */
function bmr_nl_unsubscribe(string $email): bool
{
    if (!bmr_nl_lib()) return false;
    try {
        foreach (nl_subscribers() as $s) {
            if (is_array($s) && strcasecmp((string) ($s['email'] ?? ''), $email) === 0 && ($s['status'] ?? '') !== 'unsubscribed') {
                return nl_token_action((string) ($s['token'] ?? ''), 'unsub') !== null;
            }
        }
    } catch (\Throwable $e) { error_log('[BlogManager newsletter] unsub: ' . $e->getMessage()); }
    return false;
}

/** Active newsletter subscribers: lowercased email => name. */
function bmr_nl_active(): array
{
    if (!bmr_nl_available() || !is_file(sb_site_root() . '/admin/data/Newsletter/subscribers.json')) return [];
    $out = [];
    try {
        foreach (nl_subscribers() as $s) {
            if (!is_array($s) || ($s['status'] ?? '') !== 'active') continue;
            $e = bmr_email_norm((string) ($s['email'] ?? ''));
            if (bmr_email_ok($e)) $out[$e] = (string) ($s['name'] ?? '');
        }
    } catch (\Throwable $e) { error_log('[BlogManager newsletter] read: ' . $e->getMessage()); }
    return $out;
}

/** Apply "active newsletter subscriber = confirmed blog reader" for the given addresses. Idempotent. */
function bmr_nl_adopt(array $active): array
{
    $n = ['added' => 0, 'confirmed' => 0];
    if (!$active) return $n;
    $removed = bmr_read('removed');
    $res = bmr_change('readers', function (array &$all) use ($active, $removed, &$n) {
        $byEmail = [];
        foreach ($all as $id => $r) if (is_array($r)) $byEmail[(string) ($r['email'] ?? '')] = $id;
        foreach ($active as $email => $name) {
            if (isset($removed[bmr_hash($email)])) continue;              // an admin removed them: never re-add
            $id = $byEmail[$email] ?? null;
            if ($id === null) {
                $r = bmr_new_reader($email, bmr_clean_name($name), 'newsletter');
                $r['status'] = 'active'; $r['confirmed_at'] = bmr_now();
                $all[$r['id']] = $r; $byEmail[$email] = $r['id'];
                $n['added']++;
                continue;
            }
            $r = $all[$id];
            if (!empty($r['banned'])) continue;
            if (($r['status'] ?? '') !== 'active') {                         // proved by the newsletter's own opt-in
                $r['status'] = 'active'; $r['confirmed_at'] = bmr_now();
                if (empty($r['unsubscribed_at'])) $r['subscribed'] = true;
                $all[$id] = $r;
                $n['confirmed']++;
            }
            // an existing reader who stopped blog emails keeps that choice
        }
        return true;
    });
    return $res ? $n : ['added' => 0, 'confirmed' => 0, 'error' => 'locked'];
}

function bmr_nl_reconcile(): array
{
    if (!bmr_nl_available()) return ['added' => 0, 'confirmed' => 0, 'adapter' => bmr_nl_adapter(), 'sync' => false];
    return bmr_nl_adopt(bmr_nl_active()) + ['adapter' => bmr_nl_adapter(), 'sync' => true];
}

function bmr_nl_adopt_one(string $email): void
{
    $email = bmr_email_norm($email);
    $active = bmr_nl_active();
    if (isset($active[$email])) bmr_nl_adopt([$email => $active[$email]]);
}

/** For the admin: what this site's newsletter is and how many people the sync sees. */
function bmr_nl_info(): array
{
    $adapter = bmr_nl_adapter();
    $info = ['adapter' => $adapter, 'sync' => bmr_config()['newsletter_sync'], 'active' => null, 'list_name' => '', 'mail_ready' => false];
    if ($adapter !== 'none' && bmr_nl_lib()) {
        try {
            $info['active'] = count(bmr_nl_active());
            $info['list_name'] = function_exists('nl_config') ? (string) (nl_config()['list_name'] ?? '') : '';
            $info['mail_ready'] = bmr_nl_ready();
        } catch (\Throwable $e) {}
    }
    return $info;
}

/**
 * This address on the newsletter, read straight from its file (a page read must not create Newsletter folders,
 * which nl_dir() would): 'active' | 'pending' | 'unsubscribed' | 'bounced' | 'complained' | 'none' (not on it),
 * or '' when the newsletter is not linked here.
 */
function bmr_nl_status(string $email): string
{
    if (!bmr_nl_linked()) return '';
    $f = sb_site_root() . '/admin/data/Newsletter/subscribers.json';
    if (!is_file($f)) return 'none';
    foreach (sb_read_json($f, []) as $s) {
        if (is_array($s) && strcasecmp((string) ($s['email'] ?? ''), $email) === 0) return (string) ($s['status'] ?? 'none');
    }
    return 'none';
}

/** The dashboard's Newsletter toggle, for the signed-in reader (whose address is proved). ['ok', 'on', 'error'?]. */
function bmr_nl_set(array $reader, bool $on): array
{
    if (!bmr_nl_available()) return ['ok' => false, 'error' => 'This site has no newsletter linked to the blog.', 'code' => 404];
    $email = (string) $reader['email'];
    $st = bmr_nl_status($email);
    if ($on) {
        if (in_array($st, ['bounced', 'complained'], true)) return ['ok' => false, 'on' => false, 'error' => 'The newsletter cannot be sent to this address (an earlier one bounced or was reported). Please contact the site.', 'code' => 409];
        try { $r = nl_subscribe($email, (string) ($reader['name'] ?? ''), 'blog-dashboard', ['confirmed' => true]); }
        catch (\Throwable $e) { error_log('[BlogManager newsletter] dashboard on: ' . $e->getMessage()); return ['ok' => false, 'error' => 'It could not be saved. Please try again.', 'code' => 500]; }
        return ['ok' => ($r['status'] ?? '') === 'active', 'on' => ($r['status'] ?? '') === 'active'];
    }
    if ($st === 'active' || $st === 'pending') bmr_nl_unsubscribe($email);
    return ['ok' => true, 'on' => bmr_nl_status($email) === 'active'];
}
