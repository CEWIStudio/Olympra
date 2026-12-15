#!/usr/bin/env bash
# Gebruik: bash tools/test-portal.sh <testimage-met-phpunit> [phpunit-opties]
# De testimage moet bij de te controleren build horen en mbstring bevatten.
set -euo pipefail
image=${1:?Geef een Olympra-testimage met PHPUnit op}
shift
root=$(cd "$(dirname "$0")/.." && pwd)
kuma=$(awk '$1 == "image:" && $2 ~ /^louislam\/uptime-kuma:/ { print $2; exit }' "$root/portal/compose.yaml")
: "${kuma:?Geen Uptime Kuma-image gevonden in portal/compose.yaml}"

# Gebruik de echte Socket.IO-library uit Kuma met uitsluitend fictieve data.
# De testcontainers delen alleen loopback. Geen poorten, volumes of productietokens.
fixture=$(docker run --rm -d --network none --user node --entrypoint node "$kuma" -e '
  const http = require("node:http").createServer();
  const io = new (require("socket.io").Server)(http, { transports: ["polling"] });
  io.on("connection", socket => {
    socket.on("loginByToken", (token, ack) => {
      if (token !== "protocol-fixture-token") return ack({ok:false});
      socket.data.loggedIn = true;
      socket.emit("monitorList", {1:{id:1, name:"Protocol SSH", type:"port", port:22}});
      socket.emit("heartbeatList", 1, [{status:1, ping:8}]);
      socket.emit("uptime", 1, 24, 0.999);
      ack({ok:true});
    });
    socket.on("add", (monitor, ack) => {
      if (!socket.data.loggedIn || monitor.type !== "port" || monitor.port !== 22 ||
          monitor.name !== "Protocol new monitor") return ack({ok:false});
      ack({ok:true, monitorID:31});
    });
  });
  http.listen(3001, "127.0.0.1", () => console.log("ready"));
')
trap 'docker stop -t 2 "$fixture" >/dev/null 2>&1 || true' EXIT
for attempt in {1..50}; do
  if docker logs "$fixture" 2>&1 | grep -qx ready; then break; fi
  sleep 0.2
done
docker logs "$fixture" | grep -qx ready || { echo 'Socket.IO-testserver niet beschikbaar' >&2; exit 1; }

docker run --rm --network "container:$fixture" \
  -e APP_ENV=testing -e APP_KEY="base64:$(openssl rand -base64 32)" \
  -e OLYMPRA_TEST_PYTHON=/opt/olympra-ansible/bin/python3 \
  -e OLYMPRA_TEST_TOFU=/opt/olympra-tofu/bin/tofu \
  -e OLYMPRA_TEST_TOFU_MIRROR=/opt/olympra-tofu/providers \
  -e KUMA_PROTOCOL_TEST_URL=http://127.0.0.1:3001 \
  "$image" vendor/bin/phpunit --cache-directory /tmp/phpunit --colors=never \
  --display-skipped --fail-on-skipped "$@"
