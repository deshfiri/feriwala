#!/usr/bin/env bash
# Who and what can get into the server and the app (2026-12-24), for the
# server-security workflow. READS ONLY: nothing is changed, installed or
# restarted. The repository is public, so this prints no name, no address, no
# email and no secret: only yes or no, how many, and the fingerprints of the
# keys that may sign in, so the owner can tell their own keys from any other.
#
#   bash scripts/server-security-report.sh <app folder> [deploy key fingerprint]
set -uo pipefail

APP="${1:-/var/www/banij}"
DEPLOY_FP="${2:-}"

sudo_() { if [ "$(id -u)" -eq 0 ]; then "$@"; else sudo -n "$@"; fi; }
say() { printf '%-64s %s\n' "$1" "$2"; }
has() { command -v "$1" >/dev/null 2>&1; }
count() { grep -c . || true; }
can_sudo() { [ "$(id -u)" -eq 0 ] || sudo -n true 2>/dev/null; }

# Every key in an authorized_keys file, as "type fingerprint" (no comment).
fingerprints() {
    local file="$1" line tmp
    tmp="$(mktemp)"
    while IFS= read -r line || [ -n "$line" ]; do
        case "$line" in '' | '#'*) continue ;; esac
        printf '%s\n' "$line" >"$tmp"
        ssh-keygen -lf "$tmp" 2>/dev/null | awk '{print $NF" "$2}' || echo "(a line that is not a key)"
    done
    rm -f "$tmp"
}

echo "== This report"
say "Reading as the deploy user, with sudo" "$(can_sudo && echo yes || echo 'no (some answers below say so)')"

echo
echo "== Keys that can sign in as the deploy user"
KEYS="$HOME/.ssh/authorized_keys"
if [ -r "$KEYS" ]; then
    FPS="$(fingerprints "$KEYS" <"$KEYS")"
    say "Keys allowed" "$(count <<<"$FPS")"
    while IFS= read -r fp; do
        [ -z "$fp" ] && continue
        if [ -n "$DEPLOY_FP" ] && [ "${fp#* }" = "$DEPLOY_FP" ]; then
            say "  $fp" "GitHub deploy key"
        else
            say "  $fp" "check: is this yours?"
        fi
    done <<<"$FPS"
    say "Keys with a forced command or limits (command=, from=)" "$(grep -cE '^(command|from|restrict|no-)' "$KEYS" || true)"
else
    say "Keys allowed" "none readable"
fi

echo
echo "== Other accounts on the server"
SHELLS="$(getent passwd | awk -F: '$7 !~ /(nologin|false|sync|shutdown|halt)$/')"
say "Accounts that can open a shell" "$(count <<<"$SHELLS")"
say "Accounts with the root id (should be 1)" "$(getent passwd | awk -F: '$3 == 0' | count)"
SUDOERS="$(getent group sudo wheel admin 2>/dev/null | awk -F: '{print $4}' | tr ',' '\n' | grep -v '^$' | sort -u)"
say "Accounts in the sudo, wheel or admin group" "$(count <<<"$SUDOERS")"
if can_sudo; then
    say "Extra sudo rules in /etc/sudoers.d" "$(sudo_ find /etc/sudoers.d -type f ! -name README 2>/dev/null | count)"
    say "Sudo without a password (NOPASSWD) rules" "$(sudo_ grep -rhsE '^[^#].*NOPASSWD' /etc/sudoers /etc/sudoers.d 2>/dev/null | count)"
    others=0
    while IFS=: read -r name _ _ _ _ home _; do
        [ "$home" = "$HOME" ] && continue
        for f in "$home/.ssh/authorized_keys" "$home/.ssh/authorized_keys2"; do
            if sudo_ test -s "$f"; then
                n="$(sudo_ cat "$f" | grep -cvE '^\s*(#|$)' || true)"
                others=$((others + n))
                sudo_ cat "$f" | fingerprints /dev/stdin | while IFS= read -r fp; do
                    say "  another account's key: $fp" "check: is this yours?"
                done
            fi
        done
    done <<<"$(getent passwd)"
    say "Keys that can sign in as any other account (root included)" "$others"
else
    say "Sudo rules and other accounts' keys" "could not read (needs sudo)"
fi

echo
echo "== Signing in (sshd)"
if SSHD="$(sudo_ sshd -T 2>/dev/null)"; then
    say "Password sign-in allowed (should be no)" "$(awk '/^passwordauthentication /{print $2}' <<<"$SSHD")"
    say "Root may sign in (should be no or prohibit-password)" "$(awk '/^permitrootlogin /{print $2}' <<<"$SSHD")"
    say "Extra key files besides authorized_keys" "$(awk '/^authorizedkeysfile /{$1=""; print}' <<<"$SSHD" | wc -w | awk '{print ($1 > 2 ? "yes" : "no")}')"
    say "Keys looked up by a command (AuthorizedKeysCommand)" "$(grep -qE '^authorizedkeyscommand [^n]' <<<"$SSHD" && echo yes || echo no)"
else
    CONF="$(cat /etc/ssh/sshd_config /etc/ssh/sshd_config.d/*.conf 2>/dev/null)"
    say "Password sign-in allowed (should be no)" "$(grep -iE '^\s*PasswordAuthentication' <<<"$CONF" | tail -1 | awk '{print $2}' || echo unknown)"
    say "Root may sign in" "$(grep -iE '^\s*PermitRootLogin' <<<"$CONF" | tail -1 | awk '{print $2}' || echo unknown)"
