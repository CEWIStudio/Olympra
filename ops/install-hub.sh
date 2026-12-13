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
legacy_transition=no
if [[ $network_profile == restricted ]]; then
  if [[ -f /var/lib/olympra-installer/complete ]] && [[ $(cat /etc/olympra/network-profile 2>/dev/null || true) != restricted ]]; then
    legacy_transition=yes
  fi
  OLYMPRA_HTTPS_PORT=443
  KUMA_LISTEN='127.0.0.1:8445'
  KUMA_VHOST='127.0.0.1:8445'
fi
CERT="/etc/puppetlabs/puppet/ssl/certs/$FQDN.pem"
KEY="/etc/puppetlabs/puppet/ssl/private_keys/$FQDN.pem"
CA=/etc/puppetlabs/puppet/ssl/certs/ca.pem
[[ -r $CERT && -r $KEY && -r $CA ]] || { echo 'Foreman TLS-bestanden ontbreken; herstel Foreman voordat Olympra wordt gebouwd.' >&2; exit 1; }
install -d -m 755 /opt/olympra /opt/olympra/portal /usr/local/libexec /etc/apt/keyrings
install -d -m 700 /root/olympra-secrets
apt-get -o DPkg::Lock::Timeout=300 install -y openssh-server python3 ansible-core uidmap dbus-user-session slirp4netns fuse-overlayfs
systemctl enable --now ssh
curl --fail --silent --show-error --location --proto '=https' "https://download.docker.com/linux/$ID/gpg" -o /etc/apt/keyrings/olympra-docker.asc
chmod 644 /etc/apt/keyrings/olympra-docker.asc
printf 'deb [arch=amd64 signed-by=/etc/apt/keyrings/olympra-docker.asc] https://download.docker.com/linux/%s %s stable\n' "$ID" "$VERSION_CODENAME" > /etc/apt/sources.list.d/olympra-docker.list
apt-get update
apt-get -o DPkg::Lock::Timeout=300 install -y docker-ce docker-ce-cli docker-ce-rootless-extras docker-buildx-plugin docker-compose-plugin
if [[ $ID == ubuntu && $VERSION_ID == 24.04 ]]; then
  apt-get -o DPkg::Lock::Timeout=300 install -y apparmor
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

# Maintain the legacy rootless engine when available. The hub uses system Docker for its services.
id olympra-apps >/dev/null 2>&1 || useradd --create-home --shell /bin/bash olympra-apps
[[ $(getent passwd olympra-apps | cut -d: -f6) == /home/olympra-apps ]] || { echo 'Bestaand olympra-apps-account heeft een andere home; geen automatische overname.' >&2; exit 1; }
passwd -l olympra-apps >/dev/null
DEPLOY_UID=$(id -u olympra-apps)
prepare_rootless_docker() {
  loginctl enable-linger olympra-apps || return 1
  systemctl start "user@${DEPLOY_UID}.service" || return 1
  local attempt
  for ((attempt=0; attempt<15; attempt++)); do
    if runuser -u olympra-apps -- env XDG_RUNTIME_DIR="/run/user/$DEPLOY_UID" DBUS_SESSION_BUS_ADDRESS="unix:path=/run/user/$DEPLOY_UID/bus" systemctl --user show-environment >/dev/null 2>&1; then
      break
    fi
    sleep 1
  done
  (( attempt < 15 )) || return 1
  if [[ -f /home/olympra-apps/.config/systemd/user/docker.service ]]; then
    runuser -u olympra-apps -- env XDG_RUNTIME_DIR="/run/user/$DEPLOY_UID" DBUS_SESSION_BUS_ADDRESS="unix:path=/run/user/$DEPLOY_UID/bus" systemctl --user enable --now docker || return 1
  else
    runuser -u olympra-apps -- env XDG_RUNTIME_DIR="/run/user/$DEPLOY_UID" DBUS_SESSION_BUS_ADDRESS="unix:path=/run/user/$DEPLOY_UID/bus" dockerd-rootless-setuptool.sh install --force || return 1
  fi
  runuser -u olympra-apps -- env DOCKER_HOST="unix:///run/user/$DEPLOY_UID/docker.sock" docker info >/dev/null
}
prepare_rootless_docker || echo 'Rootless Docker is niet beschikbaar. De hub en systeem-Docker-inventaris worden wel bijgewerkt.' >&2
install -m 755 -o root -g root "$SOURCE/ops/target.py" /usr/local/libexec/olympra-target
install -m 755 -o root -g root "$SOURCE/ops/hub-docker-inventory.py" /usr/local/libexec/olympra-hub-docker-inventory
cat >/etc/systemd/system/olympra-docker-inventory.service <<'UNIT'
[Unit]
Description=Olympra system Docker inventory
After=docker.service

