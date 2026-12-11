#!/bin/bash
# GameNight: copy the site's banned addresses into a fail2ban jail.
#
# The app keeps the list an admin edits on Site Settings > Banned Addresses and
# writes it, IPv4 only, to <db dir>/ip_bans.txt. This script is installed as
# /usr/local/sbin/gamenight-sync-bans and run as root by gamenight-bans.path
# (on every change to that file) and gamenight-bans.timer (every ten minutes).
# It makes the jail hold exactly that list: it lifts what the list no longer
# has and bans what the jail lacks. It then writes <db dir>/ip_bans.status for
# the admin page to show. See fail2ban/README.md, "The site's ban list".
#
# The list is written by the web server, so nothing in it is trusted:
#   - it is copied ONCE into a root-only directory and only the copy is read;
#   - every line must be a plain IPv4 range, /16 to /32, with no host bits set,
#     outside this server's own networks and outside /etc/gamenight-bans.allow;
#   - one bad line, a wrong count, too many entries or too many addresses in
#     all, and NOTHING is changed;
#   - a run that would lift more than five bans and more than half of what it
#     manages is held until someone runs it by hand with --force;
#   - nothing from the list is printed or logged until it has passed every
#     check; a refusal names a line number, never the line.
# fail2ban 1.0.2 does NOT apply a jail's ignoreip to a `banip` given by hand,
# so these checks are all that stands between a bad line and the firewall.
#
# It only ever lifts a ban it could itself have made. An IPv6 entry, or a range
# wider than /16, that someone put in the jail by hand is counted and left.
#
# Settings, from the environment (/etc/default/gamenight-bans):
#   GN_DB_DIR       the app's db directory (required)
#   GN_JAIL         the jail to keep in step                  default npm-blacklist
#   GN_MODE         observe = report only, enforce = change   default observe
#   GN_CHAIN        the chain the jail's action bans into     default DOCKER-USER
#   GN_MAX_ENTRIES  most entries a list may hold              default 500
#   GN_MAX_ADDRS    most addresses a list may cover in all    default 2097152 (32 x /16)
#
# Options:
#   --dry-run   print what would change; change nothing, write no status
#   --force     make a change that would otherwise be held

set -euo pipefail
export LC_ALL=C PATH=/usr/sbin:/usr/bin:/sbin:/bin
umask 077

DB_DIR=${GN_DB_DIR:?GN_DB_DIR is not set (see /etc/default/gamenight-bans)}
DB_DIR=${DB_DIR%/}
JAIL=${GN_JAIL:-npm-blacklist}
MODE=${GN_MODE:-observe}
CHAIN=${GN_CHAIN:-DOCKER-USER}
MAX_ENTRIES=${GN_MAX_ENTRIES:-500}
MAX_ADDRS=${GN_MAX_ADDRS:-2097152}
ALLOW=${GN_ALLOW_FILE:-/etc/gamenight-bans.allow}
# The rest exist so the script can be tried without root or a real jail.
STATE=${GN_STATE_DIR:-/var/lib/gamenight-bans}
STAGE=${GN_STAGE_DIR:-$(dirname "$DB_DIR")/.ip-bans-stage}
LOCK=${GN_LOCK_FILE:-/run/gamenight-bans.lock}
F2B=${GN_F2B_CLIENT:-fail2ban-client}
IPT=${GN_IPTABLES:-iptables}
CHAIN_CHECK=${GN_CHAIN_CHECK:-1}

SRC=$DB_DIR/ip_bans.txt
STATUS=$DB_DIR/ip_bans.status

FORCE=0
DRY=0
for arg in "$@"; do
    case $arg in
        --force)   FORCE=1 ;;
        --dry-run) DRY=1 ;;
        -h|--help) sed -n '2,/^$/p' "$0" | sed 's/^# \{0,1\}//'; exit 0 ;;
        *) echo "gamenight-sync-bans: unknown option $arg (try --help)" >&2; exit 2 ;;
    esac
done

