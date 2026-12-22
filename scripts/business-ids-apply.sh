#!/usr/bin/env bash
# Replaces every partner's and vendor's ID with a business ID (D101), on the
# server, run by the business-ids-apply workflow.
#
# A database backup first, kept with the deploy backups; the maintenance page
# while it runs, so nobody registers halfway; then the replacement, which is one
# transaction checked before it is kept, and the check. The site comes back up
# whatever happens. To undo it entirely, restore the backup this prints.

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

printf '\n==> Backing up the database\n'
mkdir -p "$BACKUPS"
DUMP="$BACKUPS/db-business-ids-$STAMP.dump"
PGPASSWORD="$(env_get DB_PASSWORD)" pg_dump -Fc \
    -h "$(env_get DB_HOST 127.0.0.1)" -p "$(env_get DB_PORT 5432)" -U "$(env_get DB_USERNAME)" \
    -f "$DUMP" "$(env_get DB_DATABASE)"
[ -s "$DUMP" ] || { echo "The backup is empty: stopping before anything changes."; exit 1; }
ls -la "$DUMP"

printf '\n==> Maintenance page on\n'
php artisan down --retry=30
trap 'printf "\n==> Site back up\n"; php artisan up' EXIT

printf '\n==> Replacing the IDs\n'
php artisan business-ids --apply --no-ansi

printf '\n==> Checking\n'
php artisan business-ids --check --no-ansi

printf '\nDONE. Backup from just before: %s\n' "$DUMP"