[Service]
Type=oneshot
Group=olympra-apps
RuntimeDirectory=olympra-docker-inventory
RuntimeDirectoryMode=0750
RuntimeDirectoryPreserve=yes
ExecStart=/usr/local/libexec/olympra-hub-docker-inventory
NoNewPrivileges=yes
ProtectSystem=strict
ProtectHome=read-only
UNIT
cat >/etc/systemd/system/olympra-docker-inventory.timer <<'UNIT'
[Unit]
Description=Sample Olympra system Docker inventory every minute

[Timer]
OnBootSec=30s
OnUnitActiveSec=60s
AccuracySec=5s

[Install]
WantedBy=timers.target
UNIT
systemctl daemon-reload
systemctl enable --now olympra-docker-inventory.timer
systemctl start olympra-docker-inventory.service || echo 'Systeem-Docker-inventaris nog niet beschikbaar; de timer probeert het opnieuw.' >&2
runuser -u olympra-apps -- install -d -m 700 /home/olympra-apps/.ssh
hub_public_key=$(runuser -u olympra -- cat /var/lib/olympra/.ssh/id_ed25519.pub)
[[ $hub_public_key =~ ^ssh-ed25519\ [A-Za-z0-9+/=]+(\ [^$'\r\n']*)?$ ]] || { echo 'Olympra-public key ongeldig.' >&2; exit 1; }
printf 'command="/usr/local/libexec/olympra-target",restrict %s\n' "$hub_public_key" | runuser -u olympra-apps -- tee /home/olympra-apps/.ssh/authorized_keys >/dev/null
runuser -u olympra-apps -- chmod 600 /home/olympra-apps/.ssh/authorized_keys
install -m 755 -o root -g root "$SOURCE/ops/update-local-hostkey.py" /usr/local/libexec/olympra-update-local-hostkey
runuser -u olympra -- touch /var/lib/olympra/.ssh/known_hosts
runuser -u olympra -- flock -x /var/lib/olympra/.ssh/known_hosts python3 /usr/local/libexec/olympra-update-local-hostkey /var/lib/olympra/.ssh/known_hosts /etc/ssh/ssh_host_ed25519_key.pub
runuser -u olympra -- chmod 600 /var/lib/olympra/.ssh/known_hosts

# Stage only verified files; stale source or unchecked files cannot enter the image.
stage=$(mktemp -d /opt/olympra/.build-stage.XXXXXX)
previous_containers=()
portal_cutover=idle
ingress_cutover=idle
source "$SOURCE/ops/install-motd.sh"
if ! install_olympra_motd < "$SOURCE/ops/olympra-motd.sh"; then
  echo 'De Olympra-welkomsttekst kon niet volledig worden geïnstalleerd.' >&2
