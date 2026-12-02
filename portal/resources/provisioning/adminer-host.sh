set -Eeuo pipefail
umask 077
exec >> /var/log/olympra-bootstrap.log 2>&1

listen_ip=127.0.0.1
if [[ $1 =~ ^(10\.|172\.(1[6-9]|2[0-9]|3[01])\.|192\.168\.)[0-9.]+$ ]]; then
  listen_ip=$1
fi
deploy_uid=$(id -u olympra-apps)
runuser -u olympra-apps -- env DOCKER_HOST="unix:///run/user/$deploy_uid/docker.sock" bash -s -- "$listen_ip" "${2:-}" <<'ADMINER_HOST'
set -Eeuo pipefail
umask 077
state="$HOME/.olympra/mariadb-host"
test -d "$state"
exec 9>"$state/setup.lock"
flock -x 9

database=olympra-mariadb
network=olympra-mariadb-admin
adminer=olympra-adminer
theme=$(mktemp "$state/.adminer-css.XXXXXX")
if [[ -n $2 ]]; then
  [[ $2 =~ ^https://[a-zA-Z0-9.-]+(:[0-9]+)?$ ]]
  printf '@import url("%s/branding/adminer.css");\n' "$2" > "$theme"
fi
cat >> "$theme" <<'OLYMPRA_CSS'
/* Olympra Adminer */
:root {
  color-scheme: dark;
  --olympra-bg: #0d1720;
  --olympra-panel: #14232f;
  --olympra-border: #355063;
  --olympra-text: #edf5fa;
  --olympra-link: #8fdcff;
}
body {
  background: var(--olympra-bg);
  color: var(--olympra-text);
  font: 15px/1.5 system-ui, sans-serif;
}
h1, h2, h3, #lang, #menu, #breadcrumb, .tabs, fieldset, th, thead td {
  background: var(--olympra-panel);
  color: var(--olympra-text);
  border-color: var(--olympra-border);
}
td, th, hr { border-color: var(--olympra-border); }
.odd td, tr:hover td, tr:hover th { background-color: #1a2e3d; }
a, a:visited { color: var(--olympra-accent, var(--olympra-link)); }
input, select, textarea, button {
  background-color: var(--olympra-bg);
  color: var(--olympra-text);
  border: 1px solid var(--olympra-border);
  border-radius: 6px;
  padding: .35em .55em;
}
input[type="submit"], button[type="submit"] {
  background: var(--olympra-primary, #89dfca);
  color: var(--olympra-primary-text, #0d221d);
  border-color: transparent;
  font-weight: 650;
}
:focus-visible { outline: 2px solid var(--olympra-link); outline-offset: 2px; }
.error { background: #492229; color: #ffe2e5; }
.message { background: #183a31; color: #d5faec; }
body:has(input[name="auth[password]"]) {
  min-height: 100vh;
  background: linear-gradient(120deg, #08131ee8, #122a4077), var(--olympra-background, none) center / cover fixed;
}
body:has(input[name="auth[password]"]) #content {
  box-sizing: border-box;
  width: min(31rem, calc(100% - 2rem));
  margin: clamp(2rem, 11vh, 8rem) auto 2rem;
  padding: clamp(1rem, 4vw, 2rem);
  background: #101d29f5;
  border: 1px solid var(--olympra-border);
  border-radius: 1.125rem;
  box-shadow: 0 20px 55px #03070e99;
}
body:has(input[name="auth[password]"]) #content h2 {
  margin: 0 0 1.25rem;
  padding: 0 0 1rem;
  background: transparent;
  font-size: 1.5rem;
}
body:has(input[name="auth[password]"]) #content h2::before {
  content: "";
  display: inline-block;
  width: 1.65rem;
  height: 1.65rem;
  margin-right: .7rem;
  vertical-align: middle;
  background: var(--olympra-logo, none) center / contain no-repeat;
}
form:has(input[name="auth[password]"]) table { width: 100%; }
form:has(input[name="auth[password]"]) th,
form:has(input[name="auth[password]"]) td {
  padding: .45rem .5rem;
  border-color: transparent;
  background: transparent;
}
form:has(input[name="auth[password]"]) input:not([type="checkbox"]):not([type="submit"]),
form:has(input[name="auth[password]"]) select {
  box-sizing: border-box;
  width: 100%;
  padding: .55rem .7rem;
}
body:has(input[name="auth[password]"]) #menu {
  overflow-wrap: anywhere;
  border-radius: 0 .75rem .75rem 0;
}
@media (max-width: 72rem) {
  body:has(input[name="auth[password]"]) #menu {
    position: static;
    float: none;
    width: auto;
    margin: .5rem 1rem;
  }
  body:has(input[name="auth[password]"]) #content { margin-top: 1.5rem; }
}
OLYMPRA_CSS
chmod 444 "$theme"
theme_hash=$(sha256sum "$theme")
theme_hash=${theme_hash%% *}
theme_path="$state/adminer-$theme_hash.css"
mv -f "$theme" "$theme_path"
[[ $(docker inspect --type container --format '{{index .Config.Labels "nl.olympra.profile"}}' "$database") == mariadb ]]
docker exec "$database" healthcheck.sh --connect --innodb_initialized
docker network inspect "$network" >/dev/null 2>&1 || docker network create "$network" >/dev/null
if [[ $(docker inspect --format '{{if index .NetworkSettings.Networks "olympra-mariadb-admin"}}yes{{end}}' "$database") != yes ]]; then
  docker network connect "$network" "$database"
fi

start_adminer() {
  docker run --detach --name "$adminer" --restart unless-stopped \
    --label nl.olympra.profile=mariadb-adminer \
    --label "nl.olympra.adminer-theme=$theme_hash" \
    --network "$network" --publish "$1:8080:8080" \
    --env "ADMINER_DEFAULT_SERVER=$database" \
    --mount "type=bind,src=$theme_path,dst=/var/www/html/adminer.css,readonly" \
    adminer:6.2.0-standalone >/dev/null
}

wait_for_adminer() {
  local attempt
  for ((attempt=0; attempt<30; attempt++)); do
    if curl --noproxy '*' --fail --silent --max-time 2 "http://$1:8080/" | grep -oi Adminer >/dev/null &&
       curl --noproxy '*' --fail --silent --max-time 2 "http://$1:8080/adminer.css" |
           grep -F '/* Olympra Adminer */' >/dev/null; then
      printf '%s\n' 'Adminer en het thema zijn gereed.'
      return 0
    fi
    sleep 2
  done
  printf '%s\n' 'Adminer of het thema is niet op tijd beschikbaar.' >&2
  return 1
}

if docker container inspect "$adminer" >/dev/null 2>&1; then
  [[ $(docker inspect --format '{{index .Config.Labels "nl.olympra.profile"}}' "$adminer") == mariadb-adminer ]]
  if [[ $(docker inspect --format '{{index .Config.Labels "nl.olympra.adminer-theme"}}' "$adminer") == "$theme_hash" ]]; then
    docker start "$adminer" >/dev/null
    wait_for_adminer "$1"
    exit 0
  fi
  previous="$adminer-previous"
  if docker container inspect "$previous" >/dev/null 2>&1; then
    printf '%s\n' 'Een eerdere Adminer-container wacht op herstel.' >&2
    exit 1
  fi
  docker rename "$adminer" "$previous"
  if docker stop "$previous" >/dev/null && start_adminer "$1" && wait_for_adminer "$1"; then
    docker rm "$previous" >/dev/null
    exit 0
  fi
  if docker container inspect "$adminer" >/dev/null 2>&1; then
    docker rm -f "$adminer" >/dev/null
  fi
  docker rename "$previous" "$adminer"
  docker start "$adminer" >/dev/null
  exit 1
fi

start_adminer "$1"
wait_for_adminer "$1"
ADMINER_HOST
