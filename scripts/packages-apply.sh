#!/usr/bin/env bash
# Sets up the three lifetime packages, moves a package's current customers to
# its current terms, or undoes such a move (D136), on the server, run by the
# packages-apply workflow.
#
# A database backup first, kept with the deploy backups, then the one step.
# Each customer is moved in a transaction of their own; the move prints a
# batch that undoes it. To undo everything, restore the backup this prints.

set -euo pipefail

APP="${DEPLOY_PATH:-/var/www/banij}"
BACKUPS="${DEPLOY_BACKUPS:-$HOME/banij-backups}"
STAMP="$(date +%Y%m%d-%H%M%S)"

env_get() {
    local value
    value="$(grep -E "^$1=" .env | tail -1 | cut -d= -f2- | sed -e 's/^"//' -e 's/"$//')" || true
    printf '%s' "${value:-${2:-}}"
}

cd "$APP"

case "${STEP:-}" in
    lineup) [ -n "${PRO:-}" ] || { echo "Name the package current customers are on. Nothing was changed."; exit 1; } ;;
    terms) [ -n "${PRO:-}" ] || { echo "Name the package whose customers move. Nothing was changed."; exit 1; } ;;
    undo) [ -n "${BATCH:-}" ] || { echo "Give the batch to undo. Nothing was changed."; exit 1; } ;;
    *) echo "Unknown step. Nothing was changed."; exit 1 ;;
esac

printf '\n==> Backing up the database\n'
mkdir -p "$BACKUPS"
DUMP="$BACKUPS/db-packages-$STEP-$STAMP.dump"
PGPASSWORD="$(env_get DB_PASSWORD)" pg_dump -Fc \
    -h "$(env_get DB_HOST 127.0.0.1)" -p "$(env_get DB_PORT 5432)" -U "$(env_get DB_USERNAME)" \
    -f "$DUMP" "$(env_get DB_DATABASE)"
[ -s "$DUMP" ] || { echo "The backup is empty: stopping before anything changes."; exit 1; }
ls -la "$DUMP"

case "$STEP" in
    lineup)
        printf '\n==> Setting up the three packages\n'
        php artisan packages:lineup --pro="$PRO" --apply --remove-others --no-ansi
        ;;
    terms)
        printf '\n==> Moving the current customers\n'
        php artisan packages:apply-terms "$PRO" --apply --no-ansi
        ;;
    undo)
        printf '\n==> Undoing batch %s\n' "$BATCH"
        php artisan packages:apply-terms --undo="$BATCH" --no-ansi
        ;;
esac

printf '\nDONE. Backup from just before: %s\n' "$DUMP"
