#!/usr/bin/env bash
set -Eeuo pipefail
[[ $EUID -eq 0 ]] || { echo 'Voer deze hulp als root uit op de Traefik/cloudflared-VM.' >&2; exit 1; }
: "${OLYMPRA_HUB_IP:?Geef het IPv4-adres van de Olympra-hub op}"
: "${BASE_DOMAIN:?Geef de afgebakende domeinbasis op}"
: "${ALLOWED_BACKENDS:?Geef de toegestane VM-netwerken op, kommagescheiden CIDRs}"
EDGE_ENTRYPOINT=${EDGE_ENTRYPOINT:-olympra}
INTERNAL_ENTRYPOINT=${INTERNAL_ENTRYPOINT:-olympra-internal}
PUBLIC_KEY=${1:?Geef de publieke Olympra-routingsleutel als eerste argument}
export OLYMPRA_HUB_IP BASE_DOMAIN ALLOWED_BACKENDS EDGE_ENTRYPOINT INTERNAL_ENTRYPOINT PUBLIC_KEY
python3 - <<'PY'
import ipaddress, os, re
ipaddress.IPv4Address(os.environ['OLYMPRA_HUB_IP'])
assert re.fullmatch(r'(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}', os.environ['BASE_DOMAIN'])
assert re.fullmatch(r'[A-Za-z][A-Za-z0-9_-]{0,39}', os.environ['EDGE_ENTRYPOINT'])
assert re.fullmatch(r'[A-Za-z][A-Za-z0-9_-]{0,39}', os.environ['INTERNAL_ENTRYPOINT'])
assert os.environ['INTERNAL_ENTRYPOINT'] != os.environ['EDGE_ENTRYPOINT']
assert re.fullmatch(r'ssh-ed25519 [A-Za-z0-9+/]{40,200}={0,3}(?: [A-Za-z0-9_-]+)?', os.environ['PUBLIC_KEY'])
for cidr in os.environ['ALLOWED_BACKENDS'].split(','):
    network = ipaddress.ip_network(cidr)
    assert network.version == 4 and network.is_private and not network.is_loopback and not network.is_link_local
PY
script_root=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)
[[ -f "$script_root/traefik-routing.py" ]] || { echo 'De bijbehorende helper ontbreekt.' >&2; exit 1; }
if id olympra-routing >/dev/null 2>&1; then
  [[ -f /etc/olympra-routing.json ]] || { echo 'Bestaand account is niet door deze helper geregistreerd; geen overname.' >&2; exit 1; }
else
  useradd --system --create-home --home-dir /var/lib/olympra-routing --shell /bin/sh olympra-routing
fi
install -d -o root -g root -m 0755 /var/lib/olympra-routing /var/lib/olympra-routing/.ssh /srv/olympra-routing /usr/local/libexec
install -d -o olympra-routing -g olympra-routing -m 0755 /srv/olympra-routing/dynamic
install -d -o olympra-routing -g olympra-routing -m 0700 /srv/olympra-routing/state
python3 - <<'PY'
from pathlib import Path
import json, os
config = {'baseDomain': os.environ['BASE_DOMAIN'], 'entryPoint': os.environ['EDGE_ENTRYPOINT'],
          'internalEntryPoint': os.environ['INTERNAL_ENTRYPOINT'], 'allowedBackends': os.environ['ALLOWED_BACKENDS'].split(','), 'directory': '/srv/olympra-routing/dynamic', 'stateDirectory': '/srv/olympra-routing/state'}
path = Path('/etc/olympra-routing.json')
if path.exists() and list(Path(config['directory']).glob('*.yml')):
    assert json.loads(path.read_text()) == config, 'Er bestaan routes; wijzig het edgebeleid niet zonder migratie.'
path.write_text(json.dumps(config))
path.chmod(0o644)
key = ' '.join(os.environ['PUBLIC_KEY'].split()[:2])
Path('/var/lib/olympra-routing/.ssh/authorized_keys').write_text('from="'+os.environ['OLYMPRA_HUB_IP']+'",restrict,command="/usr/local/libexec/olympra-routing" '+key+'\n')
PY
chmod 0644 /var/lib/olympra-routing/.ssh/authorized_keys
chown root:root /var/lib/olympra-routing/.ssh/authorized_keys /etc/olympra-routing.json
install -o root -g root -m 0755 "$script_root/traefik-routing.py" /usr/local/libexec/olympra-routing
printf 'Voeg ook de interne entrypoint-optie toe: --entrypoints.%s.address=:8088 (geen hostpoort publiceren).\n' "$EDGE_ENTRYPOINT"
printf 'Interne ingang: --entrypoints.%s.address=:8089; publiceer 8089 uitsluitend op het LAN-IP van deze VM.\n' "$INTERNAL_ENTRYPOINT"
cat <<'TEXT'
Beperkte routing-helper geïnstalleerd. Geen sudo- of Dockerrechten toegekend.
Voeg eenmalig aan de bestaande Traefik-container toe:
  volume: /srv/olympra-routing/dynamic:/etc/traefik/olympra:ro
  extra command-opties (behoud je bestaande opties):
    --providers.file.directory=/etc/traefik/olympra
    --providers.file.watch=true
Als al een file-provider bestaat, gebruik één gezamenlijke directory en mount
/srv/olympra-routing/dynamic daarin als subdirectory. Traefik leest die recursief.
Mount de directory, niet een afzonderlijk routebestand. Hermaak daarna alleen
Traefik met jullie bestaande Compose-project. Cloudflared blijft behouden. Gebruik voor deze interne entrypoint geen redirect
naar HTTPS; HTTPS eindigt aan de Cloudflare-edge. Cloudflared en Traefik
moeten hetzelfde Docker-netwerk delen (service-URL bijvoorbeeld http://traefik:8088).
Kopieer de publieke SSH-hostkey naar Olympra vanuit deze vertrouwde console:
  cat /etc/ssh/ssh_host_ed25519_key.pub
Gebruik in Olympra alleen de eerste twee velden van deze publieke hostkey.
TEXT
