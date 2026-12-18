#!/usr/bin/env bash
#
# Delete one .env backup that scripts/set-mail-per-second.sh left on the live
# server. Run by the "env-backup-remove" GitHub workflow over SSH:
#
#   bash scripts/remove-env-backup.sh /var/www/banij .env.backup-20261218-162849
#
# Only a name of exactly that shape, in the app's own folder, is accepted.
# Nothing is deleted unless the live .env is there and not empty. Lists the
# backups before and after; never prints what is in them.

set -euo pipefail

APP="$1"
NAME="$2"

if ! printf '%s' "$NAME" | grep -Eq '^\.env\.backup-[0-9]{8}-[0-9]{6}$'; then
    echo "Not a backup name: it must look like .env.backup-20261218-162849"; exit 1
fi

cd "$APP"
[ -s .env ] || { echo "The live .env is missing or empty; nothing deleted."; exit 1; }

echo "Backups before:"; ls -l .env.backup-* 2>/dev/null | awk '{print "  " $NF, $6, $7, $8}' || echo "  none"

[ -f "$NAME" ] || { echo "$NAME is not there; nothing deleted."; exit 1; }
rm -f -- "$NAME"
echo "Deleted $NAME"

echo "Backups after:"; ls -l .env.backup-* 2>/dev/null | awk '{print "  " $NF, $6, $7, $8}' || echo "  none"
