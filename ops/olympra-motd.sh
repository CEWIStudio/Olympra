#!/bin/sh

export LC_ALL=C
host=$(hostname -s 2>/dev/null) || host=onbekend
ipv4=$(ip -o -4 addr show scope global 2>/dev/null | awk '{sub(/\/.*/, "", $4); print $4; exit}')
load=$(awk '{print $1}' /proc/loadavg)
memory=$(awk '/^MemTotal:/ {total=$2} /^MemAvailable:/ {available=$2} END {if (total) printf "%.0f%%", (total-available)*100/total}' /proc/meminfo)
disk=$(df -Pk / 2>/dev/null | awk 'NR == 2 {printf "%s van %.1f GiB", $5, $2/1048576}')

uptime_text=$(uptime -p 2>/dev/null | sed 's/^up //')
processes=$(ps -e -o pid= 2>/dev/null | awk 'END {print NR}')
reboot='Nee'
[ ! -f /run/reboot-required ] || reboot='Ja'

updates_cache=/var/lib/update-notifier/updates-available
updates=''
security_updates=''
if [ -r "$updates_cache" ]; then
  updates=$(awk '/^[0-9]+ updates? can be applied immediately\./ {print $1; exit}' "$updates_cache")
  security_updates=$(awk '/^[0-9]+ of these updates? (is|are) (a )?(standard )?security updates?\./ {print $1; exit}' "$updates_cache")
fi
release_cache=/var/lib/ubuntu-release-upgrader/release-upgrade-available
release=''
if [ -r "$release_cache" ]; then
  release=$(sed -nE "s/^New release '([0-9]+([.][0-9]+)+( LTS)?)' available[.]$/\1/p" "$release_cache" | awk 'NR == 1')
fi

cyan='' bold='' green='' yellow='' reset=''
# PAM verzamelt de MOTD via een pipe, ook bij een interactieve SSH-aanmelding.
if [ -z "${NO_COLOR:-}" ] && [ "${TERM:-}" != dumb ]; then
  cyan=$(printf '\033[96m')
  bold=$(printf '\033[1m')
  green=$(printf '\033[92m')
  yellow=$(printf '\033[93m')
  reset=$(printf '\033[0m')
fi
reboot_color=$green
[ "$reboot" != Ja ] || reboot_color=$yellow

printf '%s' "$cyan"
cat <<'BANNER'

  ___      ____   _     __   __  __  __   ____    ____     _
  \ \ \   / __ \ | |    \ \ / / |  \/  | |  _ \  |  _ \   / \
   \ \ \ | |  | || |     \ V /  | |\/| | | |_) | | |_) | / _ \
   / / / | |__| || |___   | |   | |  | | |  __/  |  _ < / ___ \
  /_/_/   \____/ |_____|  |_|   |_|  |_| |_|     |_| \_/_/   \_\

BANNER
printf '%s  %sOlympra Infrastructuurhub%s\n' "$reset" "$bold" "$reset"
printf '\n  %sSysteeminformatie%s · %s\n\n' "$cyan" "$reset" "$(date '+%d-%m-%Y %H:%M:%S %Z')"
printf '  %-16s %-20s %-14s %s\n' \
  'Load (1 minuut)' "${load:-onbekend}" 'Host' "$host" \
  'Systeemschijf' "${disk:-onbekend}" 'IPv4' "${ipv4:-onbekend}" \
  'RAM in gebruik' "${memory:-onbekend}" 'Processen' "${processes:-onbekend}"
printf '  %-16s %s\n' 'Uptime' "${uptime_text:-onbekend}"
if [ -n "$updates" ]; then
  printf '  %-16s %s beschikbaar' 'Updates' "$updates"
  if [ "${security_updates:-0}" -gt 0 ]; then
    printf ' · %s%s beveiligingsupdates%s' "$yellow" "$security_updates" "$reset"
  fi
  printf '\n'
elif [ -x /usr/lib/update-notifier/apt-check ]; then
  printf '  %-16s %s\n' 'Updates' 'Geen recente lokale telling'
fi
printf '  %-16s %s%s%s\n' 'Herstart nodig' "$reboot_color" "$reboot" "$reset"
if [ -n "$release" ]; then
  printf '  %-16s %s beschikbaar\n' 'Ubuntu-upgrade' "$release"
fi
printf '\n'
