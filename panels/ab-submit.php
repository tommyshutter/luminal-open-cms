<?php
/**
 * AudienceBuilder — Public Form Submission Endpoint
 *
 * Accepts POST from frontend forms, stores lead locally,
 * forwards to hub (node mode), sends email notification (hub mode).
 *
 * Store-and-Forward (Node Mode):
 * When hub_url is configured, this endpoint operates as a node:
 * 1. Store lead locally in leads/ + sent/ directories
 * 2. Forward to hub's ab-submit.php via cURL
 * 3. Record hub response status locally
 *
 * Rate-limited: 20 submissions per IP per hour.
 * No auth required (public endpoint).
 *
 * @endpoint POST /panels/ab-submit.php
 */
declare(strict_types=1);

if (!defined('SITE_ROOT')) define('SITE_ROOT', dirname(__DIR__));

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

// Handle preflight
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

function ab_submit_json(array $data, int $code = 200): void {
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_SLASHES);
    exit;
}

// Only accept POST
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    ab_submit_json(['ok' => false, 'error' => 'POST required'], 405);
}

// ── Rate limiting (20/hour per IP) ──

$clientIp = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
$ipHash   = substr(md5($clientIp . date('Y-m-d-H')), 0, 12);
$rateFile = sys_get_temp_dir() . '/ab_rate_' . $ipHash;
$rateCount = 0;

if (is_file($rateFile)) {
    $rateData = json_decode(file_get_contents($rateFile), true);
    if (($rateData['hour'] ?? '') === date('Y-m-d-H')) {
        $rateCount = (int)($rateData['count'] ?? 0);
    }
}

if ($rateCount >= 20) {
    ab_submit_json(['ok' => false, 'error' => 'Rate limit exceeded. Please try again later.'], 429);
}

// Increment rate counter
file_put_contents($rateFile, json_encode([
    'hour'  => date('Y-m-d-H'),
    'count' => $rateCount + 1,
]), LOCK_EX);

// ── Parse input ──

$input = json_decode(file_get_contents('php://input'), true);
if (!$input) {
    // Fallback to form-encoded
    $input = $_POST;
}

$action = $input['action'] ?? '';
if ($action !== 'submit_lead') {
    ab_submit_json(['ok' => false, 'error' => 'Invalid action'], 400);
}

// ── Validate required fields ──

$name  = is_string($input['name'] ?? null) ? trim($input['name']) : '';
$email = is_string($input['email'] ?? null) ? trim($input['email']) : '';

// a form whose own definition leaves "name" optional may arrive without one.
// A relayed lead (source_site set) was already checked against its form on the site that relayed it.
$__nameOptional = false;
if ($name === '' && $email !== '') {
    $__fs = preg_replace('/[^a-z0-9_-]/', '', strtolower((string)($input['form_id'] ?? '')));
    $__fd = $__fs !== '' ? SITE_ROOT . '/admin/data/AudienceBuilder/forms/' . $__fs . '.json' : '';
    if ($__fd !== '' && is_file($__fd)) {
        $__fj = json_decode((string)file_get_contents($__fd), true);
        $__nameOptional = true;
        foreach ((array)($__fj['fields'] ?? []) as $__f) {
            if (is_array($__f) && ($__f['name'] ?? '') === 'name' && !empty($__f['required'])) $__nameOptional = false;
        }
    } elseif ($__fs !== '' && trim((string)($input['source_site'] ?? '')) !== '') {
        $__nameOptional = true;
    }
}
if ($email === '' || ($name === '' && !$__nameOptional)) {
    ab_submit_json(['ok' => false, 'error' => 'Name and email are required'], 400);
}

if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    ab_submit_json(['ok' => false, 'error' => 'Invalid email address'], 400);
}

