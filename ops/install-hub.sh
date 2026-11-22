#!/usr/bin/env bash
# Installs Laravel/Filament and a local rootless deployment target on this host.
set -Eeuo pipefail
umask 077
[[ $EUID -eq 0 ]] || { echo 'Root vereist.' >&2; exit 1; }
SOURCE=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd)
. "$SOURCE/ops/https-check.sh"
bash "$SOURCE/ops/layout.sh"
. /etc/os-release
[[ -f "$SOURCE/ops/platform.sh" ]] || { echo 'Platformbestand ontbreekt.' >&2; exit 1; }
. "$SOURCE/ops/platform.sh"
olympra_platform "$ID" "$VERSION_ID" "$VERSION_CODENAME" || { echo 'Niet-ondersteunde Linux-versie.' >&2; exit 1; }
FQDN=$(hostname -f)
# New installs use restricted; existing installs retain their profile until explicitly switched.
network_profile=${OLYMPRA_NETWORK_PROFILE:-}
if [[ -z $network_profile && -f /etc/olympra/network-profile ]]; then network_profile=$(cat /etc/olympra/network-profile); fi
if [[ -z $network_profile ]]; then
  if [[ -f /var/lib/olympra-installer/complete ]]; then network_profile=legacy; else network_profile=restricted; fi
fi
[[ $network_profile == restricted || $network_profile == legacy ]] || { echo 'Ongeldig netwerkprofiel.' >&2; exit 1; }
if [[ -f /etc/olympra/network-profile ]] && [[ $(cat /etc/olympra/network-profile) == restricted && $network_profile != restricted ]]; then
  echo 'Geen automatische terugkeer naar externe beheerpoorten.' >&2; exit 1
fi
OLYMPRA_HTTPS_PORT=8444
KUMA_LISTEN=8445
KUMA_VHOST='*:8445'
if [[ $network_profile == restricted ]]; then
  bash "$SOURCE/ops/restrict-management.sh" "$FQDN"
  OLYMPRA_HTTPS_PORT=443
  KUMA_LISTEN='127.0.0.1:8445'
  KUMA_VHOST='127.0.0.1:8445'
fi
printf '%s\n' "$network_profile" > /etc/olympra/network-profile
CERT="/etc/puppetlabs/puppet/ssl/certs/$FQDN.pem"
KEY="/etc/puppetlabs/puppet/ssl/private_keys/$FQDN.pem"
CA=/etc/puppetlabs/puppet/ssl/certs/ca.pem
[[ -r $CERT && -r $KEY && -r $CA ]] || { echo 'Foreman TLS-bestanden ontbreken; herstel Foreman voordat Olympra wordt gebouwd.' >&2; exit 1; }
install -d -m 755 /opt/olympra /opt/olympra/portal /usr/local/libexec /etc/apt/keyrings
install -d -m 700 /root/olympra-secrets
apt-get install -y openssh-server python3 uidmap dbus-user-session slirp4netns fuse-overlayfs
systemctl enable --now ssh
curl --fail --silent --show-error --location --proto '=https' "https://download.docker.com/linux/$ID/gpg" -o /etc/apt/keyrings/olympra-docker.asc
chmod 644 /etc/apt/keyrings/olympra-docker.asc
printf 'deb [arch=amd64 signed-by=/etc/apt/keyrings/olympra-docker.asc] https://download.docker.com/linux/%s %s stable\n' "$ID" "$VERSION_CODENAME" > /etc/apt/sources.list.d/olympra-docker.list
apt-get update
apt-get install -y docker-ce docker-ce-cli docker-ce-rootless-extras docker-buildx-plugin docker-compose-plugin
if [[ $ID == ubuntu && $VERSION_ID == 24.04 ]]; then
  apt-get install -y apparmor
  if [[ -r /sys/module/apparmor/parameters/enabled ]] && grep -q '^Y' /sys/module/apparmor/parameters/enabled; then
    [[ -r /etc/apparmor.d/rootlesskit ]] || { echo 'AppArmor-profiel voor rootlesskit ontbreekt; controleer het Ubuntu-apparmor-pakket.' >&2; exit 1; }
    apparmor_parser -r /etc/apparmor.d/rootlesskit
  fi
fi
systemctl enable --now docker

