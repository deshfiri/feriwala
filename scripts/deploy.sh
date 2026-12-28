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
# When main's history is rewritten (2026-12-24: authors and messages only, no
# file changed), the commit running here is no longer on main although its
# files are. Move to the commit on main with exactly the same files, which
# changes nothing on disk. Any other commit not on main stops here, before the
# maintenance page.
git fetch origin main
if ! git merge-base --is-ancestor HEAD origin/main; then
    RUNNING_TREE="$(git rev-parse 'HEAD^{tree}')"
    SAME="$(git log --format='%H %T' origin/main | awk -v t="$RUNNING_TREE" '$2 == t && !found { print $1; found = 1 }')"
    if [ -z "$SAME" ]; then
        echo "The code running here ($(git rev-parse --short HEAD)) is not on main."
        echo "Nothing was changed: the site is running as before. Ask before replacing it."
        exit 1
    fi
    echo "main's history was rewritten: $(git rev-parse --short HEAD) is $(git rev-parse --short "$SAME") on main now, with the same files."
    git reset -q --hard "$SAME"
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

# The API documentation, built once here rather than on each visit: the mobile
# API's is open to anyone, and building it takes seconds and a lot of memory.
# A failure only means a document is built on its visit, as before.
php -d memory_limit=1G artisan api-docs:build || echo "WARNING: the API documentation could not be built; each document will be built on its visit."

# Payments, SMS, store webhooks and tracking each go on their own queue, and a
# worker started as a bare `queue:work` reads only `default`. So Supervisor
# keeps one program for those queues, most urgent first, beside whatever
# already serves `default`. Rewritten on every deploy; `update` restarts it
# only when this file changed (`queue:restart` above restarts it either way).
QUEUES="$(env_get PAYMENT_QUEUE payments),$(env_get SMS_QUEUE sms),$(env_get TRACKING_QUEUE tracking)"
# Store webhooks get workers of their own (D85): a slow or unreachable store
# holds a worker for up to ten seconds, and must never hold up a payment. As
# many as WEBSITE_WEBHOOK_WORKERS says, 4 by default.
WEBHOOK_QUEUE="$(env_get WEBSITE_WEBHOOK_QUEUE webhooks)"
WEBHOOK_WORKERS="$(env_get WEBSITE_WEBHOOK_WORKERS 4)"
case "$WEBHOOK_WORKERS" in ''|*[!0-9]*|0|0*) WEBHOOK_WORKERS=4 ;; esac
if as_root supervisorctl version >/dev/null 2>&1 && [ -d /etc/supervisor/conf.d ]; then
    as_root tee /etc/supervisor/conf.d/banij-webhooks.conf >/dev/null <<CONF || echo "WARNING: could not write the Supervisor program for ${WEBHOOK_QUEUE}."
[program:banij-webhooks]
command=$(command -v php) $(pwd)/artisan queue:work redis --queue=${WEBHOOK_QUEUE} --sleep=1 --tries=3 --max-time=3600
directory=$(pwd)
user=www-data
numprocs=${WEBHOOK_WORKERS}
process_name=%(program_name)s_%(process_num)02d
autostart=true
autorestart=true
stopwaitsecs=120
redirect_stderr=true
stdout_logfile=$(pwd)/storage/logs/webhooks-worker.log
stdout_logfile_maxbytes=10MB
stdout_logfile_backups=3
CONF
fi
if as_root supervisorctl version >/dev/null 2>&1 && [ -d /etc/supervisor/conf.d ]; then
    as_root tee /etc/supervisor/conf.d/banij-queues.conf >/dev/null <<CONF || echo "WARNING: could not write the Supervisor program for ${QUEUES}."