fi
say "Sign-ins to this server in the last 7 days (any account)" "$( (last -s -7days 2>/dev/null || true) | grep -cvE '^(reboot|wtmp|$)' || true)"
say "Different addresses those came from" "$( (last -i -s -7days 2>/dev/null || true) | grep -vE '^(reboot|wtmp|$)' | awk '{print $3}' | sort -u | count)"

echo
echo "== Jobs that run by themselves"
CRON="$(crontab -l 2>/dev/null | grep -vE '^\s*(#|$)' || true)"
say "The deploy user's cron jobs" "$(count <<<"$CRON")"
while IFS= read -r line; do
    [ -z "$line" ] && continue
    if grep -qE 'artisan (schedule:run|queue:|horizon)' <<<"$line"; then
        say "  a Laravel job" "expected"
    else
        cmd="$(awk '{ for (i = 6; i <= NF; i++) if ($i !~ /^[A-Z_]+=/) { print $i; exit } }' <<<"$line")"
        say "  something else, starting with $(basename -- "${cmd:-?}")" "check: do you know it?"
    fi
done <<<"$CRON"
say "System cron files in /etc/cron.d" "$(find /etc/cron.d -type f ! -name '.placeholder' 2>/dev/null | count)"
find /etc/cron.d -type f ! -name '.placeholder' 2>/dev/null | while read -r f; do say "  /etc/cron.d/$(basename "$f")" ""; done
if can_sudo; then
    say "Other accounts' cron jobs" "$(sudo_ find /var/spool/cron -type f 2>/dev/null | while read -r f; do sudo_ grep -cvE '^\s*(#|$)' "$f" || true; done | awk '{s += $1} END {print s + 0}')"
fi
if has systemctl; then
    say "Timers (systemd)" "$(systemctl list-timers --all --no-legend 2>/dev/null | count)"
    say "Services added by hand in /etc/systemd/system" "$(find /etc/systemd/system -maxdepth 1 -type f -name '*.service' 2>/dev/null | count)"
    find /etc/systemd/system -maxdepth 1 -type f -name '*.service' 2>/dev/null | while read -r f; do say "  $(basename "$f")" ""; done
fi

echo
echo "== Open to the internet"
if has ss; then
    PORTS="$(ss -Htln 2>/dev/null | awk '{print $4}' | grep -vE '^(127\.|\[::1\]|::1)' | sed -E 's/.*:([0-9]+)$/\1/' | sort -nu | tr '\n' ' ')"
    say "Ports listening on every address" "${PORTS:-none}"
fi

echo
echo "== The app ($APP)"
if cd "$APP" 2>/dev/null; then
    say "APP_ENV" "$(grep -E '^APP_ENV=' .env 2>/dev/null | cut -d= -f2 | tr -d '"' || echo unknown)"
    DEBUG="$(grep -E '^APP_DEBUG=' .env 2>/dev/null | cut -d= -f2 | tr -d '"' | tr '[:upper:]' '[:lower:]')"
    say "Debug mode off (should be yes)" "$([ "$DEBUG" = "false" ] && echo yes || echo "NO (APP_DEBUG=${DEBUG:-unset})")"
    say "API docs open to anyone (should be no)" "$(grep -qiE '^API_DOCS_PUBLIC=(true|1)' .env 2>/dev/null && echo YES || echo no)"
    CHANGED="$(git status --porcelain 2>/dev/null | grep -vE ' (storage|bootstrap/cache|public/build|public/storage|node_modules|vendor)/' || true)"
    say "Files changed or added by hand (not from GitHub)" "$(count <<<"$CHANGED")"
    head -40 <<<"$CHANGED" | while IFS= read -r line; do [ -n "$line" ] && say "  $line" ""; done
    say "Code is a commit from GitHub main (as last deployed)" "$(git merge-base --is-ancestor HEAD origin/main 2>/dev/null && echo yes || echo 'no or unknown')"
    PHP_PUBLIC="$(find public storage/app/public -name '*.php' -not -path 'public/index.php' 2>/dev/null)"
    say "PHP files a browser could reach, besides public/index.php" "$(count <<<"$PHP_PUBLIC")"
    while IFS= read -r f; do [ -n "$f" ] && say "  $f" "check: should not be there"; done <<<"$PHP_PUBLIC"

    # Counts only, from the app's own database.
    $(has timeout && echo timeout 60) php artisan tinker --no-ansi --execute '
        use App\Models\User;
        $say = fn (string $what, $value) => printf("%-64s %s\n", $what, $value);
        $super = User::role("super_admin")->get();
        $say("Super Admin logins", $super->count());
        $say("  made in the last 30 days", $super->where("created_at", ">=", now()->subDays(30))->count());
        $say("Staff logins with any platform role", User::query()->whereHas("roles")->count());
        $say("Logins on a test address (@banij.test, @feriwala.test, @example.com)", User::query()->where(fn ($q) => $q->where("email", "like", "%@banij.test")->orWhere("email", "like", "%@feriwala.test")->orWhere("email", "like", "%@example.com"))->count());
        $say("Vendor logins on a test address", App\Domain\Supplier\Models\Supplier::query()->where(fn ($q) => $q->where("email", "like", "%@banij.test")->orWhere("email", "like", "%@feriwala.test")->orWhere("email", "like", "%@example.com"))->count());
        $say("App sign-in tokens still valid", Illuminate\Support\Facades\DB::table("personal_access_tokens")->where(fn ($q) => $q->whereNull("expires_at")->orWhere("expires_at", ">", now()))->count());
    ' 2>/dev/null || say "App accounts" "could not read"
else
    say "App folder" "not found"
fi