id olympra >/dev/null 2>&1 || useradd --system --create-home --home-dir /var/lib/olympra --shell /usr/sbin/nologin olympra
[[ $(getent passwd olympra | cut -d: -f6) == /var/lib/olympra ]] || { echo 'Bestaand olympra-account heeft een andere home; geen automatische overname.' >&2; exit 1; }
# layout.sh permits only the root-owned managed alias to the configured data path.
install -d -m 700 -o olympra -g olympra /var/lib/olympra
runuser -u olympra -- install -d -m 700 /var/lib/olympra/.ssh /var/lib/olympra/opentofu
if [[ ! -f /var/lib/olympra/.ssh/id_ed25519 ]]; then
  runuser -u olympra -- ssh-keygen -q -t ed25519 -N '' -f /var/lib/olympra/.ssh/id_ed25519
fi

# Separate key for privileged Ansible management, never reuse the restricted deployment key.
if [[ ! -f /var/lib/olympra/.ssh/ansible_ed25519 ]]; then
  runuser -u olympra -- ssh-keygen -q -t ed25519 -N '' -f /var/lib/olympra/.ssh/ansible_ed25519
fi
runuser -u olympra -- chmod 600 /var/lib/olympra/.ssh/ansible_ed25519

# Separate rootless engine for user applications. Hub containers never get a Docker socket.
id olympra-apps >/dev/null 2>&1 || useradd --create-home --shell /bin/bash olympra-apps
[[ $(getent passwd olympra-apps | cut -d: -f6) == /home/olympra-apps ]] || { echo 'Bestaand olympra-apps-account heeft een andere home; geen automatische overname.' >&2; exit 1; }
passwd -l olympra-apps >/dev/null
DEPLOY_UID=$(id -u olympra-apps)
loginctl enable-linger olympra-apps
systemctl start "user@${DEPLOY_UID}.service"
user_bus_ready=false
for ((attempt=0; attempt<15; attempt++)); do
  if runuser -u olympra-apps -- env XDG_RUNTIME_DIR="/run/user/$DEPLOY_UID" DBUS_SESSION_BUS_ADDRESS="unix:path=/run/user/$DEPLOY_UID/bus" systemctl --user show-environment >/dev/null 2>&1; then
    user_bus_ready=true
    break
  fi
  sleep 1
done
[[ $user_bus_ready == true ]] || { echo 'De systemd-gebruikersbus voor rootless Docker is niet beschikbaar.' >&2; exit 1; }
if [[ -f /home/olympra-apps/.config/systemd/user/docker.service ]]; then
  runuser -u olympra-apps -- env XDG_RUNTIME_DIR="/run/user/$DEPLOY_UID" DBUS_SESSION_BUS_ADDRESS="unix:path=/run/user/$DEPLOY_UID/bus" systemctl --user enable --now docker
else
  runuser -u olympra-apps -- env XDG_RUNTIME_DIR="/run/user/$DEPLOY_UID" DBUS_SESSION_BUS_ADDRESS="unix:path=/run/user/$DEPLOY_UID/bus" dockerd-rootless-setuptool.sh install --force
fi
runuser -u olympra-apps -- env DOCKER_HOST="unix:///run/user/$DEPLOY_UID/docker.sock" docker info >/dev/null
install -m 755 -o root -g root "$SOURCE/ops/target.py" /usr/local/libexec/olympra-target
runuser -u olympra-apps -- install -d -m 700 /home/olympra-apps/.ssh
hub_public_key=$(runuser -u olympra -- cat /var/lib/olympra/.ssh/id_ed25519.pub)
[[ $hub_public_key =~ ^ssh-ed25519\ [A-Za-z0-9+/=]+(\ [^$'\r\n']*)?$ ]] || { echo 'Olympra-public key ongeldig.' >&2; exit 1; }
printf 'command="/usr/local/libexec/olympra-target",restrict %s\n' "$hub_public_key" | runuser -u olympra-apps -- tee /home/olympra-apps/.ssh/authorized_keys >/dev/null
runuser -u olympra-apps -- chmod 600 /home/olympra-apps/.ssh/authorized_keys
install -m 755 -o root -g root "$SOURCE/ops/update-local-hostkey.py" /usr/local/libexec/olympra-update-local-hostkey
runuser -u olympra -- touch /var/lib/olympra/.ssh/known_hosts
runuser -u olympra -- flock -x /var/lib/olympra/.ssh/known_hosts python3 /usr/local/libexec/olympra-update-local-hostkey /var/lib/olympra/.ssh/known_hosts /etc/ssh/ssh_host_ed25519_key.pub
runuser -u olympra -- chmod 600 /var/lib/olympra/.ssh/known_hosts