[program:banij-queues]
command=$(command -v php) $(pwd)/artisan queue:work redis --queue=${QUEUES} --sleep=1 --tries=3 --max-time=3600
directory=$(pwd)
user=www-data
numprocs=2
process_name=%(program_name)s_%(process_num)02d
autostart=true
autorestart=true
stopwaitsecs=120
redirect_stderr=true
stdout_logfile=$(pwd)/storage/logs/queues-worker.log
stdout_logfile_maxbytes=10MB
stdout_logfile_backups=3
CONF
    as_root supervisorctl reread || echo "WARNING: Supervisor could not read banij-queues.conf."
    as_root supervisorctl update banij-queues || echo "WARNING: Supervisor could not start banij-queues."
    as_root supervisorctl update banij-webhooks || echo "WARNING: Supervisor could not start banij-webhooks."
    as_root supervisorctl start 'banij-queues:*' 'banij-webhooks:*' >/dev/null 2>&1 || true
    as_root supervisorctl status 'banij-queues:*' 'banij-webhooks:*' || true
else
    echo "WARNING: Supervisor is not available, so no worker was started for ${QUEUES}."
fi

# What the background work runs on, said in the log: without a worker for a
# queue its jobs wait for ever, and without the scheduler nothing is retried.
sleep 2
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
if [ -n "$SSR" ]; then
    as_root supervisorctl restart "$SSR"
    # Without it no page fails, they only open more slowly: this line is the only sign (2026-12-26).
    if curl -fsS --retry 10 --retry-delay 1 --retry-connrefused --max-time 15 -o /dev/null http://127.0.0.1:13714/health; then
        echo "The page server answers."
    else
        echo "WARNING: the page server does not answer, so pages are drawn by the browser alone, more slowly. See the log of $SSR."
    fi
else
    echo "No SSR program in Supervisor: pages render in the browser."
fi
FPM="$(systemctl list-units --type=service --no-legend 2>/dev/null | grep -o 'php[0-9.]*-fpm' | head -1 || true)"
if [ -n "$FPM" ]; then as_root systemctl reload "$FPM"; fi
as_root chown -R www-data:www-data storage bootstrap/cache

step "Maintenance page off"
php artisan up

step "Checking the site answers"
URL="$(env_get APP_URL)"
if curl -fsS --max-time 20 "$URL/up" >/dev/null; then echo "$URL/up answers."; else echo "WARNING: $URL/up did not answer. Open the site and check."; fi

trap - ERR

# After the site is back up, and never able to fail the deploy: the release is
# already live by now, and these only report and catch up (D66).
step "Photos and files (compression, Cloudflare R2)"
if php -r 'exit(function_exists("imagecreatefromstring") && function_exists("imagewebp") ? 0 : 1);'; then
    echo "The server can compress photos over 2 MB."
else
    echo "WARNING: PHP's GD extension (with WebP) is missing, so the server cannot compress photos over 2 MB; browsers still do. Install php-gd."
fi
# Files saved before R2 was switched on are moved onto it; anything already on
# R2 is skipped, so this only does work once.
if R2_REPORT="$(timeout 900 php artisan storage:migrate-to-r2 --mode=migrate 2>&1)"; then
    echo "Older files moved to R2 (counts by kind and result):"
    printf '%s\n' "$R2_REPORT" | tail -40
else
    echo "Older files were not moved to R2 this time (R2 switched off, or the move stopped):"
    printf '%s\n' "$R2_REPORT" | tail -10
fi
# The originals of files moved to R2 do not stay behind (2026-12-17): each goes once
# R2 is proved to hold the same bytes. Counts only; the scheduler does this hourly too.
echo "Copies left on this server, after removing those R2 holds too:"
timeout 900 php artisan storage:migrate-to-r2 --mode=clear 2>&1 | tail -15 || true
echo "Where every recorded upload is:"
timeout 120 php artisan storage:migrate-to-r2 --mode=inventory 2>&1 | tail -40 || true

# Whether browsers can send files straight to the bucket (D73); adds the bucket's
# rule for it when Banij's R2 key may, and says what to paste when it may not.
timeout 120 php artisan storage:direct-uploads 2>&1 | tail -30 || true

# Private learning videos from before 16 December 2026 get names nobody can know
# (D73). One already moved is skipped, so this does its work once.
timeout 900 php artisan learning:hide-private-videos 2>&1 | tail -10 || true

printf '\nDEPLOY OK: %s (%s)\n' "$(git rev-parse --short HEAD)" "$(git log -1 --format=%s)"
