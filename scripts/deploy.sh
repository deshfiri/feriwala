#!/usr/bin/env bash
#
# Update the live Banij to what is on `main`. Run by the "deploy" GitHub
# workflow over SSH (the workflow sends this file, so the version on `main` is
# always the one that runs), or by hand on the server:
#
#   DEPLOY_PATH=/var/www/banij bash scripts/deploy.sh
#
# Order matters, learned on the first live update (2026-12-03):
#   - the saved route list is cleared BEFORE the build, or the build only knows
#     the old pages and fails on every new one;
#   - node_modules is installed afresh, with the build tools, every time.
#
# On any failure the site stays on the maintenance page and the script says how
# to go back. Nothing is rolled back by itself: a person decides.

set -euo pipefail

APP="${DEPLOY_PATH:-/var/www/banij}"
BACKUPS="${DEPLOY_BACKUPS:-$HOME/banij-backups}"
KEEP_BACKUPS="${DEPLOY_KEEP_BACKUPS:-10}"
STAMP="$(date +%Y%m%d-%H%M%S)"

export COMPOSER_ALLOW_SUPERUSER=1
export COMPOSER_NO_INTERACTION=1

as_root() { if [ "$(id -u)" -eq 0 ]; then "$@"; else sudo -n "$@"; fi; }
step() { printf '\n==> %s\n' "$*"; }
# One setting from .env, or the given default when it is not there.
env_get() {
    local value
    value="$(grep -E "^$1=" .env | tail -1 | cut -d= -f2- | sed -e 's/^"//' -e 's/"$//')" || true
    printf '%s' "${value:-${2:-}}"
}

failed() {
    printf '\n!! DEPLOY FAILED at line %s.\n' "$1"
    if [ -z "${DOWN:-}" ]; then
        printf '!! Nothing was changed: the site is running as before.\n'
        return
    fi
    printf '!! The site is still on the maintenance page.\n'
    printf '!! To go back to the version that was running before:\n'
    printf '!!   cd %s && git reset --hard %s && composer install --no-dev --optimize-autoloader\n' "$APP" "${PREVIOUS:-<see previous-release.txt>}"
    printf '!!   rm -rf node_modules && npm ci --include=dev && php artisan optimize:clear && php artisan wayfinder:generate --with-form && npm run build:ssr\n'
    printf '!!   php artisan optimize && php artisan up\n'
    printf '!! Database backup from just before: %s\n' "${DUMP:-none taken}"
}
trap 'failed $LINENO' ERR

cd "$APP"
git config --global --get-all safe.directory | grep -qx "$APP" || git config --global --add safe.directory "$APP"

step "Checking the server"
[ -f .env ] || { echo "No .env in $APP"; exit 1; }
node -v
php -v | head -1
# npm rewrites this file on some servers; the copy on main is the one that counts.
git checkout -- package-lock.json 2>/dev/null || true
if [ -n "$(git status --porcelain --untracked-files=no)" ]; then
    echo "Files were changed by hand on the server; not overwriting them:"
    git status --short --untracked-files=no
    echo "Nothing was changed: the site is running as before. Ask before discarding those edits."
    exit 1
fi
PREVIOUS="$(git rev-parse HEAD)"

step "Maintenance page on"
php artisan down --retry=60
DOWN=1

step "Backing up the database"
mkdir -p "$BACKUPS"
DUMP="$BACKUPS/db-$STAMP.dump"
PGPASSWORD="$(env_get DB_PASSWORD)" pg_dump -Fc \
    -h "$(env_get DB_HOST 127.0.0.1)" -p "$(env_get DB_PORT 5432)" -U "$(env_get DB_USERNAME)" \
    -f "$DUMP" "$(env_get DB_DATABASE)"
[ -s "$DUMP" ] || { echo "The backup is empty: stopping before anything changes."; exit 1; }
echo "$PREVIOUS" > "$BACKUPS/previous-release.txt"
ls -1t "$BACKUPS"/db-*.dump | tail -n +"$((KEEP_BACKUPS + 1))" | xargs -r rm -f
ls -la "$DUMP"

step "Getting the code from main"
git fetch origin main
git merge --ff-only origin/main
echo "Was $(git rev-parse --short "$PREVIOUS"), now $(git rev-parse --short HEAD)"

step "PHP packages"
composer install --no-dev --optimize-autoloader

step "Screens (fresh route list, fresh node_modules, build)"
php artisan optimize:clear
php artisan wayfinder:generate --with-form
rm -rf node_modules
npm ci --include=dev --no-audit --no-fund
npm run build:ssr

step "Database changes"
php artisan migrate --force
php artisan db:seed --class=SafeSeeder --force

step "Caches and background work"
php artisan optimize
php artisan queue:restart

# What the background work runs on, said in the log: without a worker for a
# queue its jobs wait for ever, and without the scheduler nothing is retried.
WORKERS="$(ps -eo args 2>/dev/null | grep '[q]ueue:work' | sort -u || true)"
if [ -z "$WORKERS" ]; then
    echo "WARNING: no queue worker is running. Payments, SMS, store webhooks and store updates wait until one does."
else
    echo "Queue workers:"; printf '  %s\n' "$WORKERS" | sort -u
    for QUEUE in payments webhooks sms; do
        printf '%s' "$WORKERS" | grep -Eq -- "--queue[= ][^ ]*${QUEUE}" \
            || echo "WARNING: no worker listens to the ${QUEUE} queue. Start workers with --queue=payments,webhooks,sms,tracking,default."
    done
fi
if as_root grep -rqs 'schedule:run' /etc/crontab /etc/cron.d /var/spool/cron 2>/dev/null; then
    echo "The scheduler runs from cron."
else
    echo "WARNING: no cron entry runs 'php artisan schedule:run' (or it could not be read). Retries and store updates need it every minute."
fi
SSR="$(as_root supervisorctl status 2>/dev/null | awk '/ssr/ {print $1; exit}' || true)"
if [ -n "$SSR" ]; then as_root supervisorctl restart "$SSR"; else echo "No SSR program in Supervisor: pages render in the browser."; fi
FPM="$(systemctl list-units --type=service --no-legend 2>/dev/null | grep -o 'php[0-9.]*-fpm' | head -1 || true)"
if [ -n "$FPM" ]; then as_root systemctl reload "$FPM"; fi
as_root chown -R www-data:www-data storage bootstrap/cache

step "Maintenance page off"
php artisan up

step "Checking the site answers"
URL="$(env_get APP_URL)"
if curl -fsS --max-time 20 "$URL/up" >/dev/null; then echo "$URL/up answers."; else echo "WARNING: $URL/up did not answer. Open the site and check."; fi

trap - ERR
printf '\nDEPLOY OK: %s (%s)\n' "$(git rev-parse --short HEAD)" "$(git log -1 --format=%s)"