[[ $JAIL =~ ^[A-Za-z0-9_-]{1,40}$ ]]      || { echo "gamenight-sync-bans: GN_JAIL is not a jail name" >&2; exit 2; }
[[ $CHAIN =~ ^[A-Za-z0-9_-]{1,40}$ ]]     || { echo "gamenight-sync-bans: GN_CHAIN is not a chain name" >&2; exit 2; }
[[ $MODE == observe || $MODE == enforce ]] || { echo "gamenight-sync-bans: GN_MODE must be observe or enforce" >&2; exit 2; }
[[ $MAX_ENTRIES =~ ^[0-9]{1,5}$ && $MAX_ADDRS =~ ^[0-9]{1,10}$ ]] || { echo "gamenight-sync-bans: GN_MAX_ENTRIES / GN_MAX_ADDRS must be numbers" >&2; exit 2; }
[ -d "$DB_DIR" ] || { echo "gamenight-sync-bans: $DB_DIR is not a directory" >&2; exit 2; }

# What the status file reports. Filled in as the run goes.
LIST_SHA=
WANT=()            # the list, checked:        a.b.c.d/nn
HAVE=()            # the jail, the part this script manages, in the same form
declare -A ORIG=() # that form -> the token exactly as the jail printed it
OTHER=0            # jail entries left alone (IPv6, wider than /16, anything else)
TO_ADD=0
TO_DEL=0
ADDED=0
REMOVED=0
CHAIN_STATE=skipped

say() { printf 'gamenight-sync-bans: %s\n' "$*"; }

# The status file goes INTO a directory the web server can write. It is built
# in a root-only directory on the same filesystem and moved in with one
# rename(2): a symbolic link planted at the destination is replaced, never
# followed, and the page never reads half a file.
write_status() {
    local tmp=$STAGE/status.new c n=0
    [ -d "$STAGE" ] && [ ! -L "$STAGE" ] && [ -O "$STAGE" ] || return 1
    [ "$(stat -c %d -- "$STAGE")" = "$(stat -c %d -- "$DB_DIR")" ] || return 1
    {
        printf 'v=1\ntime=%s\nmode=%s\nresult=%s\ndetail=%s\nlist_sha256=%s\n' "$(date +%s)" "$MODE" "$1" "$2" "$LIST_SHA"
        printf 'listed=%s\nto_add=%s\nto_remove=%s\nadded=%s\nremoved=%s\nchain=%s\nother=%s\n' \
            "${#WANT[@]}" "$TO_ADD" "$TO_DEL" "$ADDED" "$REMOVED" "$CHAIN_STATE" "$OTHER"
        for c in "${HAVE[@]}"; do
            printf 'jail=%s\n' "$c"
            n=$((n + 1)); (( n < 1000 )) || break
        done
    } > "$tmp" || return 1
    chmod 0644 "$tmp" || return 1
    mv -fT -- "$tmp" "$STATUS"
}

# finish <result> [detail]: report, write the status, stop. The detail is
# fixed words and numbers only. A result the operator must act on exits 1, so
# `systemctl status gamenight-bans` shows it.
finish() {
    local result=$1 detail=${2:-} rc=0
    case $result in invalid|held|nofail2ban|nojail) rc=1 ;; esac
    say "$result${detail:+ ($detail)}: listed ${#WANT[@]}, jail ${#HAVE[@]} (+$OTHER left alone), to add $TO_ADD, to lift $TO_DEL, added $ADDED, lifted $REMOVED, chain $CHAIN_STATE, mode $MODE"
    if (( ! DRY )); then
        write_status "$result" "$detail" || say "could not write $STATUS"
    fi
    exit "$rc"
}

# ── IPv4 arithmetic ──────────────────────────────────────────────────────────
OCT='(25[0-5]|2[0-4][0-9]|1[0-9][0-9]|[1-9]?[0-9])'
RE_ADDR="^($OCT\\.){3}$OCT\$"
RE_LIST="^($OCT\\.){3}$OCT/(1[6-9]|2[0-9]|3[0-2])\$"      # what a list line must be
RE_ANY="^($OCT\\.){3}$OCT(/([0-9]|[12][0-9]|3[0-2]))?\$"  # what the allow file may hold

ip2int() { local IFS=. o; read -r -a o <<< "$1"; REPLY=$(( (o[0] << 24) | (o[1] << 16) | (o[2] << 8) | o[3] )); }
int2ip() { REPLY="$(( ($1 >> 24) & 255 )).$(( ($1 >> 16) & 255 )).$(( ($1 >> 8) & 255 )).$(( $1 & 255 ))"; }
netmask() { REPLY=$(( $1 == 0 ? 0 : (0xFFFFFFFF << (32 - $1)) & 0xFFFFFFFF )); }

