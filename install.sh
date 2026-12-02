#!/usr/bin/env bash
# Olympra/Foreman test bootstrap for supported clean Debian/Ubuntu amd64 VMs.
set -Eeuo pipefail
umask 077
export DEBIAN_FRONTEND=noninteractive
BASE=/opt/olympra/installer
STATE=/var/lib/olympra-installer
SCRIPT_DIR=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)
PHASE=voorcontrole
resume_hint() {
  printf 'Script: %s\nFase: %s\n' "$SCRIPT_DIR/install.sh" "$PHASE" >&2
  printf 'Opnieuw uitvoeren: sudo ' >&2
  if [[ -e "$STATE/complete" && ${OLYMPRA_MEMORY_PROFILE:-} == compact ]]; then
    printf 'env OLYMPRA_MEMORY_PROFILE=compact ' >&2
  fi
  printf 'bash %q' "$SCRIPT_DIR/install.sh" >&2
  if [[ -e "$STATE/complete" ]]; then
    printf ' --upgrade' >&2
  elif [[ -e "$STATE/started" ]]; then
    printf ' --resume' >&2
  fi
  printf '\n' >&2
}
die() { printf 'FOUT: %s\n' "$*" >&2; resume_hint; exit 1; }
trap 'printf "Installatie gestopt op regel %s.\n" "$LINENO" >&2; resume_hint' ERR

if [[ ${1:-} == --help ]]; then
  printf '%s\n' 'Gebruik: sudo bash install.sh [--check|--resume|--upgrade]' \
    '--check: alleen pakket-, OS-, hostname-, IP- en resourcecontroles; wijzigt niets.' \
    'OLYMPRA_MEMORY_PROFILE=compact bij --upgrade: één Foreman-webworker en Puppet-diensten stoppen.' \
    'Stel eerst hostname en DNS in: een FQDN met een vast, lokaal IP-adres.' \
    'Doel: schone Debian 12, Ubuntu 22.04 of Ubuntu 24.04 amd64; minimaal 4 CPU / 8 GiB RAM / 80 GiB disk.' \
    'Geen bestaande software wordt gewist. Zie PLAN.md en README.md.'
  exit 0
