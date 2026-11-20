#!/usr/bin/env bash
olympra_https_health() {
  local hostname=$1 ca=$2
  if curl --fail --silent --show-error --noproxy '*' --connect-timeout 10 --max-time 30 \
    --retry 5 --retry-delay 2 --retry-connrefused --cacert "$ca" \
    --resolve "$hostname:8444:127.0.0.1" "https://$hostname:8444/health" >/dev/null; then
    return 0
  fi
  printf '%s\n' 'Olympra HTTPS-luisterpoort/proxycontrole mislukt. Apache-diagnostiek:' >&2
  ss -ltnp >&2 || true
  systemctl status apache2 --no-pager -l >&2 || true
  journalctl -u apache2 -n 40 --no-pager >&2 || true
  return 1
}