// ── Spam guard (earliest server-side choke point; the one shared guard, admin/lib/SpamGuard.php) ──
// Rejects BEFORE any storage, hub-forward, newsletter sign-up or notification: hidden field filled, a browser name no
// browser sends, random-letter names, random-letter messages, Gmail dot spam, link dumps.
// Silent drop: the visitor gets the normal success answer, so bots get no signal to adapt. Every reject is logged for
// false-positive audit (AudienceBuilder/spam_rejected/YYYY-MM.json). No email and no Telegram is sent for one.
// A lead relayed by another site carries source_site and that server's own (empty) browser name; only what it says is judged.
$spamLib = SITE_ROOT . '/admin/lib/SpamGuard.php';
if (is_file($spamLib)) require_once $spamLib;
if (function_exists('spamguard_check')) {
    $__sgSlug = preg_replace('/[^a-z0-9_-]/', '', strtolower(is_string($input['form_id'] ?? null) ? $input['form_id'] : ''));
    $__sgFile = $__sgSlug !== '' ? SITE_ROOT . '/admin/data/AudienceBuilder/forms/' . $__sgSlug . '.json' : '';
    $__sgForm = $__sgFile !== '' && is_file($__sgFile) ? (json_decode((string)file_get_contents($__sgFile), true) ?: []) : [];
    $__sgCfg  = is_file(SITE_ROOT . '/admin/data/AudienceBuilder/config.json') ? (json_decode((string)file_get_contents(SITE_ROOT . '/admin/data/AudienceBuilder/config.json'), true) ?: []) : [];
    $__sgReal = []; $__sgText = ['message', 'notes', 'note', 'details', 'comments'];
    foreach ((array)($__sgForm['fields'] ?? []) as $__f) {
        if (!is_array($__f) || !is_string($__f['name'] ?? null)) continue;
        $__sgReal[] = $__f['name'];                                            // a question this form really asks is never a trap
        if (($__f['type'] ?? '') === 'textarea') $__sgText[] = $__f['name'];
    }
    $__sgTexts = [];
    foreach (array_unique($__sgText) as $__k) if (is_string($input[$__k] ?? null)) $__sgTexts[] = $input[$__k];
    $spamReason = spamguard_check([
        'name' => $name, 'email' => $email, 'texts' => $__sgTexts, 'fields' => $input, 'not_traps' => $__sgReal,
        'ua' => (string)($_SERVER['HTTP_USER_AGENT'] ?? ''),
        'elapsed_ms' => is_scalar($input['ab_ms'] ?? null) ? (int)$input['ab_ms'] : 0,
        'min_ms' => max(0, (int)($__sgCfg['spam_min_ms'] ?? 0)),                // off unless the site sets it
    ]);
    if ($spamReason !== null) {
        $rejLog = spamguard_log($spamReason, 'ab-submit', $name, $email, [
            'form' => $__sgSlug, 'source_site' => is_string($input['source_site'] ?? null) ? trim($input['source_site']) : '', 'sample' => trim((string)($__sgTexts[0] ?? '')),
        ]);

        // ── Burst tripwire: 8+ rejects in 15 minutes send ONE Telegram an hour. Only where the site asks for it
        // ("spam_burst_alert": true in AudienceBuilder/config.json); a reject alerts nobody by default. ──
        if (!empty($__sgCfg['spam_burst_alert'])) {
            $nowTs = time(); $recent = 0;
            foreach ($rejLog as $r) { $rt = strtotime((string)($r['rejected_at'] ?? '')); if ($rt && ($nowTs - $rt) <= 900) $recent++; }
            $markFile = SITE_ROOT . '/admin/data/AudienceBuilder/spam_rejected/.last_burst_alert';
            $lastAlert = is_file($markFile) ? (int)trim((string)@file_get_contents($markFile)) : 0;
            $tgLib = SITE_ROOT . '/admin/lib/TelegramNotify.php';
            if ($recent >= 8 && ($nowTs - $lastAlert) >= 3600 && is_file($tgLib)) {
                require_once $tgLib;
                if (function_exists('tg_alert')) {
                    $dom = preg_replace('/^www\./', '', strtolower($_SERVER['HTTP_HOST'] ?? $_SERVER['SERVER_NAME'] ?? 'unknown'));
                    tg_alert('warning', '🤖 Bot signup burst — ' . $dom,
                        "{$recent} junk signups blocked in the last 15 min.\nSpamGuard is dropping them silently — no action needed unless this persists.");
                }
                @file_put_contents($markFile, (string)$nowTs, LOCK_EX);
            }
        }

        ab_submit_json(['ok' => true, 'lead_id' => null, 'status' => 'received']);
    }
}

// ── Sanitize fields ──
// Accept all form fields dynamically (form builder creates arbitrary names).
// Skip internal/system keys and UTM/tracking (handled separately below).

$systemKeys = ['action', 'source_site', 'form_id', '_token', 'ab_hp', 'ab_ms'];
$utmKeys    = ['source_url', 'utm_source', 'utm_medium', 'utm_campaign'];

$fields = [];
foreach ($input as $key => $val) {
    if (!is_string($key) || !is_string($val)) continue;
    if (in_array($key, $systemKeys, true)) continue;
    $key = preg_replace('/[^a-zA-Z0-9_-]/', '', $key);
    if ($key === '' || strlen($key) > 64) continue;
    $val = trim($val);
    if ($val === '') continue;
    // Cap field value length (64 KB — generous for textareas)
    if (strlen($val) > 65536) $val = substr($val, 0, 65536);
    $fields[$key] = htmlspecialchars($val, ENT_QUOTES, 'UTF-8');
}

