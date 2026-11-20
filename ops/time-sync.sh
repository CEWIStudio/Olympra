#!/usr/bin/env bash
# Chrony is authoritative; timedatectl can lag behind the daemon's state.
olympra_sync_clock() {
  printf '%s\n' 'Wachten op Chrony-kloksynchronisatie (maximaal circa 2 minuten)...'
  chronyc online >/dev/null 2>&1 || true
  chronyc burst 4/4 >/dev/null 2>&1 || true
  if chronyc waitsync 60 1 0 2; then
    printf '%s\n' 'Chrony bevestigt synchronisatie; klokcorrectie kleiner dan 1 seconde.'
    return 0
  fi
  printf '%s\n' 'Kloksynchronisatie mislukt. NTP-diagnostiek:' >&2
  chronyc sources -v >&2 || true
  chronyc tracking >&2 || true
  journalctl -u chrony -n 20 --no-pager >&2 || true
  printf '%s\n' 'Controleer naamresolutie en uitgaand NTP (UDP 123), of stel jullie interne NTP-server in /etc/chrony/chrony.conf in. Hervat daarna met --resume.' >&2
  return 1
}
