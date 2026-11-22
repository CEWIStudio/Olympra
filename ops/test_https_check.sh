#!/usr/bin/env bash
set -Eeuo pipefail
SOURCE=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)
. "$SOURCE/https-check.sh"
CURL_RESULT=0
EXPECTED_PORT=8444
DIAGNOSTICS=false
curl() {
  local seen_resolve=false seen_ca=false seen_bypass=false arg
  for arg in "$@"; do
    [[ $arg != '--insecure' && $arg != '-k' ]] || return 90
    case "$arg" in
      "olympra.example.internal:$EXPECTED_PORT:127.0.0.1") seen_resolve=true ;;
      /trusted/ca.pem) seen_ca=true ;;
      --noproxy) seen_bypass=true ;;
    esac
  done
  [[ $seen_resolve == true && $seen_ca == true && $seen_bypass == true ]] || return 90
  return "$CURL_RESULT"
}
ss() { DIAGNOSTICS=true; return 0; }
systemctl() { DIAGNOSTICS=true; return 1; }
journalctl() { DIAGNOSTICS=true; return 0; }
olympra_https_health olympra.example.internal /trusted/ca.pem
[[ $DIAGNOSTICS == false ]]
EXPECTED_PORT=443
olympra_https_health olympra.example.internal /trusted/ca.pem 443
[[ $DIAGNOSTICS == false ]]
EXPECTED_PORT=8444
CURL_RESULT=7
if olympra_https_health olympra.example.internal /trusted/ca.pem; then
  printf '%s\n' 'Ten onrechte geslaagd zonder HTTPS-poort.' >&2
  exit 1
fi
[[ $DIAGNOSTICS == true ]]
printf '%s\n' 'HTTPS-tests geslaagd: lokale SNI/TLS-controle, proxybypass en diagnostiek bij verbindingsfout.'
