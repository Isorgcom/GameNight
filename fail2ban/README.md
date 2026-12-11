# Banning scanners at the proxy

On 2026-11-06 a script on a rented server asked gamenight.poker for 64 guessed
paths (`/signup`, `/contact`, `/newsletter`, `/.env` ...) in two seconds, found
`register.php` from the home page, and five seconds later posted a stranger's
address into it so the site would mail that person. The application side of
that story is in CHANGELOG.md under v1.19.7, v1.19.8 and v1.19.9. This
directory is the edge side: a fail2ban jail that bans such an address before
it gets to the form.

The site runs behind Nginx Proxy Manager, and NPM writes an access log per
proxy host under `/opt/npm/data/logs/`. The filter here reads those logs and
counts answers of 403 and 404; the jail bans an address for a day once it has
drawn 20 of them inside two minutes. On the day of the scan four different
addresses each produced between 43 and 98 misses inside one minute against the
GameNight host alone. No person does that.

The ban lands in Docker's `DOCKER-USER` chain. Traffic to a port that Docker
publishes (NPM's 80 and 443) is forwarded to the container and never passes the
host's INPUT chain, which is where a stock fail2ban ban goes, so a default jail
would report bans that stopped nothing.

## Files

| File | Where it goes on the host |
|---|---|
| `filter.d/npm-scan.conf` | `/etc/fail2ban/filter.d/npm-scan.conf` |
| `jail.d/npm-scan.conf` | `/etc/fail2ban/jail.d/npm-scan.conf` |

`server-prep.sh` installs both on a fresh host. On a host that already runs
fail2ban:

```bash
install -m 0644 fail2ban/filter.d/npm-scan.conf /etc/fail2ban/filter.d/
install -m 0644 fail2ban/jail.d/npm-scan.conf   /etc/fail2ban/jail.d/
```

Then add your own addresses so you can never ban yourself. The jail's
`ignoreip` replaces the `[DEFAULT]` list, so repeat the private ranges:

```bash
cat > /etc/fail2ban/jail.d/npm-scan.local <<'EOF'
[npm-scan]
ignoreip = 127.0.0.1/8 ::1 10.0.0.0/8 172.16.0.0/12 192.168.0.0/16 100.64.0.0/10 203.0.113.7
EOF
fail2ban-client reload
```

## Checking it

```bash
fail2ban-regex /opt/npm/data/logs/proxy-host-5_access.log /etc/fail2ban/filter.d/npm-scan.conf
fail2ban-client status npm-scan
iptables -S f2b-npm-scan
tail -f /var/log/fail2ban.log
```

The first command reports how many lines of the log the filter matched; every
403 and 404 in the file should be one of them. The second lists the banned
addresses. To unban one:

```bash
fail2ban-client set npm-scan unbanip 203.0.113.7
```

## Keeping an address out for good

`npm-scan` bans on its own evidence and lets go after a day. The second jail,
`npm-blacklist`, is for what a person decides: a hosting range that keeps coming
back, the sign-up bot of 2026-11-10 that rotated six addresses in two
providers' ranges and paced each one under every limit. It reads no log; its
filter matches nothing and its `logpath` is `/dev/null`. Addresses go in by
hand, a range or a single address, and `bantime = -1` keeps them out until
someone lifts the ban. fail2ban stores the ban in its database and puts it back
after a restart.

```bash
fail2ban-client set npm-blacklist banip 203.0.113.0/24 198.51.100.7
fail2ban-client status npm-blacklist
fail2ban-client get npm-blacklist banip --with-time
fail2ban-client set npm-blacklist unbanip 203.0.113.0/24
```

The jail's `ignoreip` is the same private list as `npm-scan`'s, but it does
**not** protect you from a slip of the hand. fail2ban 1.0.2 consults `ignoreip`
when a filter finds an address and when saved bans are put back after a
restart, and nowhere else: `banip 172.16.0.0/12` is accepted, and it cuts the
proxy off from every container on the host. (An earlier version of this page
said otherwise.) Look twice at what you type, or ban from the site instead
(next section), which refuses those ranges itself.

Until v1.47.0 the list of what is banned lived only on the host, and
`fail2ban-client status npm-blacklist` was the record. With the helper below
installed and switched to enforce, the site's own list is the record and this
jail is a copy of it.

| File | Where it goes on the host |
|---|---|
| `filter.d/npm-blacklist.conf` | `/etc/fail2ban/filter.d/npm-blacklist.conf` |
| `jail.d/npm-blacklist.conf` | `/etc/fail2ban/jail.d/npm-blacklist.conf` |

## Starting after Docker

Both jails ban into `DOCKER-USER`, and that chain exists only once Docker is
running. On 2026-11-19 the host rebooted, fail2ban came up a minute before
Docker, and every saved ban failed to restore with `Script error`.
`fail2ban-client status npm-blacklist` still listed all eight bans, but
`DOCKER-USER` had no jump to the jail's chain and the chain held no DROP rules,
so the sign-up bot of 2026-11-10 was back within the hour from addresses the
jail said were banned.

`systemd/after-docker.conf` orders fail2ban after Docker. `server-prep.sh`
installs it; on a host that already runs fail2ban:

```bash
install -D -m 0644 fail2ban/systemd/after-docker.conf /etc/systemd/system/fail2ban.service.d/after-docker.conf
systemctl daemon-reload
```

| File | Where it goes on the host |
|---|---|
| `systemd/after-docker.conf` | `/etc/systemd/system/fail2ban.service.d/after-docker.conf` |

If the bans were already lost, a jail restart puts them back from fail2ban's
database. Check the chain, not the status line:

```bash
fail2ban-client reload --restart npm-blacklist
iptables -S DOCKER-USER        # must show -j f2b-npm-blacklist
iptables -S f2b-npm-blacklist  # one DROP per ban
```

## The site's ban list

Since v1.47.0 an admin bans an address or a range on the site, under
**Site Settings → Banned Addresses**. The application refuses those addresses
itself, on every page and endpoint, with no help from this directory (see
SECURITY.md, "Banned addresses"). What this directory adds is the firewall: a
small script, run as root, that copies the site's list into `npm-blacklist`, so
a banned address is dropped before it reaches the proxy, for every site on the
host and for plain files the application never sees.

The application runs in a container and cannot talk to fail2ban, so the two
meet at two files in the app's `db/` directory:

| File | Written by | Read by |
|---|---|---|
| `db/ip_bans.txt` | the app, on every change to the list | the helper |
| `db/ip_bans.status` | the helper, on every run | the app, for the admin page |

| File here | Where it goes on the host |
|---|---|
| `sync-bans.sh` | `/usr/local/sbin/gamenight-sync-bans` |
| `systemd/gamenight-bans.service` | `/etc/systemd/system/gamenight-bans.service` |
| `systemd/gamenight-bans.path` | `/etc/systemd/system/gamenight-bans.path`, with `@DB_DIR@` filled in |
| `systemd/gamenight-bans.timer` | `/etc/systemd/system/gamenight-bans.timer` |

`server-prep.sh` installs all four on a fresh host. On a host that already runs
fail2ban, from the app's directory:

```bash
HERE=$(pwd)
install -m 0755 fail2ban/sync-bans.sh /usr/local/sbin/gamenight-sync-bans
install -d -m 0700 /var/lib/gamenight-bans "$HERE/.ip-bans-stage"
printf 'GN_DB_DIR=%s/db\nGN_JAIL=npm-blacklist\nGN_MODE=observe\n' "$HERE" > /etc/default/gamenight-bans
install -m 0644 fail2ban/systemd/gamenight-bans.service fail2ban/systemd/gamenight-bans.timer /etc/systemd/system/
sed "s|@DB_DIR@|$HERE/db|" fail2ban/systemd/gamenight-bans.path > /etc/systemd/system/gamenight-bans.path
systemctl daemon-reload
systemctl enable --now gamenight-bans.path gamenight-bans.timer
```

The path unit starts the helper within a couple of seconds of a change to the
list; the timer runs it every ten minutes regardless, which catches a ban
lifted in fail2ban by hand and keeps the report on the admin page fresh (the
page calls the firewall "not reporting" after 30 minutes of silence).

### Observe first, then enforce

The helper is installed in **observe** mode: it reads both lists, reports the
difference to the admin page, and changes nothing. That is the safe way to
bring a host that already has bans in `npm-blacklist` under the site's list,
because once it enforces, **the site's list is the record**: a ban in the jail
that the list does not hold is lifted.

1. Open **Banned Addresses** on the site. Under "In the firewall, not on this
   list" it shows the jail's entries. Press **Copy into the form**, add a note,
   and ban them. If the page refuses one (a range wider than /16, say), stop
   and decide what to do with it before going on.
2. The line at the top of the page should now say the firewall already matches
   the list. `gamenight-sync-bans --dry-run` (with the settings loaded, below)
   should print `nothing to change`.
3. Set `GN_MODE=enforce` in `/etc/default/gamenight-bans`, then
   `systemctl start gamenight-bans`. `iptables -S f2b-npm-blacklist` must hold
   the same DROP rules as before.
4. Ban and lift a test address (`192.0.2.1`) on the page and watch it enter and
   leave `fail2ban-client status npm-blacklist`.

To run the helper by hand with the service's settings:

```bash
set -a; . /etc/default/gamenight-bans; set +a
gamenight-sync-bans --dry-run     # what would change; touches nothing
gamenight-sync-bans               # one run, as the service does it
journalctl -u gamenight-bans -n 20
cat "$GN_DB_DIR/ip_bans.status"
```

### What the helper will not do

The list is written by the web server, and a web application is the part of a
host most likely to be broken into, so the helper trusts nothing in it:

- It copies the file once into a directory only root can reach and reads only
  the copy. A symbolic link or a pipe left in the file's place changes nothing.
- Every line must be a plain IPv4 range from /16 to /32 with no host bits set.
  It must not touch loopback, the private networks (Docker's bridges are in
  172.16/12), link-local, Tailscale's 100.64/10, or anything in
  `/etc/gamenight-bans.allow`. The header, the count in the last line, the
  number of entries (500) and the number of addresses covered in all (32 x /16)
  are checked too. **One failure and nothing is changed**; the admin page shows
  which line, never its text.
- A run that would lift more than five bans, and more than half of what it
  manages, is **held**: that is what an emptied list or a restored database
  looks like. The admin page says so. If it is meant, run
  `gamenight-sync-bans --force` by hand.
- It only lifts what it could have banned. An IPv6 entry or a range wider than
  /16 that you put in the jail by hand is counted, reported, and left alone.
  (The site refuses IPv6 bans itself; the firewall side of IPv6 is not built.)
- It writes its status into the web server's directory by building the file in
  a root-only directory and renaming it into place, so a link planted there is
  replaced, not followed.

`/etc/gamenight-bans.allow` is yours: one address or range per line, `#` for
comments. Put your own addresses in it, and any service this server must keep
reaching (a mail relay with fixed addresses, for instance). A list that touches
one of them is refused whole.

### A firewall ban cuts both ways

The rule that drops a banned address sits in `DOCKER-USER`, ahead of the rule
that lets replies through. So the ban is not only "they cannot reach us": the
containers on this host cannot get an answer from that address either. Ban a
range that holds your mail relay, your SMS provider or a certificate authority
and mail, texts or renewals to it fail. Ban hosting ranges that bots rent, not
ranges that services you depend on live in. The site's own refusal (without
this helper) has no such side effect.

### Getting out of trouble

```bash
sed -i 's/^GN_MODE=.*/GN_MODE=observe/' /etc/default/gamenight-bans   # stop the helper changing anything
fail2ban-client set npm-blacklist unbanip 203.0.113.0/24               # lift one ban from the firewall now
systemctl stop gamenight-bans.path gamenight-bans.timer                # stop it running at all
```

If a ban on the site itself has locked an admin out, that is the application's
list, not the firewall's: add `define('IP_BANS_DISABLED', true);` to
`config/config.php`, sign in, fix the list, and take the line out again.

## What it does not cover

- The proxy's fallback host (requests that name no configured host, typically
  a scanner at the bare IP) writes `fallback_http_access.log` in a different
  format and is not read.
- A scanner that paces itself under 20 misses per two minutes, or one that
  asks for pages that exist.
- SSH. The host's `sshd` jail is separate, and SSH to gamenight.poker is over
  Tailscale only. A ban in `DOCKER-USER` touches only traffic to and from
  containers, so nothing on the Banned Addresses page can cut SSH off.
- IPv6 at the firewall. The site refuses a banned IPv6 address itself; the
  helper copies IPv4 only.