fi
[[ $# -eq 0 || ( $# -eq 1 && ( $1 == --check || $1 == --resume || $1 == --upgrade ) ) ]] || die 'Onbekend argument; zie --help.'
if [[ -n ${OLYMPRA_MEMORY_PROFILE:-} ]]; then
  [[ $OLYMPRA_MEMORY_PROFILE == compact && ${1:-} == --upgrade ]] ||
    die 'OLYMPRA_MEMORY_PROFILE=compact is alleen beschikbaar bij --upgrade.'
fi
[[ $EUID -eq 0 ]] || die 'Voer uit met sudo bash install.sh.'
[[ -r /etc/os-release ]] || die 'Linux vereist.'
. /etc/os-release
[[ -r "$SCRIPT_DIR/MANIFEST.sha256" ]] || die 'Pakketmanifest ontbreekt; pak het volledige nieuwe ZIP-pakket uit.'
(cd "$SCRIPT_DIR" && sha256sum --quiet --strict -c MANIFEST.sha256) || die 'Pakketbestanden ontbreken of zijn gewijzigd. Pak het volledige nieuwe ZIP-bestand opnieuw uit.'
[[ -f "$SCRIPT_DIR/ops/platform.sh" ]] || die 'Platformbestand ontbreekt; pak het volledige ZIP-bestand uit.'
. "$SCRIPT_DIR/ops/platform.sh"
[[ -f "$SCRIPT_DIR/ops/time-sync.sh" ]] || die 'Kloksynchronisatiemodule ontbreekt; pak het volledige nieuwe ZIP-pakket uit.'
. "$SCRIPT_DIR/ops/time-sync.sh"
[[ -f "$SCRIPT_DIR/ops/preflight.sh" ]] || die 'Voorcontrolemodule ontbreekt; pak het volledige pakket uit.'
. "$SCRIPT_DIR/ops/preflight.sh"
olympra_platform "$ID" "$VERSION_ID" "$VERSION_CODENAME" || die 'Gebruik Debian 12 (bookworm), Ubuntu 22.04 (jammy) of Ubuntu 24.04 (noble).'
[[ $(dpkg --print-architecture) == amd64 ]] || die 'Alleen amd64 ondersteund.'
[[ -d /run/systemd/system ]] || die 'Een volledige VM met systemd is vereist.'
[[ -d "$SCRIPT_DIR/ansible/roles/olympra_baseline" ]] || die 'Kopieer het complete pakket, niet alleen install.sh.'
[[ -f "$SCRIPT_DIR/README.md" ]] || die 'Onvolledig installatiepakket.'
[[ -f "$SCRIPT_DIR/portal/composer.lock" && -f "$SCRIPT_DIR/ops/install-hub.sh" && -f "$SCRIPT_DIR/portal/compose.yaml" ]] || die 'Kopieer het volledige Olympra-pakket.'
[[ -f "$SCRIPT_DIR/portal/resources/provisioning/guest.sh" && -f "$SCRIPT_DIR/ops/target.py" ]] || die 'Provisioningbestanden ontbreken; pak het volledige ZIP-bestand uit.'
for required in MANIFEST.sha256 PLAN.md AUTHENTIK.md VERIFICATION.md portal/Dockerfile portal/.dockerignore ops/update-local-hostkey.py ops/migrate-legacy.py; do
  [[ -r "$SCRIPT_DIR/$required" ]] || die "Pakketbestand ontbreekt: $required. Pak het volledige nieuwe ZIP-bestand uit."
done
command -v flock >/dev/null || die 'flock ontbreekt (util-linux).'
if [[ ${1:-} != --check ]]; then
  exec 9>/run/lock/olympra-install.lock
  flock -n 9 || die 'Er draait al een installatie.'
fi
if ! command -v python3 >/dev/null; then
  [[ ${1:-} != --check ]] || die 'Python 3 ontbreekt; de voorcontrole kan de migratiestatus niet lezen.'
  apt-get update
  apt-get -o DPkg::Lock::Timeout=300 install -y python3
fi
if [[ ${1:-} == --check ]]; then
  python3 "$SCRIPT_DIR/ops/migrate-legacy.py"
else
  python3 "$SCRIPT_DIR/ops/migrate-legacy.py" --apply
fi
if [[ -e "$STATE/complete" && ${1:-} != --check ]]; then
  if [[ ${1:-} == --upgrade ]]; then
    PHASE=olympra-upgrade
    bash "$SCRIPT_DIR/ops/install-hub.sh"
    if [[ ${OLYMPRA_MEMORY_PROFILE:-} == compact ]]; then
      PHASE=geheugenprofiel
      bash "$SCRIPT_DIR/ops/compact-memory.sh"
    fi
    cp "$SCRIPT_DIR/README.md" "$SCRIPT_DIR/PLAN.md" "$SCRIPT_DIR/AUTHENTIK.md" "$SCRIPT_DIR/VERIFICATION.md" "$BASE/"
    exit 0
  fi
  printf 'Olympra is al geinstalleerd. Geen wijzigingen uitgevoerd. Zie /opt/olympra/installer/README.md.\n'
  exit 0
fi
[[ ${1:-} != --upgrade ]] || die 'Upgrade vereist een bestaande voltooide Olympra-installatie.'
if [[ ${1:-} == --check ]]; then
  :
elif [[ -e "$STATE/started" ]]; then
  [[ ${1:-} == --resume ]] || die 'Eerdere poging gevonden. Controleer logs en gebruik --resume.'
else
  [[ ${1:-} != --resume ]] || die 'Geen eerdere Olympra-installatie gevonden.'
  for pkg in foreman postgresql apache2 nginx docker.io docker-ce puppetserver openvox-server; do
    if dpkg-query -W -f='${Status}' "$pkg" 2>/dev/null | grep -q 'install ok installed'; then
      die "Bestaande software gevonden: $pkg. Gebruik een nieuwe lege VM."
    fi
  done
  [[ ! -e "$BASE" ]] || die '/opt/olympra/installer bestaat al; kies een schone VM.'
fi
FQDN=$(hostname -f)
olympra_valid_fqdn "$FQDN" || die "Hostnaam '$FQDN' is geen geldige lowercase FQDN. Stel bijvoorbeeld olympra.example.internal in met hostnamectl en koppel die via DNS of /etc/hosts aan het vaste VM-IP."
mapfile -t ADDRESSES < <(getent ahostsv4 "$FQDN" | awk '{print $1}' | sort -u)
[[ ${#ADDRESSES[@]} -gt 0 ]] || die 'FQDN heeft geen IPv4-resolutie.'
for address in "${ADDRESSES[@]}"; do
  [[ $address != 127.* && $address != 0.* ]] || die 'FQDN verwijst naar loopback; corrigeer DNS of /etc/hosts.'
  ip -4 -o addr show scope global | awk '{split($4,a,"/"); print a[1]}' | grep -Fxq "$address" || die "DNS-adres $address is niet lokaal op deze VM."
done
MEM_KB=$(awk '/MemTotal/ {print $2}' /proc/meminfo)
(( MEM_KB >= 7500000 )) || die 'Minimaal 8 GiB RAM toewijzen.'
FREE_KB=$(df -Pk /var | awk 'NR==2 {print $4}')
MIN_FREE_KB=40000000
if [[ -e "$STATE/started" ]]; then MIN_FREE_KB=15000000; fi
(( FREE_KB >= MIN_FREE_KB )) || die "Onvoldoende ruimte onder /var: minimaal $((MIN_FREE_KB / 1000000)) GB vrij vereist."
[[ $(nproc) -ge 4 ]] || die 'Minimaal 4 vCPU toewijzen.'
if [[ ${1:-} == --check ]]; then
  printf 'Basisvoorcontrole geslaagd. Script: %s\nPlatform: %s\nFQDN: %s\nEr is niets geïnstalleerd of gewijzigd. Externe package/servicewerking moet tijdens installatie blijken.\n' "$SCRIPT_DIR/install.sh" "$PLATFORM_KEY" "$FQDN"
  exit 0
fi

bash "$SCRIPT_DIR/ops/layout.sh"
install -d -m 700 "$STATE" "$BASE" /root/olympra-secrets
touch "$STATE/started"
if [[ -f "$STATE/fqdn" ]]; then
  [[ $(cat "$STATE/fqdn") == "$FQDN" ]] || die 'Hostname gewijzigd sinds eerste poging.'
else
  printf '%s\n' "$FQDN" > "$STATE/fqdn"
fi
if [[ -f "$STATE/platform" ]]; then
  [[ $(cat "$STATE/platform") == "$PLATFORM_KEY" ]] || die 'OS/repositoryprofiel gewijzigd sinds eerdere poging. Geen automatische Foreman-majorupgrade; gebruik een schone VM.'
else
  printf '%s\n' "$PLATFORM_KEY" > "$STATE/platform"
fi
printf 'Installatieprofiel: %s\n' "$PLATFORM_KEY"
printf '%s\n' "$SCRIPT_DIR/install.sh" > "$STATE/source"
PHASE=kloksynchronisatie
apt-get update
apt-get -o DPkg::Lock::Timeout=300 install -y ca-certificates curl gnupg openssl git chrony
systemctl enable --now chrony
olympra_sync_clock || die 'Geen bevestigde kloksynchronisatie; zie bovenstaande diagnostiek.'

# Only official signed repositories; no nightly repository or curl|bash.
PHASE=repositories
WORK=$(mktemp -d)
trap 'rm -rf -- "$WORK"' EXIT
curl --fail --silent --show-error --location --proto '=https' \
  "$AGENT_RELEASE_URL" -o "$WORK/agent-release.deb"
chmod 644 "$WORK/agent-release.deb"
chmod 755 "$WORK"
apt-get -o DPkg::Lock::Timeout=300 install -y "$WORK/agent-release.deb"
curl --fail --silent --show-error --location --proto '=https' \
  https://deb.theforeman.org/foreman.asc -o "$WORK/foreman.asc"
gpg --batch --yes --dearmor -o /usr/share/keyrings/olympra-foreman.gpg "$WORK/foreman.asc"
chmod 644 /usr/share/keyrings/olympra-foreman.gpg
cat > /etc/apt/sources.list.d/olympra-foreman.list <<EOF
deb [signed-by=/usr/share/keyrings/olympra-foreman.gpg] https://deb.theforeman.org/ $VERSION_CODENAME $FOREMAN_RELEASE
deb [signed-by=/usr/share/keyrings/olympra-foreman.gpg] https://deb.theforeman.org/ plugins $FOREMAN_RELEASE
EOF
apt-get update
apt-get -s install foreman-installer ruby-foreman-ansible ruby-smart-proxy-ansible ruby-foreman-remote-execution ruby-smart-proxy-remote-execution-ssh ruby-foreman-fog-proxmox >/dev/null
apt-get -o DPkg::Lock::Timeout=300 install -y foreman-installer

# Check supported switches before starting the actual deployment.
foreman-installer --full-help > "$WORK/installer-help"
sed 's/\[no-\]//g' "$WORK/installer-help" > "$WORK/installer-help-normalized"
OPTIONS=(
  --enable-foreman-plugin-ansible
  --enable-foreman-proxy-plugin-ansible
  --enable-foreman-plugin-remote-execution
  --enable-foreman-proxy-plugin-remote-execution-script
  --enable-foreman-plugin-proxmox
  --puppet-server-jvm-min-heap-size=1G
  --puppet-server-jvm-max-heap-size=2G
  --foreman-proxy-plugin-remote-execution-script-mode=ssh
  --foreman-proxy-plugin-remote-execution-script-install-key=false
  --foreman-proxy-dns=false
  --foreman-proxy-dhcp=false
  --foreman-proxy-tftp=false
  --foreman-proxy-puppet=false
  --foreman-proxy-puppetca=false
  --foreman-proxy-manage-puppet-group=false
  --foreman-proxy-groups=puppet
)
FOREMAN_HTTPS_PORT=443
if [[ ${1:-} == --resume && -f /etc/systemd/system/olympra-management-firewall.service ]]; then
  FOREMAN_HTTPS_PORT=9443
  OPTIONS+=(
    --foreman-server-port=9080
    --foreman-server-ssl-port=9443
    "--foreman-foreman-url=https://$FQDN:9443"
    "--foreman-proxy-foreman-base-url=https://$FQDN:9443"
  )
fi
for option in "${OPTIONS[@]}"; do
  name=${option%%=*}
  # Help commonly renders boolean options as --[no-]enable-...
  normalized=${name/--no-enable-/--enable-}
  grep -Fq -- "$normalized" "$WORK/installer-help-normalized" || die "Installer ondersteunt $name niet; geen onveilige fallback uitgevoerd."
done
apt-cache show ruby-foreman-fog-proxmox >/dev/null || die 'Proxmox-plugin ontbreekt in stabiele repository.'

# Foreman generates credentials itself. Keep its output out of terminal recordings.
printf 'Foreman wordt ingericht. Log: /root/olympra-secrets/installer-output.log\n'
PHASE=foreman
printf '\n===== Foreman-poging %s =====\n' "$(date -u +%FT%TZ)" >> /root/olympra-secrets/installer-output.log
if ! foreman-installer "${OPTIONS[@]}" >> /root/olympra-secrets/installer-output.log 2>&1; then
  die 'Foreman-installer mislukt; bekijk het afgeschermde installer-output.log en hervat.'
fi
install -d -m 755 /etc/ansible/roles
cp -a "$SCRIPT_DIR/ansible/roles/olympra_baseline" /etc/ansible/roles/
chmod -R a+rX /etc/ansible/roles/olympra_baseline
install -d -m 700 "$BASE/ansible/roles"
for playbook in baseline.yml inventory-software.yml deploy-gitlab.yml inventory.yml.example; do
  install -m 600 "$SCRIPT_DIR/ansible/$playbook" "$BASE/ansible/$playbook"
done
cp -a "$SCRIPT_DIR/ansible/roles/olympra_baseline" "$BASE/ansible/roles/"
cp "$SCRIPT_DIR/README.md" "$SCRIPT_DIR/PLAN.md" "$SCRIPT_DIR/AUTHENTIK.md" "$SCRIPT_DIR/VERIFICATION.md" "$BASE/"
chmod -R go-rwx "$BASE"
if [[ -d "$SCRIPT_DIR/templates" ]]; then cp -a "$SCRIPT_DIR/templates" "$BASE/"; fi
dpkg-query -W > "$STATE/packages.tsv"

# Verify TLS using the local Puppet CA, rather than disabling verification.
CA=/etc/puppetlabs/puppet/ssl/certs/ca.pem
[[ -r $CA ]] || die 'Foreman CA niet gevonden; controleer certificaatconfiguratie.'
HTTP_CODE=$(curl --silent --show-error --connect-timeout 10 --max-time 30 --retry 5 --retry-delay 2 --retry-connrefused --cacert "$CA" --output /dev/null --write-out '%{http_code}' "https://$FQDN:$FOREMAN_HTTPS_PORT/users/login")
[[ $HTTP_CODE == 200 ]] || die "Loginpagina geeft HTTP $HTTP_CODE."
systemctl is-active --quiet foreman-proxy || die 'Smart Proxy is niet actief.'
runuser -u foreman-proxy -- test -r "/etc/puppetlabs/puppet/ssl/private_keys/$FQDN.pem" || die 'Smart Proxy kan zijn TLS-sleutel niet lezen; controleer het puppet-groepslidmaatschap.'
PHASE=olympra
bash "$SCRIPT_DIR/ops/install-hub.sh"
touch "$STATE/complete"
printf '\nBasisinstallatie gereed: https://%s\n' "$FQDN"
printf '%s\n' 'Initiële login: sudo less /root/olympra-secrets/installer-output.log' \
  'Handleiding: /opt/olympra/installer/README.md' \
  'Olympra-portaal: https://<jouw-fqdn>:8444' \
  'Olympra-noodlogin: sudo less /root/olympra-secrets/olympra-breakglass.txt' \
  'Authentik en eigen GitLab zijn na login onder Instellingen configureerbaar.'
