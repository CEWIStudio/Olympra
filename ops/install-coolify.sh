#!/usr/bin/env bash
set -Eeuo pipefail
umask 077
[[ $EUID -eq 0 ]] || { echo 'Root vereist.' >&2; exit 1; }
SOURCE=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd)
# Separate Compose project: no public dashboard ports, host socket or root SSH key.
if docker container inspect coolify >/dev/null 2>&1; then
  [[ $(docker inspect -f '{{ index .Config.Labels "com.docker.compose.project" }}' coolify) == olympra-coolify ]] || { echo 'Er bestaat al een andere Coolify-installatie. Geen automatische overname.' >&2; exit 1; }
fi
install -d -m 700 /var/lib/olympra-coolify/source /opt/olympra/coolify
for directory in ssh applications databases services backups images; do
  install -d -m 700 -o 9999 -g 9999 "/var/lib/olympra-coolify/$directory"
done
install -m 644 "$SOURCE/ops/coolify-compose.yaml" /opt/olympra/coolify/compose.yaml
install -m 644 "$SOURCE/ops/coolify-bootstrap.php" /opt/olympra/coolify/bootstrap.php
if [[ ! -s /var/lib/olympra-coolify/source/.env ]]; then
  db_secret=$(openssl rand -hex 32)
  redis_secret=$(openssl rand -hex 32)
  cat > /var/lib/olympra-coolify/source/.env <<EOF
APP_ID=$(openssl rand -hex 16)
APP_ENV=production
APP_DEBUG=false
APP_NAME=Coolify
APP_KEY=base64:$(openssl rand -base64 32)
APP_URL=http://coolify:8080
DB_CONNECTION=pgsql
DB_HOST=coolify-postgres
DB_PORT=5432
DB_DATABASE=coolify
DB_USERNAME=coolify
DB_PASSWORD=$db_secret
POSTGRES_PASSWORD=$db_secret
REDIS_HOST=coolify-redis
REDIS_PASSWORD=$redis_secret
PUSHER_APP_ID=$(openssl rand -hex 16)
PUSHER_APP_KEY=$(openssl rand -hex 16)
PUSHER_APP_SECRET=$(openssl rand -hex 32)
EOF
  chmod 600 /var/lib/olympra-coolify/source/.env
  chown 9999:9999 /var/lib/olympra-coolify/source/.env
fi
if ! docker network inspect olympra-coolify >/dev/null 2>&1; then docker network create olympra-coolify >/dev/null; fi
if [[ ! -s /var/lib/olympra/.ssh/coolify_ed25519 ]]; then
  runuser -u olympra -- ssh-keygen -q -t ed25519 -N '' -f /var/lib/olympra/.ssh/coolify_ed25519
fi
docker compose --project-name olympra-coolify --file /opt/olympra/coolify/compose.yaml config --quiet
docker compose --project-name olympra-coolify --file /opt/olympra/coolify/compose.yaml up -d --wait --wait-timeout 360
# Capture secrets in a private file, never in terminal output or installer logs.
docker compose --project-name olympra-coolify --file /opt/olympra/coolify/compose.yaml exec -T coolify php /opt/olympra-bootstrap.php > /var/lib/olympra/coolify.pending
chown olympra:olympra /var/lib/olympra/coolify.pending
chmod 600 /var/lib/olympra/coolify.pending
cd /opt/olympra
docker compose run --rm --no-deps app php artisan olympra:coolify-configure --token-file=/var/lib/olympra/coolify.pending
rm -f /var/lib/olympra/coolify.pending
