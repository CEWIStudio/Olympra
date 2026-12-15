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
exec 9>/var/lib/olympra-coolify/install.lock
flock -x 9
for directory in ssh applications databases services backups images; do
  install -d -m 700 -o 9999 -g 9999 "/var/lib/olympra-coolify/$directory"
done
state=/var/lib/olympra-coolify
compose_file=/opt/olympra/coolify/compose.yaml
compose=(docker compose --project-name olympra-coolify --file "$compose_file")
candidate=(docker compose --project-name olympra-coolify --file "$SOURCE/ops/coolify-compose.yaml")
# Keep the native UI private unless this hub has an internal HTTPS proxy.
if [[ -f /etc/olympra/coolify-loopback.yaml ]]; then
  compose+=(--file /etc/olympra/coolify-loopback.yaml)
  candidate+=(--file /etc/olympra/coolify-loopback.yaml)
fi
for version in 15 16; do
  data_dir="$state/postgres"
  [[ $version == 15 ]] || data_dir="$state/postgres16"
  if [[ -L $data_dir ]] || { [[ -e $data_dir ]] && [[ ! -d $data_dir ]]; }; then
    echo "Ongeldige Coolify-datamap: $data_dir" >&2; exit 1
  fi
  if [[ -f $data_dir/PG_VERSION ]]; then
    [[ $(cat "$data_dir/PG_VERSION") == "$version" ]] || { echo "Onverwachte PostgreSQL-versie in $data_dir." >&2; exit 1; }
  elif [[ -d $data_dir && -n $(find "$data_dir" -mindepth 1 -maxdepth 1 -print -quit) ]]; then
    echo "Coolify-datamap zonder PG_VERSION: $data_dir" >&2; exit 1
  fi
done
if [[ ( -f $state/postgres/PG_VERSION || -f $state/postgres16/PG_VERSION ) && ! -s $state/source/.env ]]; then
  echo 'Bestaande Coolify-database zonder bijbehorende .env. Herstel eerst de originele configuratie.' >&2; exit 1
fi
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
upgrade_postgres() (
  [[ -r $compose_file ]] || { echo 'Vorig Coolify Compose-bestand ontbreekt; herstel dit vóór migratie.' >&2; exit 1; }
  local image work migration_container initial_state source_container source_path
  image=$("${candidate[@]}" config --format json | python3 -c 'import json, sys; print(json.load(sys.stdin)["services"]["coolify-postgres"]["image"])')
  docker pull "$image"
  work=$(mktemp -d "$state/postgres15-to-16.XXXXXX")
  migration_container="olympra-pg16-${work##*.}"
  initial_state=$("${compose[@]}" ps --status running -q coolify)
  recover_upgrade() {
    local result=$?
    trap - EXIT
    docker rm -f "$migration_container" >/dev/null 2>&1 || true
    if (( result != 0 )); then
      echo "PostgreSQL-migratie afgebroken. Werkbestanden staan in $work." >&2
      if [[ ! -f $state/postgres16/PG_VERSION && -n $initial_state ]]; then
        "${compose[@]}" up -d --wait --wait-timeout 360 coolify || echo 'De vorige Coolify-service kon niet automatisch worden herstart.' >&2
      fi
    fi
    exit "$result"
  }
  trap recover_upgrade EXIT
  "${compose[@]}" stop coolify
  "${compose[@]}" up -d --wait --wait-timeout 120 coolify-postgres
  source_container=$("${compose[@]}" ps -q coolify-postgres)
  source_path=$(docker inspect --format '{{range .Mounts}}{{if eq .Destination "/var/lib/postgresql/data"}}{{.Source}}{{end}}{{end}}' "$source_container")
  [[ $source_path == "$state/postgres" ]] || { echo 'De actieve Coolify-database gebruikt een onverwachte datamap.' >&2; exit 1; }
  "${compose[@]}" exec -T coolify-postgres pg_dump -U coolify -d coolify -Fc > "$work/coolify.dump"
  install -d -m 700 "$work/data"
  docker run --detach --name "$migration_container" --network none --env-file "$state/source/.env" \
    -e POSTGRES_USER=coolify -e POSTGRES_DB=coolify \
    --mount "type=bind,source=$work/data,target=/var/lib/postgresql/data" "$image" >/dev/null
  for (( attempt=0; attempt<60; attempt++ )); do
    if docker exec "$migration_container" pg_isready -h 127.0.0.1 -U coolify -d coolify >/dev/null 2>&1; then break; fi
    sleep 2
  done
  docker exec "$migration_container" pg_isready -h 127.0.0.1 -U coolify -d coolify
  docker exec -i "$migration_container" pg_restore --exit-on-error --single-transaction -U coolify -d coolify < "$work/coolify.dump"
  docker stop "$migration_container" >/dev/null
  docker rm "$migration_container" >/dev/null
  [[ $(cat "$work/data/PG_VERSION") == 16 ]]
  if [[ -d $state/postgres16 ]]; then rmdir -- "$state/postgres16"; fi
  mv -T -- "$work/data" "$state/postgres16"
)
"${candidate[@]}" config --quiet
if [[ -f $state/postgres/PG_VERSION && ! -f $state/postgres16/PG_VERSION ]]; then
  upgrade_postgres
fi
install -m 644 "$SOURCE/ops/coolify-compose.yaml" "$compose_file"
install -m 644 "$SOURCE/ops/coolify-bootstrap.php" /opt/olympra/coolify/bootstrap.php
"${compose[@]}" up -d --wait --wait-timeout 360
# Capture secrets in a private file, never in terminal output or installer logs.
"${compose[@]}" exec -T coolify php < /opt/olympra/coolify/bootstrap.php > /var/lib/olympra/coolify.pending
chown olympra:olympra /var/lib/olympra/coolify.pending
chmod 600 /var/lib/olympra/coolify.pending
cd /opt/olympra
docker compose run --rm --no-deps app php artisan olympra:coolify-configure --token-file=/var/lib/olympra/coolify.pending
rm -f /var/lib/olympra/coolify.pending
