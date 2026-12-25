<?php
/**
 * SpamGuard: the one shared, dependency-free guard for every public form.
 *
 * WHAT IT REJECTS
 *   honeypot          a hidden field was filled (the bot fills every text box, hidden ones too)
 *   ua_malformed      the browser name starts with a quotation mark ("Mozilla/5.0 ...): no real browser sends that
 *   name_random       a name made of random letters: one long token, or two capitalised ones ("Fmxqdsk Dskgzvw")
 *   name_random_soft  one short random-letter name AND a dotted Gmail address (neither is enough alone)
 *   message_random    the whole message is one unbroken random-letter token ("aAxkQQzRpLwVbTnM")
 *   email_dot_spam    Gmail dot spam: many one- and two-letter pieces (a.bc.d.ef.g12 at Gmail)
 *   links             a short message that is mostly links, or forum/HTML link code
 *   too_fast          only when the caller passes a minimum fill time (off by default)
 *
 * WHY IT IS CONSERVATIVE: a false positive silently drops a real customer.
 *   - Random letters are measured with a letter-pair table built from real names of many countries, not with vowel counts,
 *     so Krzysztof, Schwartzkopf, Balasubramanian and MacKenzie pass.
 *   - A word with any letter outside A-Z (Szczepański, Nguyễn, 山田太郎) is never judged at all.
 *   - Each rule needs evidence that is PRESENT. A missing browser name, trap or timer never counts against anyone, so
 *     server-to-server relays and older sites keep working.
 *
 * Use:
 *   require_once SITE_ROOT . '/admin/lib/SpamGuard.php';
 *   $why = spamguard_check(['name' => $n, 'email' => $e, 'texts' => [$message], 'fields' => $post, 'ua' => $_SERVER['HTTP_USER_AGENT'] ?? '']);
 *   if ($why !== null) { spamguard_log($why, 'my-endpoint', $n, $e); ...answer exactly as for a success, store and send nothing... }
 * Accounts and anything near a payment use spamguard_signals() instead: the hidden field and the browser name only, no
 * judgement of names. A paying checkout is never checked.
 *
 * spamguard_check_lead(), spamguard_name_is_jibberish() and spamguard_email_is_spam() keep their old signatures.
 *
 * @package LuminalCMS
 */
declare(strict_types=1);