# Ranges nothing on the list may touch: this server's own callers (loopback,
# the private networks Docker's bridges live in, link-local, Tailscale's
# 100.64/10, multicast and up) plus whatever the operator lists in the allow
# file. Two ranges overlap when the wider one's prefix matches both.
PNET=() PBITS=()
protect() {  # protect a.b.c.d[/n]
    local addr=${1%%/*} bits=32
    [[ $1 == */* ]] && bits=${1##*/}
    ip2int "$addr"; local ip=$REPLY
    netmask "$bits"
    PNET+=($(( ip & REPLY ))); PBITS+=("$bits")
}
for p in 0.0.0.0/8 10.0.0.0/8 100.64.0.0/10 127.0.0.0/8 169.254.0.0/16 172.16.0.0/12 192.168.0.0/16 224.0.0.0/3; do protect "$p"; done
N_BUILTIN=${#PNET[@]}

touches_protected() {  # <net> <bits>: sets REPLY to what it overlaps, or returns 1
    local i b
    for i in "${!PNET[@]}"; do
        b=$(( $2 < PBITS[i] ? $2 : PBITS[i] ))
        netmask "$b"
        if (( ($1 & REPLY) == (PNET[i] & REPLY) )); then
            if (( i < N_BUILTIN )); then REPLY='a protected range'; else REPLY='the allow file'; fi
            return 0
        fi
    done
    return 1
}

# The jail's own answer: tokens on one line. A single address comes without
# /32; anything this script could not have banned is counted and left.
read_jail() {
    local tok norm
    HAVE=(); ORIG=(); OTHER=0
    set -f
    for tok in $1; do
        if [[ $tok =~ $RE_ADDR ]]; then
            norm=$tok/32
        elif [[ $tok =~ $RE_LIST ]]; then
            ip2int "${tok%%/*}"; local ip=$REPLY
            netmask "${tok##*/}"
            int2ip $(( ip & REPLY ))
            norm=$REPLY/${tok##*/}
        else
            OTHER=$((OTHER + 1))
            continue
        fi
        [[ -n ${ORIG[$norm]:-} ]] && continue
        ORIG[$norm]=$tok
        HAVE+=("$norm")
    done
    set +f
}

compare() {  # fills ADD, DEL, TO_ADD, TO_DEL from WANT and HAVE
    local c
    local -A in_want=() in_jail=()
    for c in "${WANT[@]}"; do in_want[$c]=1; done
    for c in "${HAVE[@]}"; do in_jail[$c]=1; done
    ADD=(); DEL=()
    for c in "${WANT[@]}"; do [[ -n ${in_jail[$c]:-} ]] || ADD+=("$c"); done
    for c in "${HAVE[@]}"; do [[ -n ${in_want[$c]:-} ]] || DEL+=("$c"); done
    TO_ADD=${#ADD[@]}; TO_DEL=${#DEL[@]}
}

# The firewall itself. fail2ban can list a ban its chain does not hold (it
# started before Docker made DOCKER-USER: README, "Starting after Docker"),
# so the jail's word is not taken for it.
check_chain() {
    CHAIN_STATE=skipped
    [ "$CHAIN_CHECK" = 1 ] || return 0
    (( ${#HAVE[@]} > 0 )) || return 0     # the action only makes its chain at the first ban
    local rules drops
    CHAIN_STATE=missing
    rules=$("$IPT" -S "$CHAIN" 2>/dev/null) || return 0
    grep -Eq -- "-j f2b-$JAIL( |\$)" <<< "$rules" || return 0
    rules=$("$IPT" -S "f2b-$JAIL" 2>/dev/null) || return 0
    drops=$(grep -c -- '-j DROP' <<< "$rules" || true)
    (( drops >= ${#HAVE[@]} )) && CHAIN_STATE=ok
    return 0
}

# ── One run at a time ────────────────────────────────────────────────────────
exec 9> "$LOCK"
flock -n 9 || exit 0

install -d -m 0700 -- "$STATE" "$STAGE"

# ── Read the list: once, into a directory only root can reach ────────────────
LIST=$STATE/list.in
: > "$LIST"
if [ -L "$SRC" ]; then finish invalid 'the list is a symbolic link'; fi
if [ ! -e "$SRC" ]; then finish nolist; fi
# head stops a huge file, timeout stops a pipe someone left in its place.
timeout 5 head -c 65537 -- "$SRC" > "$LIST" 2>/dev/null || finish nolist
if (( $(stat -c %s -- "$LIST") > 65536 )); then finish invalid 'the list is too long'; fi
LIST_SHA=$(sha256sum < "$LIST" | cut -d' ' -f1)

# ── The allow file: root's own, but a slip in it must not pass silently ──────
if [ -e "$ALLOW" ]; then
    n=0
    while IFS= read -r line || [ -n "$line" ]; do
        n=$((n + 1))
        line=${line%%#*}
        line=${line//[[:space:]]/}
        [ -n "$line" ] || continue
        [[ $line =~ $RE_ANY ]] || finish invalid "allow file line $n"
        protect "$line"
    done < "$ALLOW"
fi

# ── Check the copy, every line of it ─────────────────────────────────────────
mapfile -t LINES < "$LIST" 2>/dev/null
n=${#LINES[@]}
(( n >= 2 )) || finish invalid 'the list is cut short'
[ "${LINES[0]}" = '# gamenight-ip-bans 1' ] || finish invalid 'the header is wrong'
[[ ${LINES[n-1]} =~ ^#\ end\ (0|[1-9][0-9]{0,3})$ ]] || finish invalid 'the last line is wrong'
(( BASH_REMATCH[1] == n - 2 )) || finish invalid 'the count does not match'
(( n - 2 <= MAX_ENTRIES )) || finish invalid 'too many entries'

declare -A seen=()
total=0
checked=()
for (( i = 1; i < n - 1; i++ )); do
    line=${LINES[i]}
    [[ $line =~ $RE_LIST ]] || finish invalid "line $((i + 1))"
    bits=${line##*/}
    ip2int "${line%%/*}"; ip=$REPLY
    netmask "$bits"
    (( (ip & REPLY) == ip )) || finish invalid "line $((i + 1)) has host bits set"
    if touches_protected "$ip" "$bits"; then finish invalid "line $((i + 1)) overlaps $REPLY"; fi
    [[ -z ${seen[$line]:-} ]] || finish invalid "line $((i + 1)) is a duplicate"
    seen[$line]=1
    total=$(( total + (1 << (32 - bits)) ))
    (( total <= MAX_ADDRS )) || finish invalid 'too many addresses in all'
    checked+=("$line")
done
WANT=("${checked[@]}")

# ── The jail ─────────────────────────────────────────────────────────────────
"$F2B" ping > /dev/null 2>&1 || finish nofail2ban
RAW=$("$F2B" get "$JAIL" banip 2>/dev/null) || finish nojail
read_jail "$RAW"
compare
check_chain

if (( DRY )); then
    for c in "${DEL[@]}"; do say "would lift ${ORIG[$c]}"; done
    for c in "${ADD[@]}"; do say "would ban  ${c%/32}"; done
    (( TO_ADD + TO_DEL > 0 )) || say 'nothing to change'
fi
if [[ $MODE != enforce || $DRY == 1 ]]; then finish observe; fi
if (( TO_ADD + TO_DEL == 0 )); then finish ok; fi

# The list is the record, so an emptied or cut-down list would lift everything.
# That is what a restored or wiped database looks like too: hold a large
# removal until a person says it is meant.
if (( FORCE == 0 && TO_DEL > 5 && TO_DEL * 2 > ${#HAVE[@]} )); then finish held; fi

# Lift first, then ban. A lift names the jail's own token, so it removes that
# one ban and nothing inside it; if it ever removed more, the bans that follow
# put back whatever the list still wants.
for c in "${DEL[@]}"; do
    if "$F2B" set "$JAIL" unbanip "${ORIG[$c]}" > /dev/null 2>&1; then REMOVED=$((REMOVED + 1)); else say "could not lift ${ORIG[$c]}"; fi
done
for c in "${ADD[@]}"; do
    if "$F2B" set "$JAIL" banip "${c%/32}" > /dev/null 2>&1; then ADDED=$((ADDED + 1)); else say "could not ban ${c%/32}"; fi
done

# Believe the jail, not the commands: read it again and report what is left.
RAW=$("$F2B" get "$JAIL" banip 2>/dev/null) || finish nojail
read_jail "$RAW"
compare
check_chain

# A change that landed while this ran woke nobody (the path unit does not
# queue). Look once more, once.
if [ -z "${GN_RERUN:-}" ] && [ "$(timeout 5 head -c 65537 -- "$SRC" 2>/dev/null | sha256sum | cut -d' ' -f1)" != "$LIST_SHA" ]; then
    GN_RERUN=1 exec "$0" "$@"
fi
finish ok
