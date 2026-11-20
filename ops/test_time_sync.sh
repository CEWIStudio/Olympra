#!/usr/bin/env bash
set -Eeuo pipefail
SOURCE=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)
. "$SOURCE/time-sync.sh"
WAIT_RESULT=0
WAIT_CALLED=false
DIAG_CALLED=false
chronyc() {
  case "$1" in
    online|burst) return 1 ;;
    waitsync)
      [[ "$*" == 'waitsync 60 1 0 2' ]] || return 90
      WAIT_CALLED=true
      return "$WAIT_RESULT"
      ;;
    sources|tracking) DIAG_CALLED=true; return 0 ;;
    *) return 90 ;;
  esac
}
journalctl() { DIAG_CALLED=true; return 1; }
olympra_sync_clock
[[ $WAIT_CALLED == true && $DIAG_CALLED == false ]]
WAIT_RESULT=1
WAIT_CALLED=false
if olympra_sync_clock; then
  printf '%s\n' 'Onterecht geslaagd zonder NTP-synchronisatie.' >&2
  exit 1
fi
[[ $WAIT_CALLED == true && $DIAG_CALLED == true ]]
printf '%s\n' 'Kloktests geslaagd: begrensde waitsync, niet-fatale burst/online, diagnostiek en blokkade bij time-out.'
