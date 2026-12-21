#!/usr/bin/env bash
# Puts a backup of the database (Admin → Backups, D97) into an EMPTY database.
#
#   scripts/restore-database-backup.sh banij-2026-12-22-210004Z.dump.enc banij_restored
#
# Download the file from the backup bucket in Cloudflare first. Asks for the
# backup password, or takes it from BACKUP_PASSWORD. The server and user come
# from PGHOST, PGPORT, PGUSER and PGPASSWORD, as for every PostgreSQL tool.
#
# Never touches a database that has anything in it: create a new one, look
# through it, and only then point Banij at it. Banij also needs the APP_KEY it
# had when the backup was made, or what it keeps encrypted cannot be read.
set -euo pipefail

FILE="${1:-}"; DATABASE="${2:-}"
if [ -z "$FILE" ] || [ -z "$DATABASE" ]; then sed -n '2,6p' "$0" | cut -c3-; exit 2; fi
[ -s "$FILE" ] || { echo "No such file, or it is empty: $FILE"; exit 1; }

TABLES="$(psql -XAt -d "$DATABASE" -c "select count(*) from information_schema.tables where table_schema not in ('pg_catalog', 'information_schema')")"
[ "$TABLES" = 0 ] || { echo "The database $DATABASE is not empty ($TABLES tables): nothing was changed."; exit 1; }

if [ -z "${BACKUP_PASSWORD:-}" ]; then read -rsp "Backup password: " BACKUP_PASSWORD; echo; fi
export BACKUP_PASSWORD

# The same words as App\Domain\Backup\DatabaseDump locks it with.
unlock() { openssl enc -d -aes-256-cbc -pbkdf2 -iter 600000 -pass env:BACKUP_PASSWORD -in "$FILE"; }

# Read to the end once before anything is written: a wrong password or a file
# cut short must not leave half a database behind.
unlock 2>/dev/null | pg_restore --file=/dev/null 2>/dev/null \
    || { echo "The backup could not be opened: wrong password, or the file is damaged."; exit 1; }

unlock | pg_restore --no-owner --no-privileges --exit-on-error --single-transaction -d "$DATABASE"
echo "Restored into $DATABASE: $(psql -XAt -d "$DATABASE" -c "select count(*) from information_schema.tables where table_schema not in ('pg_catalog', 'information_schema')") tables."
