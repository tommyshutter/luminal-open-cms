<?php
/**
 * Luminal CMS — BlogManager 2.0: new-post email to subscribers
 * @file /admin/modules/BlogManager/lib/notify.php
 *
 * Developed for & licensed to Brightborn Group for Luminal CMS by Tim Morgan & Morphient AI
 *
 * the original publish_notify hook (sb_maybe_notify_subscribers, BL-156), rebuilt for Luminal:
 *  - Off unless the site turns it on (Settings: publish_notify_enabled). Turning it on stamps
 *    publish_notify_since. Mailed: a post the EDITOR publishes while it is on, and a SCHEDULED post whose time
 *    comes after the switch-on. Never: the back catalogue, imported, migrated or duplicated posts (they carry
 *    subscribers_notified_at = null but never pass through either door).
 *  - Queued only from the admin side: the editor's save that makes a post live, or the next admin call after a
 *    scheduled post's time passes (scheduled posts go live lazily on a read; a public read never writes or
 *    mails). Nothing is sent from a public page. Optional: cli/notify_run.php from a cron (none installed).
 *  - Open and members (free) posts; there is no paid tier (a stored "paid" reads as free). The post's subscribers_notified_at is stamped
 *    when it is queued: the stamp is the idempotency key, so a post is queued once.
 *  - Recipients are snapshotted at queue time: confirmed, subscribed, not banned readers (active newsletter
 *    subscribers are readers, bmr_nl_reconcile). Sent in batches; readers/outbox/<slug>.json keeps who got it,
 *    so a retry never mails anyone twice. Each email carries that person's unsubscribe link and the
 *    List-Unsubscribe headers.
 */
declare(strict_types=1);

require_once __DIR__ . '/readers.php';

const BMN_BATCH = 40;

function bmn_outbox_dir(): string { return bmr_dir() . '/outbox'; }

/**
 * May this post be mailed now? $editorPublish: the editor's own save just made it live (that save IS the moment
 * it went live). Otherwise only a SCHEDULED post whose time came after the switch-on is due: published posts
 * reach the scan only through import/migration/duplication, and those are never mailed.
 */
function bmn_post_due(array $post, bool $editorPublish = false): bool
{
    $c = bmr_config();
    if (!bmr_enabled() || !$c['publish_notify_enabled'] || $c['publish_notify_since'] === '') return false;
    if (!empty($post['subscribers_notified_at']) || !bm_post_is_live($post)) return false;
    if (!in_array(sb_effective_access_tier($post), ['open', 'free'], true)) return false;
    if ($editorPublish) return true;
    if (($post['status'] ?? '') !== 'scheduled') return false;
    $went = bm_ts((string) ($post['publish_at'] ?? ''));
    $since = bm_ts($c['publish_notify_since']);
    return $went > 0 && $since > 0 && $went > $since;
}

/** Queue one post (stamps subscribers_notified_at). Returns how many recipients were queued, or null. */
function bmn_queue(array $post, bool $editorPublish = false): ?int
{
    $slug = (string) ($post['slug'] ?? '');
    if ($slug === '' || !bmn_post_due($post, $editorPublish)) return null;
    $box = bmn_outbox_dir() . '/' . $slug . '.json';
    if (is_file($box)) return null;
    if (function_exists('bmr_nl_reconcile')) bmr_nl_reconcile();
    $to = [];
    foreach (bmr_all() as $r) {
        if (!is_array($r) || ($r['status'] ?? '') !== 'active' || empty($r['subscribed']) || !empty($r['banned'])) continue;
        $to[(string) $r['email']] = (string) $r['id'];                    // one per address
    }
    /* stamp first, straight into the post file (no updated_at change): if this fails, nothing is queued */
    $fresh = sb_load_post($slug);
    if (!$fresh || !empty($fresh['subscribers_notified_at'])) return null;
    $fresh['subscribers_notified_at'] = bmr_now();
    if (!sb_write_json(sb_posts_dir() . '/' . $slug . '.json', $fresh)) return null;
    sb_ensure_dir(bmn_outbox_dir());
    sb_write_json($box, ['slug' => $slug, 'title' => (string) ($fresh['title'] ?? ''), 'queued_at' => bmr_now(),
                         'to' => array_values($to), 'sent' => (object) [], 'failed' => (object) [], 'done' => !$to]);
    return count($to);
}

/** After an editor save: queue the post when that save made it live. */
function bmn_after_save(?array $before, array $after): ?int
{
    $wasLive = $before !== null && bm_post_is_live($before);
    if ($wasLive || !bm_post_is_live($after)) return null;
    /* saved as Scheduled with a time already past counts as publishing now; a future one waits for the scan */
    return bmn_queue($after, true);
}

/** Queue scheduled posts whose time has come (called from admin requests only). */
function bmn_scan(): int
{
    $c = bmr_config();
    if (!bmr_enabled() || !$c['publish_notify_enabled']) return 0;
    $n = 0;
    foreach (sb_load_post_index() as $row) {
        if (($row['status'] ?? '') !== 'scheduled' || !bm_post_is_live($row) || is_file(bmn_outbox_dir() . '/' . ($row['slug'] ?? '') . '.json')) continue;
        $post = sb_load_post((string) ($row['slug'] ?? ''));
        if ($post && bmn_queue($post) !== null) $n++;
    }
    return $n;
}

