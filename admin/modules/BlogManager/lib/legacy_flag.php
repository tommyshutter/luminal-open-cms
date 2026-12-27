<?php
/**
 * BlogManager 2.0: when does a migrated post stop being "legacy markup"?  (B3).
 *
 * The migrator sets legacy_markup=true so the post renders with its original Tailwind classes. The editor (TipTap)
 * rewrites the body on save, after which the classes are gone anyway and the flag is meaningless.
 * Rule: the flag is cleared when a save carries a body_html that differs from the stored one. A save that leaves the
 * body alone (title, tags, status, series) keeps the flag, so changing metadata never silently strips the styling.
 *
 * Call from sb_save_post() (or the api save action) after merging the incoming fields over the stored post:
 *     $post = lm_legacy_flag_apply($stored ?? [], $post);
 *
 * Developed for & licensed to Brightborn Group for Luminal CMS by Tim Morgan & Morphient AI
 */
declare(strict_types=1);

function lm_legacy_flag_apply(array $stored, array $post): array
{
    // The flag is server-owned: only the stored record can carry it. A client-sent legacy_markup is ignored.
    if (empty($stored['legacy_markup'])) { unset($post['legacy_markup']); return $post; }
    $bodyChanged = array_key_exists('body_html', $stored) && (string)($post['body_html'] ?? '') !== (string)$stored['body_html'];
    if ($bodyChanged) { unset($post['legacy_markup']); }
    else { $post['legacy_markup'] = true; }
    return $post;
}
