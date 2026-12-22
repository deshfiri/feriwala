#!/usr/bin/env bash
# What on the server could keep a GitHub machine from connecting (2026-12-22),
# for the server-reach workflow. READS ONLY, and says only yes or no and how
# many: the repository is public, so its logs show no rule, no address and no
# port. Given addresses (GitHub's machines that failed) are only answered yes or
# no: blocked here or not.
#
#   bash scripts/server-reach-report.sh [address ...]
set -uo pipefail

sudo_() { if [ "$(id -u)" -eq 0 ]; then "$@"; else sudo -n "$@"; fi; }
say() { printf '%-58s %s\n' "$1" "$2"; }
has() { command -v "$1" >/dev/null 2>&1; }
count() { grep -c . || true; }

echo "== Signing in (sshd)"
if SSHD="$(sudo_ sshd -T 2>/dev/null)"; then
    say "Connections waiting to sign in, before some are refused" "$(awk '/^maxstartups /{print $2}' <<<"$SSHD")"
    say "Only certain users or groups may sign in" "$(grep -qE '^(allowusers|allowgroups) ' <<<"$SSHD" && echo yes || echo no)"
    say "Sign-in limited per address (PerSourcePenalties)" "$(grep -qiE '^persourcepenalties (yes|on)' <<<"$SSHD" && echo yes || echo no)"
else
    say "sshd settings" "could not read (needs sudo)"
fi
say "Addresses refused in /etc/hosts.deny" "$( (grep -vE '^\s*(#|$)' /etc/hosts.deny 2>/dev/null || true) | count)"

echo
echo "== Firewalls on this server"
if has ufw; then
    UFW="$(sudo_ ufw status verbose 2>/dev/null)" || UFW=""
    if [ -z "$UFW" ]; then say "ufw" "installed, could not read (needs sudo)"
    else
        say "ufw on" "$(grep -q '^Status: active' <<<"$UFW" && echo yes || echo no)"
        say "ufw refuses what no rule allows" "$(grep -qE '^Default: (deny|reject) \(incoming\)' <<<"$UFW" && echo yes || echo no)"
        say "ufw rules for the SSH port allow only some addresses" "$(grep -E '(^| )22(/tcp)? ' <<<"$UFW" | grep -qvE 'Anywhere' && echo yes || echo no)"
        say "ufw limits SSH connections per address (LIMIT)" "$(grep -E '(^| )22(/tcp)? ' <<<"$UFW" | grep -q LIMIT && echo yes || echo no)"
    fi
else say "ufw" "not installed"; fi

if IPT="$(sudo_ iptables -S 2>/dev/null)"; then
    say "iptables rules that drop or refuse" "$(grep -E -- '-j (DROP|REJECT)' <<<"$IPT" | count)"
    say "iptables rules that drop by an address list (ipset)" "$(grep -E -- '--match-set' <<<"$IPT" | grep -E 'DROP|REJECT' | count)"
else say "iptables" "could not read (needs sudo) or not installed"; fi
if has nft && NFT="$(sudo_ nft list ruleset 2>/dev/null)"; then
    say "nftables rules that drop or refuse" "$(grep -E '\b(drop|reject)\b' <<<"$NFT" | count)"
fi
if has ipset && SETS="$(sudo_ ipset list -n 2>/dev/null)"; then
    say "Address lists (ipset)" "$(count <<<"$SETS")"
    say "Addresses in them, in all" "$(sudo_ ipset list 2>/dev/null | awk '/^Number of entries:/{n+=$4} END{print n+0}')"
fi

if has fail2ban-client && F2B="$(sudo_ fail2ban-client status 2>/dev/null)"; then
    JAILS="$(sed -n 's/.*Jail list:\s*//p' <<<"$F2B" | tr -d ' ' | tr ',' ' ')"
    say "fail2ban on, rule sets (jails)" "yes, $(wc -w <<<"$JAILS" | tr -d ' ')"
    BANNED=0; for j in $JAILS; do n="$(sudo_ fail2ban-client status "$j" | awk -F: '/Currently banned/{gsub(/ /,"",$2); print $2}')"; BANNED=$((BANNED + ${n:-0})); done
    say "Addresses fail2ban is blocking now" "$BANNED"
else say "fail2ban" "not running, or could not read"; fi

if has cscli && CS="$(sudo_ cscli decisions list -o raw 2>/dev/null)"; then
    say "CrowdSec addresses blocked now" "$(tail -n +2 <<<"$CS" | count)"
else say "CrowdSec" "not running, or could not read"; fi

LISTEN_DROPS="$(nstat -az TcpExtListenDrops 2>/dev/null | awk '/TcpExtListenDrops/{print $2}')"
say "Connections dropped because the server was too busy" "${LISTEN_DROPS:-unknown}"

if [ "$#" -gt 0 ]; then
    echo
    echo "== The GitHub machines asked about: blocked on this server?"
    i=0
    for ip in "$@"; do
        i=$((i + 1)); found=()
        [ -n "${IPT:-}" ] && grep -qF -- "$ip" <<<"$IPT" && found+=(iptables)
        [ -n "${NFT:-}" ] && grep -qF -- "$ip" <<<"$NFT" && found+=(nftables)
        if [ -n "${SETS:-}" ]; then for set in $SETS; do sudo_ ipset test "$set" "$ip" >/dev/null 2>&1 && { found+=(ipset); break; }; done; fi
        for j in ${JAILS:-}; do sudo_ fail2ban-client status "$j" 2>/dev/null | grep -qF -- "$ip" && { found+=(fail2ban); break; }; done
        [ -n "${CS:-}" ] && grep -qF -- "$ip" <<<"$CS" && found+=(crowdsec)
        grep -qF -- "${ip%.*}" /etc/hosts.deny 2>/dev/null && found+=(hosts.deny)
        sudo_ grep -qF -- "$ip" /var/log/auth.log 2>/dev/null && seen=yes || seen=no
        say "Machine $i: blocked by" "${found[*]:-nothing here}; reached sign-in before: $seen"
    done
fi

echo
echo "If nothing here blocks them, the block is outside this server: ask the hosting"
echo "company whether its network firewall or DDoS protection drops Amazon (AWS) addresses."