# Drop only retired managed package files left behind by unzip-over upgrades.
for retired in app/Jobs/BuildTemplate.php app/Services/CloudTemplateImage.php app/Http/Controllers/TemplateController.php tests/Feature/TemplateBuildTest.php resources/provisioning/ssh-access.py; do
  rm -f -- "$SOURCE/portal/$retired" "/opt/olympra/portal/$retired"
done
# Keep host data outside the replaceable source/build context.
if [[ $(realpath "$SOURCE/portal") != $(realpath /opt/olympra/portal) ]]; then
tar -C "$SOURCE/portal" --exclude='./vendor' --exclude='./node_modules' --exclude='./.env' --exclude='./.env.*' \
  --exclude='./.git' --exclude='./database/*.sqlite*' --exclude='./storage/logs/*' \
  --exclude='./storage/framework/views/*' --exclude='./bootstrap/cache/*.php' -cf - . | tar -C /opt/olympra/portal -xf -
fi
install -m 600 "$SOURCE/portal/compose.yaml" /opt/olympra/compose.yaml
install -d -m 755 /opt/olympra/portal/resources/provisioning
install -d -m 755 /opt/olympra/portal/resources/ansible
cp -a "$SOURCE/ansible/." /opt/olympra/portal/resources/ansible/
install -m 644 "$SOURCE/ops/target.py" /opt/olympra/portal/resources/provisioning/target.py
cd /opt/olympra
if [[ ! -f .env ]]; then
  APP_KEY="base64:$(openssl rand -base64 32)"
  cat > .env <<EOF
APP_NAME=Olympra
APP_ENV=production
APP_DEBUG=false
APP_KEY=$APP_KEY
APP_URL=https://$FQDN:8444
APP_UID=$(id -u olympra)
APP_GID=$(id -g olympra)
LOG_CHANNEL=stderr
DB_CONNECTION=sqlite
DB_DATABASE=/var/lib/olympra/olympra.sqlite
SESSION_DRIVER=database
SESSION_LIFETIME=60
SESSION_ENCRYPT=true
SESSION_SECURE_COOKIE=true
SESSION_SAME_SITE=lax
CACHE_STORE=database
QUEUE_CONNECTION=database
DB_QUEUE_RETRY_AFTER=5700
EOF
  runuser -u olympra -- touch /var/lib/olympra/olympra.sqlite
fi
chmod 600 .env
if grep -q '^DB_QUEUE_RETRY_AFTER=' .env; then
  sed -i 's/^DB_QUEUE_RETRY_AFTER=.*/DB_QUEUE_RETRY_AFTER=5700/' .env
else
  printf '\nDB_QUEUE_RETRY_AFTER=5700\n' >> .env
fi
# Keep the host/IP, but explicitly switch the public port when restricted is selected.
python3 - "$network_profile" /opt/olympra/.env <<'PYNETWORK'
from pathlib import Path
import sys
from urllib.parse import urlsplit, urlunsplit
file=Path(sys.argv[2]); lines=file.read_text().splitlines()
if sys.argv[1] == 'restricted':
    for index,line in enumerate(lines):
        if line.startswith('APP_URL='):
            value=urlsplit(line.partition('=')[2].strip().strip("\"'"))
            if value.scheme != 'https' or not value.hostname or value.username or value.password or value.port not in (None,443,8444) or value.path not in ('','/') or value.query or value.fragment:
                raise SystemExit('Ongeldige APP_URL')
            host='['+value.hostname+']' if ':' in value.hostname else value.hostname
            lines[index]='APP_URL='+urlunsplit(('https',host,'','',''))
lines=[line for line in lines if not line.startswith('OLYMPRA_NETWORK_PROFILE=')]
lines.append('OLYMPRA_NETWORK_PROFILE='+sys.argv[1])
file.write_text('\n'.join(lines)+'\n')
PYNETWORK
# Preserve an explicitly configured IP URL on upgrades as well as FQDN URLs.
PUBLIC_AUTHORITY=$(python3 "$SOURCE/ops/public-origin.py" /opt/olympra/.env)
install -d -m 700 -o 1000 -g 1000 /var/lib/olympra-kuma
if ! docker network inspect olympra-coolify >/dev/null 2>&1; then docker network create olympra-coolify >/dev/null; fi
docker compose config --quiet
docker compose build
# The removed service is no longer in the new Compose file. Retire only its containers.
retired_workers=$(docker ps -aq --filter label=com.docker.compose.project=olympra --filter label=com.docker.compose.service=templates)
if [[ -n $retired_workers ]]; then
  while IFS= read -r retired_worker; do
    docker stop --time 30 "$retired_worker"
    docker rm "$retired_worker"
  done <<< "$retired_workers"
