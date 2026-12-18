#!/usr/bin/env bash
#
# Set MAIL_PER_SECOND in the live .env and make the app use it. Run by the
# "mail-per-second" GitHub workflow over SSH (the workflow sends this file):
#
#   bash scripts/set-mail-per-second.sh /var/www/banij 10
#
# Only that one line changes. .env is backed up first and written in place,
# so its owner and permissions stay as they are. Nothing else in .env is
# printed. Then the saved settings are rebuilt and the workers restarted, as
# a deploy does, so the next email already goes at the new pace.

set -euo pipefail

APP="$1"
RATE="$2"

case "$RATE" in
    ''|*[!0-9]*) echo "The rate must be a whole number."; exit 1 ;;
esac
[ "${#RATE}" -le 3 ] || { echo "The rate must be 0 to 999."; exit 1; }

as_root() { if [ "$(id -u)" -eq 0 ]; then "$@"; else sudo -n "$@"; fi; }

cd "$APP"
[ -f .env ] || { echo "No .env in $APP"; exit 1; }

echo "Before: $(grep -E '^MAIL_PER_SECOND=' .env | tail -1 || echo 'MAIL_PER_SECOND not set (2 by default)')"

BACKUP=".env.backup-$(date +%Y%m%d-%H%M%S)"
cp -p .env "$BACKUP"
echo "Backed up to $BACKUP"

NEW="$(mktemp)"
trap 'rm -f "$NEW"' EXIT
if grep -qE '^MAIL_PER_SECOND=' .env; then
    sed -E "s/^MAIL_PER_SECOND=.*/MAIL_PER_SECOND=${RATE}/" .env > "$NEW"
else
    cat .env > "$NEW"
    [ -z "$(tail -c1 .env)" ] || echo >> "$NEW"
    printf '%s\n' "# Emails a second to one SMTP server, as the provider's plan allows (0 = no pacing)." "MAIL_PER_SECOND=${RATE}" >> "$NEW"
fi
# Every other line must be untouched: same count, apart from the line added.
BEFORE_LINES="$(grep -vcE '^(MAIL_PER_SECOND=|# Emails a second to one SMTP server)' .env || true)"
AFTER_LINES="$(grep -vcE '^(MAIL_PER_SECOND=|# Emails a second to one SMTP server)' "$NEW" || true)"
[ "$BEFORE_LINES" = "$AFTER_LINES" ] || { echo "Other lines would change ($BEFORE_LINES vs $AFTER_LINES); nothing written."; exit 1; }
cat "$NEW" > .env

echo "After:  $(grep -E '^MAIL_PER_SECOND=' .env | tail -1)"

php artisan optimize
php artisan queue:restart
FPM="$(systemctl list-units --type=service --no-legend 2>/dev/null | grep -o 'php[0-9.]*-fpm' | head -1 || true)"
if [ -n "$FPM" ]; then as_root systemctl reload "$FPM" || echo "WARNING: could not reload $FPM; pages pick it up at its next restart."; fi

echo "The app now reads: $(php artisan tinker --no-ansi --execute='echo config("mail.per_second");')"