// ── Determine domain ──

$domain = $_SERVER['HTTP_HOST'] ?? $_SERVER['SERVER_NAME'] ?? 'unknown';
$domain = preg_replace('/^www\./', '', strtolower($domain));

// ── Load config ──

$configFile = SITE_ROOT . '/admin/data/AudienceBuilder/config.json';
if (!is_file($configFile)) {
    ab_submit_json(['ok' => false, 'error' => 'Audience Builder not configured'], 503);
}

$config = json_decode(file_get_contents($configFile), true) ?: [];

// ── Detect mode: node (has hub_url) vs hub (no hub_url) ──

$hubUrl    = trim($config['hub_url'] ?? '');
$isNode    = $hubUrl !== '' && !empty($config['hub_enabled']);
$sourceSite = trim($input['source_site'] ?? '');

// ── Generate lead record ──

$leadId = 'AB-' . date('Ymd') . '-' . substr(uniqid(), -6);
$lead = [
    'id'           => $leadId,
    'domain'       => $domain,
    'source_site'  => $sourceSite !== '' ? $sourceSite : $domain,
    'submitted_at' => date('c'),
    'ip_hash'      => substr(md5($clientIp), 0, 8),
    'source_url'   => $fields['source_url'] ?? '',
    'utm'          => [
        'source'   => $fields['utm_source'] ?? '',
        'medium'   => $fields['utm_medium'] ?? '',
        'campaign' => $fields['utm_campaign'] ?? '',
    ],
    'fields'       => $fields,
    'status'       => 'stored',
    'hub_status'   => null,
    'email_status' => 'skipped',
];

// ══════════════════════════════════════════════════════
// NODE MODE — Store locally in leads/ + sent/, forward to hub
// ══════════════════════════════════════════════════════

if ($isNode) {
    $lead['status'] = 'pending';

    // Store lead in leads/ directory
    if (!empty($config['store_leads']) || !isset($config['store_leads'])) {
        $leadsDir = SITE_ROOT . '/admin/data/AudienceBuilder/leads';
        if (!is_dir($leadsDir)) @mkdir($leadsDir, 0775, true);
        $leadsMonth = date('Y-m');
        $leadsMonthFile = $leadsDir . '/' . $leadsMonth . '.json';
        $leadsExisting = is_file($leadsMonthFile) ? (json_decode(file_get_contents($leadsMonthFile), true) ?: []) : [];
        $leadsExisting[] = $lead;
        file_put_contents($leadsMonthFile, json_encode($leadsExisting, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), LOCK_EX);
        @chmod($leadsMonthFile, 0664);
    }

    $sentId = 'SENT-' . date('Ymd') . '-' . substr(uniqid(), -6);
    $sentRecord = [
        'id'           => $sentId,
        'lead_id'      => null,
        'domain'       => $domain,
        'submitted_at' => date('c'),
        'fields'       => $fields,
        'hub_url'      => $hubUrl,
        'hub_status'   => 'pending',
        'hub_response' => null,
        'hub_error'    => null,
        'retries'      => 0,
        'last_retry'   => null,
    ];

    // Store in sent/ directory
    $sentDir = SITE_ROOT . '/admin/data/AudienceBuilder/sent';
    if (!is_dir($sentDir)) @mkdir($sentDir, 0775, true);

    $month     = date('Y-m');
    $monthFile = $sentDir . '/' . $month . '.json';
    $existing  = is_file($monthFile) ? (json_decode(file_get_contents($monthFile), true) ?: []) : [];

    // Forward to hub
    $forwardUrl = rtrim($hubUrl, '/') . '/panels/ab-submit.php';
    $forwardPayload = array_merge($input, [
        'source_site' => $domain,
    ]);
    unset($forwardPayload['ab_hp'], $forwardPayload['ab_ms']);   // this site already judged them

    $ch = curl_init($forwardUrl);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => json_encode($forwardPayload, JSON_UNESCAPED_SLASHES),
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT        => 15,
        CURLOPT_FOLLOWLOCATION => true,
    ]);

    $hubBody    = curl_exec($ch);
    $hubCode    = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $hubCurlErr = curl_error($ch);

    if ($hubCurlErr !== '') {
        $sentRecord['hub_status'] = 'hub_error';
        $sentRecord['hub_error']  = 'cURL: ' . $hubCurlErr;
    } elseif ($hubCode >= 200 && $hubCode < 300) {
        $hubResp = json_decode((string)$hubBody, true) ?: [];
        if (!empty($hubResp['ok'])) {
            $sentRecord['hub_status']   = 'delivered';
            $sentRecord['lead_id']      = $hubResp['lead_id'] ?? null;
            $sentRecord['hub_response'] = [
                'status'  => $hubResp['status'] ?? null,
                'lead_id' => $hubResp['lead_id'] ?? null,
            ];
        } else {
            $sentRecord['hub_status'] = 'hub_failed';
            $sentRecord['hub_error']  = $hubResp['error'] ?? 'Hub returned error';
            $sentRecord['hub_response'] = $hubResp;
        }
    } else {
        $sentRecord['hub_status'] = 'hub_error';
        $sentRecord['hub_error']  = "Hub HTTP {$hubCode}";
    }

    // Update lead in leads/ with hub response status
    if (!empty($config['store_leads']) || !isset($config['store_leads'])) {
        $leadsMonthFile = SITE_ROOT . '/admin/data/AudienceBuilder/leads/' . date('Y-m') . '.json';
        if (is_file($leadsMonthFile)) {
            $leads = json_decode(file_get_contents($leadsMonthFile), true) ?: [];
            foreach ($leads as &$l) {
                if (($l['id'] ?? '') === $leadId) {
                    $l['status'] = $sentRecord['hub_status'] === 'delivered' ? 'stored' : 'pending';
                    $l['hub_status'] = $sentRecord['hub_status'];
                    break;
                }
            }
            unset($l);
            file_put_contents($leadsMonthFile, json_encode($leads, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), LOCK_EX);
        }
    }

    // Save sent record
    $existing[] = $sentRecord;
    file_put_contents($monthFile, json_encode($existing, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), LOCK_EX);
    @chmod($monthFile, 0664);

    // Return response to frontend form
    ab_submit_json([
        'ok'         => true,
        'sent_id'    => $sentId,
        'lead_id'    => $sentRecord['lead_id'],
        'hub_status' => $sentRecord['hub_status'],
        'status'     => $sentRecord['hub_status'] === 'delivered' ? 'stored' : 'pending',
    ]);
}

