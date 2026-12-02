set -Eeuo pipefail
umask 077
exec >> /var/log/olympra-bootstrap.log 2>&1

deploy_uid=$(id -u olympra-apps)
runuser -u olympra-apps -- env DOCKER_HOST="unix:///run/user/$deploy_uid/docker.sock" bash -s -- "${1:-test}" "${2:-}" "${3:-}" <<'DATABASE_HOST'
set -Eeuo pipefail
umask 077
state="$HOME/.olympra/database-host"
mkdir -p -m 700 "$state"
chmod 700 "$state"
exec 9>"$state/setup.lock"
flock -x 9

for credential in postgres-password pgadmin-password; do
  if [[ ! -s "$state/$credential" ]]; then
    credential_file=$(mktemp "$state/.credential.XXXXXX")
    python3 -c 'import secrets; print(secrets.token_urlsafe(32))' > "$credential_file"
    chmod 444 "$credential_file"
    mv -f "$credential_file" "$state/$credential"
  fi
done

if [[ ! -s "$state/servers.json" ]]; then
  case $1 in
    test) environment=Test ;;
    acceptatie) environment=Acceptatie ;;
    productie) environment=Productie ;;
    all) environment='Alle omgevingen' ;;
    *) exit 1 ;;
  esac
  printf '{"Servers":{"1":{"Name":"PostgreSQL · %s","Group":"%s","Host":"olympra-postgres","Port":5432,"MaintenanceDB":"postgres","Username":"postgres","SSLMode":"prefer"}}}\n' \
    "$environment" "$environment" > "$state/servers.json"
  chmod 444 "$state/servers.json"
fi

if [[ ! -s "$state/database-access.sh" ]]; then
  policy_file=$(mktemp "$state/.database-access.XXXXXX")
  cat > "$policy_file" <<'POLICY'
#!/usr/bin/env bash
set -Eeuo pipefail

psql --username "$POSTGRES_USER" --dbname postgres --set ON_ERROR_STOP=1 <<'SQL'
CREATE ROLE olympra_database_users NOLOGIN;
SQL

policy=$(mktemp "$PGDATA/.pg_hba.XXXXXX")
{
  printf '%s\n' '# DSEHub: databasegebruikers mogen alleen naar een database waarvoor zij lid zijn van de gelijknamige rol.'
  printf '%s\n' 'host samerole +olympra_database_users all scram-sha-256'
  printf '%s\n' 'host all +olympra_database_users all reject'
  cat "$PGDATA/pg_hba.conf"
} > "$policy"
chmod 600 "$policy"
mv "$policy" "$PGDATA/pg_hba.conf"
POLICY
  chmod 555 "$policy_file"
  mv "$policy_file" "$state/database-access.sh"
fi

network=olympra-database-test
docker network inspect "$network" >/dev/null 2>&1 || docker network create "$network" >/dev/null

start_service() {
  local name=$1
  shift
  if docker container inspect "$name" >/dev/null 2>&1; then
    [[ $(docker inspect --format '{{index .Config.Labels "nl.olympra.profile"}}' "$name") == database-test ]] || return 1
    docker start "$name" >/dev/null
  else
    docker run --detach --name "$name" --network "$network" --restart unless-stopped \
      --label nl.olympra.profile=database-test "$@" >/dev/null
  fi
}

start_service olympra-postgres \
  --volume olympra-postgres-data:/var/lib/postgresql \
  --mount "type=bind,src=$state/database-access.sh,dst=/docker-entrypoint-initdb.d/10-dsehub-database-access.sh,readonly" \
  --mount "type=bind,src=$state/postgres-password,dst=/run/olympra/postgres-password,readonly" \
  --env POSTGRES_PASSWORD_FILE=/run/olympra/postgres-password \
  postgres:19.0-trixie

pgadmin_ip=127.0.0.1
if [[ ( $1 == test || $1 == all ) && $2 =~ ^(10\.|172\.(1[6-9]|2[0-9]|3[01])\.|192\.168\.)[0-9.]+$ ]]; then
  pgadmin_ip=$2
