#!/bin/bash
#
# fix-perms.sh — Fix ownership & permissions for a Luminal CMS site
#
# Usage:
#   fix-perms.sh [/path/to/site-root]
#
# If no path given, auto-detects from this script's location.
#
# When run as root:  fixes chown (www-data:www-data) + chmod
# When run as other: skips chown, still fixes chmod
#
# Targets: dirs 0775, files 0664, scripts in admin/scripts/ re-marked +x
#

set -euo pipefail

OWNER="www-data"
GROUP="www-data"
DIR_PERM="0775"
FILE_PERM="0664"

# ── Resolve site root ─────────────────────────────────────────────────

if [ -n "${1:-}" ]; then
    SITE_ROOT="$1"
else
    # Auto-detect: this script lives in {site}/admin/scripts/
    SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"
    SITE_ROOT="$(dirname "$(dirname "$SCRIPT_DIR")")"
fi

if [ ! -d "$SITE_ROOT/admin" ]; then
    echo "ERROR: Not a valid CMS site root: $SITE_ROOT"
    exit 1
fi

DOMAIN=$(basename "$SITE_ROOT")
CHANGED=0

# ── Ownership (root only) ────────────────────────────────────────────

if [ "$(id -u)" -eq 0 ]; then
    BAD_OWNER=$(find "$SITE_ROOT" -not -user "$OWNER" -o -not -group "$GROUP" 2>/dev/null | head -1 || true)
    if [ -n "$BAD_OWNER" ]; then
        chown -R "${OWNER}:${GROUP}" "$SITE_ROOT"
        CHANGED=$((CHANGED + 1))
        echo "[$DOMAIN] chown: fixed ownership to ${OWNER}:${GROUP}"
    else
        echo "[$DOMAIN] chown: ok"
    fi
else
    echo "[$DOMAIN] chown: skipped (not root)"
fi

# ── Directory permissions ────────────────────────────────────────────

BAD_DIRS=$(find "$SITE_ROOT" -type d -not -perm "$DIR_PERM" 2>/dev/null | wc -l)
if [ "$BAD_DIRS" -gt 0 ]; then
    find "$SITE_ROOT" -type d -not -perm "$DIR_PERM" -exec chmod "$DIR_PERM" {} + 2>/dev/null
    CHANGED=$((CHANGED + BAD_DIRS))
    echo "[$DOMAIN] dirs: fixed $BAD_DIRS directories to $DIR_PERM"
else
    echo "[$DOMAIN] dirs: ok"
fi

# ── File permissions ─────────────────────────────────────────────────

BAD_FILES=$(find "$SITE_ROOT" -type f -not -perm "$FILE_PERM" 2>/dev/null | wc -l)
if [ "$BAD_FILES" -gt 0 ]; then
    find "$SITE_ROOT" -type f -not -perm "$FILE_PERM" -exec chmod "$FILE_PERM" {} + 2>/dev/null
    CHANGED=$((CHANGED + BAD_FILES))
    echo "[$DOMAIN] files: fixed $BAD_FILES files to $FILE_PERM"
else
    echo "[$DOMAIN] files: ok"
fi

# ── Re-mark scripts executable ───────────────────────────────────────
#
# Files holding credentials are owner-only.
#
# Content-based rather than a filename list, so a credential file added later
# is covered without anyone remembering to update this script. These files are
# owned by the web user, so 0600 still leaves them readable by the site.

SECRETS_TIGHTENED=0
if [ -d "$SITE_ROOT/admin/data" ]; then
    while IFS= read -r -d '' f; do
        if grep -qE '"(api_key|apikey|bot_token|api_token|access_token|refresh_token|client_secret|secret|password|passwd)"[[:space:]]*:[[:space:]]*"[^"]+"' "$f" 2>/dev/null; then
            chmod 0600 "$f" 2>/dev/null && SECRETS_TIGHTENED=$((SECRETS_TIGHTENED + 1))
        fi
    done < <(find "$SITE_ROOT/admin/data" -type f \( -name '*.json' -o -name '*.conf' \) -size -256k -print0 2>/dev/null)
fi
# Private data files stay owner-only.
# Owned by the web user, so 0600 still leaves them readable by the site.
if [ -d "$SITE_ROOT/admin/data" ]; then
    while IFS= read -r -d '' f; do
        chmod 0600 "$f" 2>/dev/null && SECRETS_TIGHTENED=$((SECRETS_TIGHTENED + 1))
    done < <(find "$SITE_ROOT/admin/data" -type f \( -name '.unseal_key*' -o -name 'ses.json*' -o -name 'users.json*' \
        -o -name 'update-config.json*' -o -name 'emergency_tokens.json*' -o -name 'subscribers.json*' \) -print0 2>/dev/null)
fi
echo "[$DOMAIN] secrets: tightened $SECRETS_TIGHTENED file(s) to 0600"

# admin/data/secrets/ holds credvault.key — the master key that everything else
# is sealed against. It is NOT json, so the content sweep above cannot see it,
# and the blanket 0664 would hand out the one file that decrypts all the rest.
# The hub's 5-minute perms cron already carves this directory out; match it.
if [ -d "$SITE_ROOT/admin/data/secrets" ]; then
    chmod 0700 "$SITE_ROOT/admin/data/secrets" 2>/dev/null
    find "$SITE_ROOT/admin/data/secrets" -type f -exec chmod 0600 {} + 2>/dev/null
    echo "[$DOMAIN] secrets dir: 0700, keys 0600"
fi

# ── Summary ──────────────────────────────────────────────────────────

if [ "$CHANGED" -eq 0 ]; then
    echo "[$DOMAIN] DONE: no changes needed"
else
    echo "[$DOMAIN] DONE: $CHANGED fixes applied"
fi