fi
docker compose stop app worker provisioner scheduler
docker compose run --rm --no-deps app php artisan migrate --force
bash "$SOURCE/ops/install-coolify.sh"
if ! grep -Eq '^Wachtwoord: [^[:space:]]+$' /root/olympra-secrets/olympra-breakglass.txt 2>/dev/null; then
  docker compose run --rm --no-deps app php artisan olympra:install --credentials-file=/var/lib/olympra/breakglass.pending --verify-target
  [[ -s /var/lib/olympra/breakglass.pending ]] || { echo 'Noodlogin is niet duurzaam opgeslagen; installatie stopt.' >&2; exit 1; }
  install -m 600 /var/lib/olympra/breakglass.pending /root/olympra-secrets/olympra-breakglass.txt.pending
  cmp -s /var/lib/olympra/breakglass.pending /root/olympra-secrets/olympra-breakglass.txt.pending
  mv -f /root/olympra-secrets/olympra-breakglass.txt.pending /root/olympra-secrets/olympra-breakglass.txt
  rm -f /var/lib/olympra/breakglass.pending
else
  docker compose run --rm --no-deps app php artisan olympra:install --verify-target
  rm -f /var/lib/olympra/breakglass.pending
fi
  docker compose run --rm --no-deps app php artisan olympra:ssh-reconcile
  docker compose up -d --wait --wait-timeout 300

# The restricted profile reuses Apache's global 443 listener.
if [[ $network_profile == legacy ]]; then
  printf 'Listen 8444\n' > /etc/apache2/sites-available/olympra.conf
else
  : > /etc/apache2/sites-available/olympra.conf
  python3 "$SOURCE/ops/apache-listener.py" >> /etc/apache2/sites-available/olympra.conf
fi
cat >> /etc/apache2/sites-available/olympra.conf <<EOF
<VirtualHost *:$OLYMPRA_HTTPS_PORT>
  ServerName $FQDN
  LimitRequestBody 131072
  SSLEngine on
  SSLCertificateFile $CERT
  SSLCertificateKeyFile $KEY
  ProxyPreserveHost On
  ProxyPass / http://127.0.0.1:3100/ connectiontimeout=10 timeout=60
  ProxyPassReverse / http://127.0.0.1:3100/
  RequestHeader set X-Forwarded-Proto https
  RequestHeader set X-Forwarded-Host $PUBLIC_AUTHORITY
  RequestHeader unset X-Forwarded-For
  RequestHeader unset X-Forwarded-Port
  RequestHeader unset X-Forwarded-Prefix
  RequestHeader unset X-Real-IP
  RequestHeader unset Forwarded
  Header always set X-Content-Type-Options nosniff
  Header always set Referrer-Policy same-origin
  Header always set X-Frame-Options SAMEORIGIN
  <Location /api/branding>
    LimitRequestBody 6291456
  </Location>
  <Location /hooks/gitlab/>
    LimitRequestBody 1048576
  </Location>
</VirtualHost>
EOF
a2enmod proxy proxy_http headers ssl
if [[ -L /etc/apache2/conf-enabled/olympra.conf ]]; then
  a2disconf olympra
fi
cat > /etc/apache2/sites-available/olympra-kuma.conf <<EOF
Listen $KUMA_LISTEN
<VirtualHost $KUMA_VHOST>
  ServerName $FQDN
  SSLEngine on
  SSLCertificateFile $CERT
  SSLCertificateKeyFile $KEY
  ProxyPreserveHost On
  ProxyPass / http://127.0.0.1:3301/ upgrade=websocket timeout=120
  ProxyPassReverse / http://127.0.0.1:3301/
  RequestHeader set X-Forwarded-Proto https
</VirtualHost>
EOF
a2ensite olympra olympra-kuma
apache2ctl configtest
includes=$(apache2ctl -t -D DUMP_INCLUDES 2>&1)
if ! grep -Fq '/etc/apache2/sites-enabled/olympra.conf' <<< "$includes"; then
  printf '%s\n' "$includes" >&2
  echo 'Apache leest de Olympra-virtual-host niet in; geen geslaagde installatie gemeld.' >&2
  exit 1
fi
systemctl restart apache2
olympra_https_health "$FQDN" "$CA" "$OLYMPRA_HTTPS_PORT"
printf '\nOlympra: https://%s:%s\nNoodlogin: /root/olympra-secrets/olympra-breakglass.txt\n' "$FQDN" "$OLYMPRA_HTTPS_PORT"
