set -Eeuo pipefail
umask 077
exec >> /var/log/olympra-bootstrap.log 2>&1

listen_ip=127.0.0.1
if [[ $1 =~ ^(10\.|172\.(1[6-9]|2[0-9]|3[01])\.|192\.168\.)[0-9.]+$ ]]; then
  listen_ip=$1
fi
deploy_uid=$(id -u olympra-apps)
runuser -u olympra-apps -- env DOCKER_HOST="unix:///run/user/$deploy_uid/docker.sock" bash -s -- "$listen_ip" <<'MARIADB_HOST'
set -Eeuo pipefail
umask 077
state="$HOME/.olympra/mariadb-host"
mkdir -p -m 700 "$state"
chmod 700 "$state"
exec 9>"$state/setup.lock"
flock -x 9

for credential in root-password app-password; do
  if [[ ! -s "$state/$credential" ]]; then
    credential_file=$(mktemp "$state/.credential.XXXXXX")
    python3 -c 'import secrets; print(secrets.token_urlsafe(32))' > "$credential_file"
    chmod 444 "$credential_file"
    mv -f "$credential_file" "$state/$credential"
  fi
done

if docker container inspect olympra-mariadb >/dev/null 2>&1; then
  [[ $(docker inspect --format '{{index .Config.Labels "nl.olympra.profile"}}' olympra-mariadb) == mariadb ]]
  docker start olympra-mariadb >/dev/null
else
  docker run --detach --name olympra-mariadb --restart unless-stopped \
    --label nl.olympra.profile=mariadb \
    --publish "$1:3306:3306" \
    --volume olympra-mariadb-data:/var/lib/mysql \
    --mount "type=bind,src=$state/root-password,dst=/run/olympra/root-password,readonly" \
    --mount "type=bind,src=$state/app-password,dst=/run/olympra/app-password,readonly" \
    --env MARIADB_ROOT_HOST=localhost \
    --env MARIADB_ROOT_PASSWORD_FILE=/run/olympra/root-password \
    --env MARIADB_DATABASE=olympra \
    --env MARIADB_USER=olympra \
    --env MARIADB_PASSWORD_FILE=/run/olympra/app-password \
    mariadb:11.8 >/dev/null
fi

for ((attempt=0; attempt<60; attempt++)); do
  if docker exec olympra-mariadb healthcheck.sh --connect --innodb_initialized >/dev/null 2>&1; then
    printf '%s\n' 'MariaDB is gereed.'
    exit 0
  fi
  sleep 2
done

printf '%s\n' 'MariaDB is niet op tijd beschikbaar.' >&2
exit 1
MARIADB_HOST