// ══════════════════════════════════════════════════════
// HUB / DIRECT MODE — Process lead locally
// ══════════════════════════════════════════════════════

// ── Store lead locally ──

if (!empty($config['store_leads']) || !isset($config['store_leads'])) {
    $leadsDir = SITE_ROOT . '/admin/data/AudienceBuilder/leads';
    if (!is_dir($leadsDir)) @mkdir($leadsDir, 0775, true);

    $month = date('Y-m');
    $monthFile = $leadsDir . '/' . $month . '.json';
    $existing = is_file($monthFile) ? (json_decode(file_get_contents($monthFile), true) ?: []) : [];
    $existing[] = $lead;
    file_put_contents($monthFile, json_encode($existing, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), LOCK_EX);
    @chmod($monthFile, 0664);
}

// random-letter bot submissions are still stored, but do not email or Telegram anyone.
// A name or message counts only if it is one unbroken run of 12+ letters that flips case at least 6 times.
if (!function_exists('ab_lead_is_gibberish')) {
    function ab_lead_is_gibberish(array $fields): bool {
        foreach (['name', 'first_name', 'message'] as $k) {
            $s = trim((string)($fields[$k] ?? ''));
            if (strlen($s) < 12 || !preg_match('/^[A-Za-z]+$/', $s)) continue;
            $flips = 0;
            for ($i = 1, $n = strlen($s); $i < $n; $i++) { if (ctype_lower($s[$i]) !== ctype_lower($s[$i - 1])) $flips++; }
            if ($flips >= 6) return true;
        }
        return false;
    }
}
$__abGibberish = ab_lead_is_gibberish($fields);

// ── Send email notification via Mailgun ──