if (!function_exists('spamguard_check_lead')) {

    /** The hidden field our own forms print (spamguard_trap_html). */
    if (!defined('SPAMGUARD_TRAP')) define('SPAMGUARD_TRAP', 'ab_hp');

    /** Tunable thresholds. Letter scores: real full names measured 5.3 at most (2,432 names), random letters about 6.2. */
    function spamguard_thresholds(): array
    {
        return [
            'full_name_score'  => 5.7,  // two or more tokens, 9+ letters in all
            'long_token_len'   => 12,   // a single token this long is judged alone
            'long_token_score' => 6.2,  // ...in plain capitalisation (a long real name typed without its space is about 5.1)
            'long_mixed_score' => 4.6,  // ...when its capitals are scattered too: every random token seen so far
            'short_token_score'=> 5.0,  // a short single name: only together with a dotted Gmail address
            'text_max_links'   => 7,    // more bare links than this with almost no words (a portfolio list of four or five passes)
        ];
    }

    /** Hidden-field names. 'website' is NOT here: it is a real question on some forms (callers that use it as a trap pass it). */
    function spamguard_honeypot_names(): array
    {
        return [SPAMGUARD_TRAP, '_hp', 'hp_field', 'website_url', 'contact_url', 'fax_number'];
    }

    /** The hidden input for a form. Off screen by inline style, skipped by the keyboard, screen readers and autofill. */
    function spamguard_trap_html(): string
    {
        return '<div aria-hidden="true" style="position:absolute!important;left:-9999px!important;top:auto;width:1px;height:1px;overflow:hidden">'
             . '<input type="text" name="' . SPAMGUARD_TRAP . '" value="" tabindex="-1" autocomplete="off" data-lpignore="true" data-1p-ignore></div>';
    }

    /** Upper/lower case changes inside a token (kept for older callers). */
    function spamguard_case_switches(string $token): int
    {
        return (int)preg_match_all('/(?<=[a-z])[A-Z]|(?<=[A-Z])[a-z]/', $token);
    }

    /** Capitals scattered the way no CamelCase name or brand has them: aAxkQQzR yes; GreenFieldMedia, McDonald, IBMWatson no. */
    function spamguard_mixed_case(string $token): bool
    {
        if (spamguard_case_switches($token) < 4) return false;
        $odd = (int)preg_match_all('/[A-Z]{2,}/', $token) + (int)preg_match_all('/(?<![a-z])[a-z](?![a-z])/', $token);
        return $odd >= 2;
    }

    /**
     * How unlike a real word or name the letters are: the mean cost of each letter pair (word start and end included).
     * About 3.7 for real names, 6.2 for random letters. $tokens: A-Z words only.
     */
    function spamguard_letter_score(array $tokens): float
    {
        static $t = null, $v = null;
        if ($t === null) {
            // 27 rows (word start, a..z) of 27 columns (word end, a..z); one base-62 digit each = 5 x -log2(probability)
            $t = 'zKKKMQQNORPMNIOSKdNHLWTQiXY'
            . 'FZRQQXaQVPbRIMCbSlGKKRSWgSa'
            . 'QBUijDvpZGdvIifFuzIXiIndzVz'
            . 'JEsUnHzrALzJQqrExjNZOPpzzXe'
            . 'BEflUDjXWFYjUYcIntKPXOgazXd'
            . 'DPWQLTXVbTeWIQFXUjCGNYUWYVb'
            . 'IEooqGIeoEdrJriGuuFVRJzlzWz'
            . 'AEYqfFqRNKqdPbPIlsLTaHxarXu'
            . 'FBfihDotjEoeWVSGltOaTIsYzUz'
            . 'GJVJPKYQfibRLOCNUhOILbUgbbW'
            . 'L8hgfDytiHnmgeYBlzkXkGplzcz'
            . 'DCimoEnoNGiWSfVFbzOPeKmVnSs'
            . 'FCZbTDcbdEhZIXcIctjTSObowPm'
            . 'I8LZjFmnqEzofRdGOxgUgMogzWs'
            . 'AIePIIdFbJaVgiSMkngNJUhksWc'
            . 'FVQRSWYSUUdUJLDQRlFMNKOSfYd'
            . 'LCmllCjuJHykMkiGMzISSKyjzZz'
            . 'KJniqYqqqIqqiqqVqfiae2Wiqqq'
            . 'FEXUPEeScEiUVUOHbmRNLPdgzSf'
            . '9JgOoIlnKJpRSVaMThiLEPfbzbc'
            . 'EGiZpDjpIEkjUedHozKONPperTY'
            . 'IJPQPMZPbNcQIKGZRjGIJgbadZZ'
            . 'GCpgg9zetAvvWzaJlzXThVnvzbm'
            . 'I8bmaCjjPEvfUgPIjzTQfSznzZr'
            . 'BEbNtFfjWDtleinNMppaFRfbaZp'
            . '6DaWVLkZjOiXRSRMVzROWNgeqji'
            . 'DBYmeDicMElaSZWJlpiXZNgfzQR';
            $v = array_flip(str_split('0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz'));
        }
        $sum = 0; $n = 0;
        foreach ($tokens as $w) {
            $w = strtolower((string)$w); $p = 0;
            for ($i = 0, $l = strlen($w); $i < $l; $i++) {
                $c = ord($w[$i]) - 96;
                if ($c < 1 || $c > 26) continue;
                $sum += $v[$t[$p * 27 + $c]]; $p = $c; $n++;
            }
            if ($p) { $sum += $v[$t[$p * 27]]; $n++; }
        }
        return $n ? $sum / $n / 5 : 0.0;
    }

    /** One unbroken A-Z token that is random letters. */
    function spamguard_token_is_random(string $tok): bool
    {
        $t = spamguard_thresholds();
        if (ctype_alpha($tok)) $tok = (string)preg_replace('/(.)\1{2,}/i', '$1', $tok);   // "Yesssssss" is a person
        if (strlen($tok) < $t['long_token_len'] || strlen($tok) > 200 || !ctype_alpha($tok)) return false;
        $s = spamguard_letter_score([$tok]);
        return $s >= $t['long_token_score'] || ($s >= $t['long_mixed_score'] && spamguard_mixed_case($tok));
    }

    /** Is this name machine-made on its own evidence? A reason code, or null. */
    function spamguard_name_is_jibberish(string $name): ?string
    {
        $t = spamguard_thresholds();
        $words = preg_split('/[\s,]+/', trim($name), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        foreach ($words as $w) if (spamguard_token_is_random($w)) return 'name_random';
        if (count($words) >= 2 && count($words) <= 3) {
            foreach ($words as $w) if (strlen($w) < 4 || !ctype_alpha($w) || ctype_upper($w)) return null;   // initials, accents, hyphens, acronyms: not judged
            if (strlen(implode('', $words)) >= 9 && spamguard_letter_score($words) >= $t['full_name_score']) return 'name_random';
        }
        return null;
    }

    /** A short single random-looking name. Never enough alone ("Wnzk" may be somebody's nickname). */
    function spamguard_name_is_suspect(string $name): bool
    {
        $name = trim($name);
        return strlen($name) >= 5 && ctype_alpha($name) && !ctype_upper($name) && spamguard_letter_score([$name]) >= spamguard_thresholds()['short_token_score'];
    }

    /** A Gmail address cut at its dots: how many dots, how many one- or two-character pieces, mean piece length. Zeros for other providers. */
    function spamguard_gmail_pieces(string $email): array
    {
        $email = strtolower(trim($email)); $at = strrpos($email, '@');
        if ($at === false || !in_array(substr($email, $at + 1), ['gmail.com', 'googlemail.com'], true)) return ['dots' => 0, 'short' => 0, 'avg' => 0.0];
        $p = explode('.', substr($email, 0, $at));
        return ['dots' => count($p) - 1, 'short' => count(array_filter($p, fn($x) => strlen($x) <= 2)), 'avg' => strlen(implode('', $p)) / count($p)];
    }

    /** Gmail ignores dots, so one inbox becomes endless addresses. A long name with a dot between its parts is a person. */
    function spamguard_email_is_spam(string $email): ?string
    {
        $g = spamguard_gmail_pieces($email);
        return $g['dots'] >= 4 && ($g['short'] >= 3 || $g['avg'] < 3.5) ? 'email_dot_spam' : null;
    }

    /** A free-text answer that is machine-made, or only there to carry links. */
    function spamguard_text_is_spam(string $text): ?string
    {
        $text = trim($text);
        if ($text === '') return null;
        if (spamguard_token_is_random($text)) return 'message_random';
        if (preg_match('/\[url[=\]]/i', $text) || preg_match_all('/<a\s[^>]*href/i', $text) >= 2) return 'links';
        $links = (int)preg_match_all('~\bhttps?://|(?<![/\w.])www\.~i', $text);
        if ($links > spamguard_thresholds()['text_max_links']) {
            $words = count(preg_split('/\s+/', $text) ?: []) - $links;
            if ($words < $links * 2) return 'links';   // a CV or a brief with many links has far more words around them
        }
        return null;
    }

    /** A browser name no browser sends: it starts with a quotation mark. An empty one is not judged. */
    function spamguard_ua_is_bot(string $ua): bool
    {
        return $ua !== '' && ($ua[0] === '"' || $ua[0] === "'");
    }

    /**
     * The no-judgement signals only: hidden field, browser name. For account sign-ups.
     * $traps: the hidden-field names this form prints (default: the shared list).
     */
    function spamguard_signals(array $fields, string $ua = '', ?array $traps = null): ?string
    {
        foreach ($traps ?? spamguard_honeypot_names() as $hp) {
            if (isset($fields[$hp]) && (is_array($fields[$hp]) || trim((string)$fields[$hp]) !== '')) return 'honeypot';
        }
        return spamguard_ua_is_bot($ua) ? 'ua_malformed' : null;
    }

    /**
     * The full check. All keys optional: name, email, texts (free-text answers), fields (everything posted), ua,
     * traps (hidden-field names), not_traps (names that are real questions on this form), elapsed_ms + min_ms.
     */
    function spamguard_check(array $in): ?string
    {
        $traps = array_diff($in['traps'] ?? spamguard_honeypot_names(), $in['not_traps'] ?? []);
        if (($r = spamguard_signals((array)($in['fields'] ?? []), (string)($in['ua'] ?? ''), $traps)) !== null) return $r;
        $min = (int)($in['min_ms'] ?? 0); $took = (int)($in['elapsed_ms'] ?? 0);
        if ($min > 0 && $took > 0 && $took < $min) return 'too_fast';

        $name = (string)($in['name'] ?? ''); $email = (string)($in['email'] ?? '');
        if (($r = spamguard_name_is_jibberish($name)) !== null) return $r;
        if (($r = spamguard_email_is_spam($email)) !== null) return $r;
        foreach ((array)($in['texts'] ?? []) as $x) {
            if (is_string($x) && ($r = spamguard_text_is_spam($x)) !== null) return $r;
        }
        $g = spamguard_gmail_pieces($email);
        if ($g['dots'] >= 2 && $g['short'] >= 2 && spamguard_name_is_suspect($name)) return 'name_random_soft';
        return null;
    }

    /** The original entry point: name + email + posted fields. Now also reads $fields['message']. */
    function spamguard_check_lead(string $name, string $email, array $fields = []): ?string
    {
        return spamguard_check(['name' => $name, 'email' => $email, 'fields' => $fields, 'texts' => [$fields['message'] ?? '']]);
    }

    /**
     * Record a reject so a false positive can be found and answered: admin/data/AudienceBuilder/spam_rejected/YYYY-MM.json,
     * a JSON list, newest last, the last 2,000 kept. Never throws, never notifies. Returns the list as written.
     */
    function spamguard_log(string $reason, string $endpoint, string $name = '', string $email = '', array $more = []): array
    {
        try {
            $root = defined('SITE_ROOT') ? SITE_ROOT : dirname(__DIR__, 2);
            $dir = $root . '/admin/data/AudienceBuilder/spam_rejected';
            if (!is_dir($dir)) @mkdir($dir, 0775, true);
            $file = $dir . '/' . date('Y-m') . '.json';
            $lk = @fopen($dir . '/.lock', 'c');
            if (!$lk || !flock($lk, LOCK_EX)) return [];
            $log = is_file($file) ? json_decode((string)@file_get_contents($file), true) : [];
            if (!is_array($log)) { @rename($file, $file . '.unreadable-' . date('YmdHis')); $log = []; }
            $row = [
                'rejected_at' => date('c'),
                'reason'      => $reason,
                'name'        => mb_substr($name, 0, 120),
                'email'       => mb_substr($email, 0, 160),
                'domain'      => preg_replace('/^www\./', '', strtolower((string)($_SERVER['HTTP_HOST'] ?? $_SERVER['SERVER_NAME'] ?? 'unknown'))),
                'ip_hash'     => substr(md5((string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0')), 0, 8),
                'endpoint'    => $endpoint,
            ];
            foreach (['form' => 60, 'source_site' => 120, 'sample' => 160] as $k => $max) {
                if (is_string($more[$k] ?? null) && $more[$k] !== '') $row[$k] = mb_substr($more[$k], 0, $max);
            }
            $log[] = $row;
            $log = array_slice($log, -2000);
            $json = json_encode($log, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
            if ($json !== false) { file_put_contents($file, $json, LOCK_EX); @chmod($file, 0664); }
            flock($lk, LOCK_UN); fclose($lk);
            return $log;
        } catch (\Throwable $e) {
            error_log('SpamGuard log: ' . $e->getMessage());
            return [];
        }
    }
}
