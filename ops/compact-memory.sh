#!/usr/bin/env bash
set -Eeuo pipefail
umask 022

fqdn=$(hostname -f)
ca=/etc/puppetlabs/puppet/ssl/certs/ca.pem
port=443
if [[ $(cat /etc/olympra/network-profile) == restricted ]]; then port=9443; fi
dropin_dir=/etc/systemd/system/foreman.service.d
# systemd sorts drop-in filenames lexically. Foreman supplies installer.conf.
dropin=$dropin_dir/zz-olympra-memory.conf
worker_config=$'[Service]\nEnvironment=FOREMAN_PUMA_WORKERS=1'

foreman_uses_one_worker() {
  local pid
  pid=$(systemctl show -p MainPID --value foreman.service) &&
    [[ $pid =~ ^[1-9][0-9]*$ ]] &&
    grep -zFxq 'FOREMAN_PUMA_WORKERS=1' "/proc/$pid/environ"
}

foreman_health() {
  local code
  code=$(curl --silent --show-error --noproxy '*' --connect-timeout 5 --max-time 15 \
    --retry 3 --retry-delay 2 --retry-connrefused --cacert "$ca" \
    --resolve "$fqdn:$port:127.0.0.1" --output /dev/null --write-out '%{http_code}' \
    "https://$fqdn:$port/users/login") && [[ $code == 200 ]]
}

if ! foreman_health; then
  echo 'Foreman-login werkt niet vóór de wijziging. Geheugenprofiel overgeslagen.' >&2
  exit 1
fi

created=false
if [[ -e $dropin || -L $dropin ]]; then
  if [[ -L $dropin || $(cat "$dropin") != "$worker_config" ]]; then
    echo "Bestaande afwijkende configuratie in $dropin. Geheugenprofiel overgeslagen." >&2
    exit 1
  fi
else
  install -d -m 755 "$dropin_dir"
  printf '%s\n' "$worker_config" > "$dropin"
  created=true
fi

if ! foreman_uses_one_worker; then
  if ! systemctl daemon-reload || ! systemctl restart foreman.service ||
    ! foreman_health || ! foreman_uses_one_worker; then
    if [[ $created == true ]]; then
      rm -- "$dropin"
      systemctl daemon-reload
      systemctl restart foreman.service
    fi
    echo 'Foreman met één worker kon niet worden bevestigd. Puppet-diensten zijn niet gewijzigd.' >&2
    exit 1
  fi
fi

for unit in puppet.service puppetserver.service; do
  if [[ $(systemctl show -p LoadState --value "$unit") != not-found ]]; then
    systemctl disable --now "$unit"
    if systemctl is-active --quiet "$unit"; then
      echo "$unit is nog actief." >&2
      exit 1
    fi
  fi
done
foreman_health
systemctl is-active --quiet foreman-proxy.service
echo 'Compact geheugenprofiel toegepast.'