/** The email for one reader. */
function bmn_message(array $post, array $reader): array
{
    $site = bmr_site_name();
    $url = bmr_url('/blog/' . rawurlencode((string) $post['slug']));
    $title = (string) ($post['title'] ?? 'New post');
    $ex = trim((string) ($post['excerpt'] ?? ''));
    $img = (string) ($post['featured_image'] ?? '');
    if ($img !== '' && str_starts_with($img, '/')) $img = bmr_url($img);
    $inner = ($img !== '' && preg_match('#^https://#', $img) ? '<p style="margin:0 0 16px"><img src="' . bmr_e($img) . '" alt="" style="max-width:100%;border-radius:6px"></p>' : '')
        . '<h2 style="margin:0 0 10px;font-size:22px;line-height:1.3"><a href="' . bmr_e($url) . '" style="color:#111;text-decoration:none">' . bmr_e($title) . '</a></h2>'
        . ($ex !== '' ? '<p style="margin:0 0 18px;color:#444">' . bmr_e($ex) . '</p>' : '')
        . '<p style="margin:0"><a href="' . bmr_e($url) . '" style="display:inline-block;background:#111;color:#fff;text-decoration:none;font-weight:bold;padding:11px 20px;border-radius:6px">Read it</a></p>';
    $text = $title . "\n\n" . ($ex !== '' ? $ex . "\n\n" : '') . 'Read it: ' . $url . "\n\n--\nUnsubscribe: " . bmr_unsub_url($reader) . "\n";
    return ['subject' => 'New on ' . $site . ': ' . $title, 'html' => bmr_email_shell($site, $inner, $reader), 'text' => $text];
}

/** Send the next batch of every open outbox. One runner at a time (non-blocking lock). */
function bmn_run(int $batch = BMN_BATCH): array
{
    $out = ['sent' => 0, 'failed' => 0, 'left' => 0, 'busy' => false];
    if (!is_dir(bmn_outbox_dir())) return $out;
    $lk = @fopen(bmn_outbox_dir() . '/.run.lock', 'c');
    if (!$lk || !flock($lk, LOCK_EX | LOCK_NB)) { $out['busy'] = true; return $out; }
    try {
        foreach (glob(bmn_outbox_dir() . '/*.json') ?: [] as $f) {
            $box = sb_read_json($f, []);
            if (!$box || !empty($box['done'])) continue;
            $post = sb_load_post((string) ($box['slug'] ?? ''));
            $sent = (array) ($box['sent'] ?? []); $failed = (array) ($box['failed'] ?? []);
            if (!$post || !bm_post_is_live($post)) { $box['done'] = true; $box['stopped'] = 'post no longer live'; sb_write_json($f, $box); continue; }
            foreach ((array) ($box['to'] ?? []) as $rid) {
                if (isset($sent[$rid]) || isset($failed[$rid])) continue;
                if ($batch <= 0) { $out['left']++; continue; }
                $r = bmr_get((string) $rid);
                if (!$r || ($r['status'] ?? '') !== 'active' || empty($r['subscribed']) || !empty($r['banned'])) { $failed[$rid] = 'no longer subscribed'; continue; }
                $m = bmn_message($post, $r);
                $res = bmr_mail((string) $r['email'], $m['subject'], $m['html'], $m['text'], bmr_unsub_headers($r), 'blog-new-post');
                if (!empty($res['ok'])) { $sent[$rid] = time(); $out['sent']++; }
                else { $failed[$rid] = substr((string) ($res['why'] ?? 'failed'), 0, 60); $out['failed']++; }
                $batch--;
                $box['sent'] = (object) $sent; $box['failed'] = (object) $failed;
                sb_write_json($f, $box);                                    // after every message: a crash never re-sends
            }
            $left = count(array_diff((array) ($box['to'] ?? []), array_keys($sent), array_keys($failed)));
            if ($left === 0) { $box['done'] = true; $box['done_at'] = bmr_now(); $box['sent'] = (object) $sent; $box['failed'] = (object) $failed; sb_write_json($f, $box); }
        }
    } finally { flock($lk, LOCK_UN); fclose($lk); }
    return $out;
}

/** Admin tick: queue due scheduled posts, then one batch. */
function bmn_tick(): array
{
    if (!bmr_enabled() || !bmr_config()['publish_notify_enabled']) return ['queued' => 0, 'sent' => 0];
    $q = bmn_scan();
    return ['queued' => $q] + bmn_run();
}

/** For the Readers tab. */
function bmn_status(): array
{
    $rows = [];
    foreach (glob(bmn_outbox_dir() . '/*.json') ?: [] as $f) {
        $b = sb_read_json($f, []);
        $rows[] = ['slug' => (string) ($b['slug'] ?? ''), 'title' => (string) ($b['title'] ?? ''), 'queued_at' => (string) ($b['queued_at'] ?? ''),
                   'to' => count((array) ($b['to'] ?? [])), 'sent' => count((array) ($b['sent'] ?? [])), 'failed' => count((array) ($b['failed'] ?? [])),
                   'done' => !empty($b['done']), 'stopped' => (string) ($b['stopped'] ?? '')];
    }
    usort($rows, fn($a, $b) => strcmp($b['queued_at'], $a['queued_at']));
    return array_slice($rows, 0, 20);
}