if (!$__abGibberish && !empty($config['mailgun']['notify_enabled'])) {
    $notifyTo = $config['mailgun']['notify_to'] ?? '';
    if ($notifyTo !== '') {
        $mgmFunctions = SITE_ROOT . '/admin/modules/MailgunManager/MailgunManagerFunctions.php';
        if (is_file($mgmFunctions)) {
            require_once $mgmFunctions;
            $mgConfig = mgm_load_config();
            $mgApiKey = $mgConfig['api_key'] ?? '';
            $mgDomain = $mgConfig['domain'] ?? '';

            if ($mgApiKey !== '' && $mgDomain !== '') {
                $mgBase = mgm_api_base($mgConfig['region'] ?? 'us');
                $subject = $config['mailgun']['notify_subject'] ?? 'New Lead from {domain}';
                $subject = str_replace('{domain}', $domain, $subject);

                // Build email body
                $bodyLines = ["New lead submitted on {$domain}", "", "Date: " . date('Y-m-d H:i:s')];
                if ($sourceSite !== '') {
                    $bodyLines[] = "Forwarded from: {$sourceSite}";
                }
                foreach ($fields as $k => $v) {
                    if (in_array($k, ['utm_source', 'utm_medium', 'utm_campaign', 'source_url'])) continue;
                    $bodyLines[] = ucfirst(str_replace('_', ' ', $k)) . ": {$v}";
                }
                if (!empty($lead['source_url'])) {
                    $bodyLines[] = "";
                    $bodyLines[] = "Source URL: " . $lead['source_url'];
                }
                if (!empty($lead['utm']['source'])) {
                    $bodyLines[] = "UTM: " . $lead['utm']['source'] . ' / ' . ($lead['utm']['medium'] ?? '') . ' / ' . ($lead['utm']['campaign'] ?? '');
                }

                $fromEmail = $mgConfig['from_email'] ?? ('noreply@' . $mgDomain);
                $fromName  = $mgConfig['from_name'] ?? 'Luminal CMS';

                $emailResult = mgm_request(
                    "{$mgBase}/{$mgDomain}/messages",
                    $mgApiKey,
                    'POST',
                    [
                        'from'    => "{$fromName} <{$fromEmail}>",
                        'to'      => $notifyTo,
                        'subject' => $subject,
                        'text'    => implode("\n", $bodyLines),
                    ]
                );

                $lead['email_status'] = ($emailResult['ok'] ?? false) ? 'sent' : 'failed';

                // Update lead with email status
                if (!empty($config['store_leads']) || !isset($config['store_leads'])) {
                    $leadsDir  = SITE_ROOT . '/admin/data/AudienceBuilder/leads';
                    $monthFile = $leadsDir . '/' . date('Y-m') . '.json';
                    if (is_file($monthFile)) {
                        $leads = json_decode(file_get_contents($monthFile), true) ?: [];
                        foreach ($leads as &$l) {
                            if (($l['id'] ?? '') === $leadId) {
                                $l['email_status'] = $lead['email_status'];
                                break;
                            }
                        }
                        unset($l);
                        file_put_contents($monthFile, json_encode($leads, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), LOCK_EX);
                    }
                }
            }
        }
    }
}

// ── Telegram notification ──
$tgLib = SITE_ROOT . '/admin/lib/TelegramNotify.php';
if (!$__abGibberish && is_file($tgLib)) {
    require_once $tgLib;
    tg_notify_lead($domain, $fields, $sourceSite);
}

// ── Response ──

$__abStored = !empty($config['store_leads']) || !isset($config['store_leads']);
$__abHooks  = $__abStored ? (glob(SITE_ROOT . '/admin/modules/*/hooks/ab-lead-saved.php') ?: []) : [];
$__abOut    = ['ok' => true, 'lead_id' => $leadId, 'status' => $lead['status']];
if (!$__abHooks) ab_submit_json($__abOut);

// ── after-save hooks. A module may ship hooks/ab-lead-saved.php returning function(array $lead): void
// (GHLConnector pushes the lead to GHL at once). The visitor, or the site relaying to us, gets the answer
// FIRST and the connection is closed; the hooks run afterwards, each wrapped so a failure stays its own. ──
ab_submit_finish($__abOut);
foreach ($__abHooks as $__abHook) {
    try {
        $__fn = (static fn(string $__f) => require $__f)($__abHook);
        if (is_callable($__fn)) $__fn($lead);
    } catch (\Throwable $e) {
        error_log('ab-submit hook ' . basename(dirname($__abHook, 2)) . ': ' . $e->getMessage());
    }
}
exit;

/** Send the JSON answer and close the connection, so work after it never makes the caller wait. */
function ab_submit_finish(array $data): void {
    $body = json_encode($data, JSON_UNESCAPED_SLASHES);
    ignore_user_abort(true);
    @set_time_limit(60);
    http_response_code(200);
    if (function_exists('fastcgi_finish_request')) { echo $body; fastcgi_finish_request(); return; }
    if (function_exists('litespeed_finish_request')) { echo $body; litespeed_finish_request(); return; }
    // mod_php: a known length + Connection: close lets the client finish reading and hang up while we carry on.
    while (ob_get_level() > 0) @ob_end_clean();
    if (function_exists('apache_setenv')) @apache_setenv('no-gzip', '1');
    header('Content-Length: ' . strlen($body));
    header('Connection: close');
    echo $body;
    flush();
}