fi
ingress_configs=(sites-available/olympra.conf sites-available/olympra-kuma.conf sites-enabled/olympra.conf sites-enabled/olympra-kuma.conf conf-enabled/olympra.conf)
recover_install() {
  local result=$?
  local entry
  trap - EXIT
  if (( result != 0 )); then
    if [[ -f "$stage/previous-env" ]]; then
      cp -a -- "$stage/previous-env" /opt/olympra/.env || echo 'Kon de vorige portalinstellingen niet herstellen.' >&2
    fi
    if [[ $ingress_cutover == changing ]]; then
      for entry in "${ingress_configs[@]}"; do
        rm -f -- "/etc/apache2/$entry" || true
        if [[ -e "$stage/apache/$entry" || -L "$stage/apache/$entry" ]]; then
          cp -a -- "$stage/apache/$entry" "/etc/apache2/$entry" || true
        fi
      done
      if [[ $legacy_transition == yes ]]; then
        bash "$SOURCE/ops/restrict-management.sh" "$FQDN" keep-legacy-portal >&2 || echo 'Kon toegang via de vorige portalpoort niet herstellen.' >&2
      fi
      systemctl restart apache2 >&2 || echo 'Kon de vorige Apache-configuratie niet starten.' >&2
    fi
    if [[ $portal_cutover == stopped ]] && (( ${#previous_containers[@]} > 0 )); then
      docker start "${previous_containers[@]}" >&2 || echo 'Oude services konden niet worden gestart. Controleer de back-up en migratiestatus.' >&2
    elif [[ $portal_cutover == replacing || ( $portal_cutover == ready && $legacy_transition == yes ) ]]; then
      docker compose up -d --wait --wait-timeout 60 >&2 || echo 'Nieuwe services zijn niet gezond. Controleer de logs en back-up.' >&2
    fi
    if [[ -d "$stage/previous-portal" ]]; then
      echo "Vorige bronnen bewaard in $stage/previous-portal." >&2
      exit "$result"
    fi
  fi
  rm -rf -- "$stage"
  exit "$result"
}
trap recover_install EXIT
mkdir "$stage/package"
sed -nE 's/^[0-9a-f]{64}  ((portal|ansible)\/.*)$/\1/p' "$SOURCE/MANIFEST.sha256" \
  | tar -C "$SOURCE" --verbatim-files-from -cf - -T - | tar -C "$stage/package" -xf -
chmod -R a+rX "$stage/package/portal" "$stage/package/ansible"
central_pg_ca=/etc/olympra/central-postgres-ca.crt
if [[ -f "$central_pg_ca" && ! -L "$central_pg_ca" ]]; then
  openssl x509 -in "$central_pg_ca" -noout >/dev/null
  install -m 644 "$central_pg_ca" "$stage/package/portal/certificates/central-postgres-ca.crt"
fi
sha256sum "$SOURCE/MANIFEST.sha256" | cut -c1-16 > "$stage/package/portal/BUILD_ID"
chmod 644 "$stage/package/portal/BUILD_ID"
install -m 600 "$stage/package/portal/compose.yaml" /opt/olympra/compose.yaml
install -d -m 755 "$stage/package/portal/resources/provisioning"
mv "$stage/package/ansible" "$stage/package/portal/resources/ansible"
install -m 644 "$SOURCE/ops/target.py" "$stage/package/portal/resources/provisioning/target.py"
install -m 644 "$SOURCE/ops/traefik-routing.py" "$stage/package/portal/resources/provisioning/traefik-routing.py"
install -m 644 "$SOURCE/ops/install-motd.sh" "$SOURCE/ops/olympra-motd.sh" "$stage/package/portal/resources/provisioning/"
mv /opt/olympra/portal "$stage/previous-portal"
mv "$stage/package/portal" /opt/olympra/portal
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
if [[ $legacy_transition == yes ]]; then
  cp -a -- .env "$stage/previous-env"
fi
if grep -q '^DB_QUEUE_RETRY_AFTER=' .env; then
  sed -i 's/^DB_QUEUE_RETRY_AFTER=.*/DB_QUEUE_RETRY_AFTER=5700/' .env
else
  printf '\nDB_QUEUE_RETRY_AFTER=5700\n' >> .env
fi
# Keep the host/IP, but explicitly switch the public port when restricted is selected.
hub_ssh_ipv4=$(getent ahostsv4 "$FQDN" | awk '{print $1}' | sort -u | grep -Fxf <(ip -4 -o addr show scope global | awk '{split($4,a,"/"); print a[1]}'))
hub_ssh_ipv4=${hub_ssh_ipv4%%$'\n'*}
python3 - "$network_profile" /opt/olympra/.env "$hub_ssh_ipv4" <<'PYNETWORK'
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
lines=[line for line in lines if not line.startswith(('OLYMPRA_NETWORK_PROFILE=', 'OLYMPRA_HUB_SSH_IPV4='))]
lines.append('OLYMPRA_NETWORK_PROFILE='+sys.argv[1])
lines.append('OLYMPRA_HUB_SSH_IPV4='+sys.argv[3])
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
running_ids=$(docker compose ps --status running -q app worker provisioner scheduler)
if [[ -n $running_ids ]]; then
  mapfile -t previous_containers <<< "$running_ids"
fi
portal_cutover=stopped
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
portal_cutover=replacing
docker compose up -d --wait --wait-timeout 300
portal_cutover=ready
systemctl start olympra-docker-inventory.service || echo 'Systeem-Docker-inventaris nog niet beschikbaar; de timer probeert het opnieuw.' >&2

# Only the app container can access its private SSH-key tmpfs.
cat >/etc/systemd/system/olympra-ssh-keys-prune.service <<'UNIT'
[Unit]
Description=Clean up temporary Olympra SSH keys
After=docker.service

[Service]
Type=oneshot
WorkingDirectory=/opt/olympra
ExecStart=/usr/bin/docker compose exec -T app php artisan olympra:ssh-keys-prune
UNIT
cat >/etc/systemd/system/olympra-ssh-keys-prune.timer <<'UNIT'
[Unit]
Description=Schedule cleanup of temporary Olympra SSH keys

[Timer]
OnActiveSec=1min
OnUnitInactiveSec=15min

[Install]
WantedBy=timers.target
UNIT
systemctl daemon-reload
systemctl enable --now olympra-ssh-keys-prune.timer

# Run the existing personal account policy locally without giving the app container host SSH or sudo.
install -d -o root -g root -m 0700 /opt/olympra/hub-access /opt/olympra/hub-access/tasks
install -o root -g root -m 0600 "$SOURCE/ansible/managed-access.yml" /opt/olympra/hub-access/
install -o root -g root -m 0600 "$SOURCE/ansible/tasks/personal-user.yml" "$SOURCE/ansible/tasks/revoke-user.yml" /opt/olympra/hub-access/tasks/
printf '[managed]\nlocalhost ansible_connection=local ansible_python_interpreter=/usr/bin/python3\n' >/opt/olympra/hub-access/inventory
cat >/etc/systemd/system/olympra-hub-access.service <<'UNIT'
[Unit]
Description=Apply Olympra personal SSH access to the hub
After=docker.service

[Service]
Type=oneshot
WorkingDirectory=/opt/olympra
RuntimeDirectory=olympra-hub-access
RuntimeDirectoryMode=0700
ExecStartPre=/bin/sh -ec '/usr/bin/docker compose exec -T app php artisan olympra:hub-ssh-policy --no-ansi > /run/olympra-hub-access/policy.json'
ExecStart=/usr/bin/ansible-playbook -i /opt/olympra/hub-access/inventory -e @/run/olympra-hub-access/policy.json /opt/olympra/hub-access/managed-access.yml
UNIT
cat >/etc/systemd/system/olympra-hub-access.timer <<'UNIT'
[Unit]
Description=Reconcile Olympra hub SSH access

[Timer]
OnActiveSec=1min
OnUnitInactiveSec=1min

[Install]
WantedBy=timers.target
UNIT
systemctl daemon-reload
systemctl enable --now olympra-hub-access.timer

mkdir -p "$stage/apache"
for entry in "${ingress_configs[@]}"; do
  if [[ -e "/etc/apache2/$entry" || -L "/etc/apache2/$entry" ]]; then
    (cd /etc/apache2 && cp -a --parents -- "$entry" "$stage/apache")
  fi
done
ingress_cutover=changing
if [[ $network_profile == restricted ]]; then
  if [[ $legacy_transition == yes ]]; then
    bash "$SOURCE/ops/restrict-management.sh" "$FQDN" keep-legacy-portal
  else
    bash "$SOURCE/ops/restrict-management.sh" "$FQDN"
  fi
fi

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
  RequestHeader unset X-Olympra-Local
  RequestHeader unset X-Olympra-Proof
  IncludeOptional /etc/olympra/emergency-proxy.conf
  RequestHeader unset X-Olympra-Route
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
if [[ $legacy_transition == yes ]]; then
  bash "$SOURCE/ops/restrict-management.sh" "$FQDN"
  olympra_https_health "$FQDN" "$CA" "$OLYMPRA_HTTPS_PORT"
fi
printf '%s\n' "$network_profile" > /etc/olympra/network-profile
ingress_cutover=idle
printf '\nOlympra: https://%s:%s\nNoodlogin: /root/olympra-secrets/olympra-breakglass.txt\n' "$FQDN" "$OLYMPRA_HTTPS_PORT"
