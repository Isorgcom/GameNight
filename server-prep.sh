#!/bin/bash
set -e

# --- Docker ---
echo "[1/4] Installing Docker..."
apt-get update -qq
apt-get install -y -qq ca-certificates curl gnupg
install -m 0755 -d /etc/apt/keyrings
curl -fsSL https://download.docker.com/linux/ubuntu/gpg | gpg --dearmor -o /etc/apt/keyrings/docker.gpg
chmod a+r /etc/apt/keyrings/docker.gpg
echo "deb [arch=$(dpkg --print-architecture) signed-by=/etc/apt/keyrings/docker.gpg] \
  https://download.docker.com/linux/ubuntu $(. /etc/os-release && echo "$VERSION_CODENAME") stable" \
  > /etc/apt/sources.list.d/docker.list
apt-get update -qq
apt-get install -y -qq docker-ce docker-ce-cli containerd.io docker-compose-plugin
systemctl enable --now docker
echo "Docker $(docker --version) installed."

# --- Portainer ---
echo "[2/4] Starting Portainer..."
docker volume create portainer_data
docker run -d \
  --name portainer \
  --restart=always \
  -p 9000:9000 \
  -p 9443:9443 \
  -v /var/run/docker.sock:/var/run/docker.sock \
  -v portainer_data:/data \
  portainer/portainer-ce:latest
echo "Portainer running on :9000 (HTTP) and :9443 (HTTPS)."

# --- Nginx Proxy Manager ---
echo "[3/4] Starting Nginx Proxy Manager..."
mkdir -p /opt/npm
cat > /opt/npm/docker-compose.yml <<'EOF'
services:
  npm:
    image: jc21/nginx-proxy-manager:latest
    container_name: nginx-proxy-manager
    restart: unless-stopped
    ports:
      - "80:80"
      - "81:81"
      - "443:443"
    volumes:
      - ./data:/data
      - ./letsencrypt:/etc/letsencrypt
EOF
docker compose -f /opt/npm/docker-compose.yml up -d
echo "Nginx Proxy Manager running."

# --- fail2ban: ban path scanners at the proxy (fail2ban/README.md) ---
echo "[4/4] Installing fail2ban with the proxy-scanner jail..."
apt-get install -y -qq fail2ban
HERE=$(cd "$(dirname "$0")" && pwd)
install -m 0644 "$HERE/fail2ban/filter.d/npm-scan.conf" /etc/fail2ban/filter.d/npm-scan.conf
install -m 0644 "$HERE/fail2ban/jail.d/npm-scan.conf"   /etc/fail2ban/jail.d/npm-scan.conf
install -m 0644 "$HERE/fail2ban/filter.d/npm-blacklist.conf" /etc/fail2ban/filter.d/npm-blacklist.conf
install -m 0644 "$HERE/fail2ban/jail.d/npm-blacklist.conf"   /etc/fail2ban/jail.d/npm-blacklist.conf
install -D -m 0644 "$HERE/fail2ban/systemd/after-docker.conf" /etc/systemd/system/fail2ban.service.d/after-docker.conf
# The helper that copies the site's Banned Addresses list into npm-blacklist
# (fail2ban/README.md, "The site's ban list"). It starts in observe mode: it
# reports to the admin page and changes nothing until GN_MODE=enforce is set.
install -m 0755 "$HERE/fail2ban/sync-bans.sh" /usr/local/sbin/gamenight-sync-bans
install -d -m 0700 /var/lib/gamenight-bans "$HERE/.ip-bans-stage"
[ -f /etc/default/gamenight-bans ] || printf 'GN_DB_DIR=%s/db\nGN_JAIL=npm-blacklist\nGN_MODE=observe\n' "$HERE" > /etc/default/gamenight-bans
install -m 0644 "$HERE/fail2ban/systemd/gamenight-bans.service" "$HERE/fail2ban/systemd/gamenight-bans.timer" /etc/systemd/system/
sed "s|@DB_DIR@|$HERE/db|" "$HERE/fail2ban/systemd/gamenight-bans.path" > /etc/systemd/system/gamenight-bans.path
systemctl daemon-reload
systemctl enable --now fail2ban
fail2ban-client reload
systemctl enable --now gamenight-bans.path gamenight-bans.timer
echo "fail2ban jails npm-scan and npm-blacklist running (add your own address: see fail2ban/README.md)."
echo "Banned Addresses helper installed in observe mode (fail2ban/README.md, \"The site's ban list\")."

SERVER_IP=$(curl -4 -sf https://ifconfig.me || hostname -I | awk '{print $1}')
echo ""
echo "Done. Summary:"
echo "  Portainer:           https://${SERVER_IP}:9443"
echo "  Nginx Proxy Manager: http://${SERVER_IP}:81"
echo "  NPM default login:   admin@example.com / changeme"