fi
pgadmin_image=dpage/pgadmin4:9.19.0
branding_origin=$3
branding_options=(--label "nl.olympra.pgadmin-branding=$branding_origin")
if [[ -n $branding_origin ]]; then
  [[ $branding_origin =~ ^https://[a-zA-Z0-9.-]+(:[0-9]+)?$ ]]
  origin_hash=$(printf '%s' "$branding_origin" | sha256sum)
  template_path="$state/pgadmin-render-page-${origin_hash%% *}.html"
  template=$(mktemp "$state/.pgadmin-template.XXXXXX")
  docker run --rm --network none --entrypoint cat "$pgadmin_image" /pgadmin4/pgadmin/templates/security/render_page.html |
    awk -v origin="$branding_origin" '
      /{% block body %}/ {
        print
        print "{% if page_name == \"login_user\" %}"
        print "<link rel=\"stylesheet\" href=\"" origin "/branding/pgadmin.css\" referrerpolicy=\"no-referrer\">"
        print "{% endif %}"
        next
      }
      { print }
    ' > "$template"
  chmod 444 "$template"
  mv -f "$template" "$template_path"
  policy="default-src 'self' ws: http: data: blob:; script-src 'self' 'nonce-{nonce}'; style-src 'self' 'unsafe-inline' $branding_origin; img-src 'self' data: blob: http: $branding_origin; object-src 'none'; base-uri 'self';"
  branding_options+=(
    --mount "type=bind,src=$template_path,dst=/pgadmin4/pgadmin/templates/security/render_page.html,readonly"
    --env "PGADMIN_CONFIG_CONTENT_SECURITY_POLICY=\"$policy\""
  )
fi

start_pgadmin() {
  start_service olympra-pgadmin \
  "${branding_options[@]}" \
  --publish "$pgadmin_ip:5050:80" \
  --volume olympra-pgadmin-data:/var/lib/pgadmin \
  --mount "type=bind,src=$state/pgadmin-password,dst=/run/olympra/pgadmin-password,readonly" \
  --mount "type=bind,src=$state/servers.json,dst=/pgadmin4/servers.json,readonly" \
  --env PGADMIN_DEFAULT_EMAIL=db-admin@example.com \
  --env PGADMIN_DEFAULT_PASSWORD_FILE=/run/olympra/pgadmin-password \
  --env PGADMIN_DISABLE_POSTFIX=1 \
  "$pgadmin_image"
}

wait_for_services() {
  local attempt
  for ((attempt=0; attempt<30; attempt++)); do
    if docker exec olympra-postgres pg_isready -h 127.0.0.1 -U postgres >/dev/null 2>&1 &&
       [[ $(curl --fail --silent --max-time 2 --output /dev/null --write-out '%{http_code}' "http://$pgadmin_ip:5050/login") == 200 ]]; then
      printf '%s\n' 'PostgreSQL en pgAdmin zijn gereed.'
      return 0
    fi
    sleep 2
  done
  printf '%s\n' 'PostgreSQL of pgAdmin is niet op tijd beschikbaar.' >&2
  return 1
}

if docker container inspect olympra-pgadmin >/dev/null 2>&1; then
  [[ $(docker inspect --format '{{index .Config.Labels "nl.olympra.profile"}}' olympra-pgadmin) == database-test ]]
  bindings=$(docker inspect --format '{{range (index .HostConfig.PortBindings "80/tcp")}}{{println .HostIp .HostPort}}{{end}}' olympra-pgadmin)
  previous_origin=$(docker inspect --format '{{index .Config.Labels "nl.olympra.pgadmin-branding"}}' olympra-pgadmin)
  if [[ $bindings != "$pgadmin_ip 5050" || $previous_origin != "$branding_origin" ]]; then
    was_running=$(docker inspect --format '{{.State.Running}}' olympra-pgadmin)
    if [[ $was_running == true ]]; then
      docker stop olympra-pgadmin >/dev/null
    fi
    docker rename olympra-pgadmin olympra-pgadmin-previous
    if ! start_pgadmin || ! wait_for_services; then
      docker rm -f olympra-pgadmin >/dev/null 2>&1 || true
      docker rename olympra-pgadmin-previous olympra-pgadmin
      if [[ $was_running == true ]]; then
        docker start olympra-pgadmin >/dev/null
      fi
      exit 1
    fi
    docker rm olympra-pgadmin-previous >/dev/null
    exit 0
  fi
fi
start_pgadmin

wait_for_services
DATABASE_HOST
