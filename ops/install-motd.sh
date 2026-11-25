install_olympra_motd() {
  local banner hook path
  install -d -m 755 /etc/update-motd.d || return
  banner=$(mktemp /etc/update-motd.d/.olympra.XXXXXX) || return
  if ! cat > "$banner" || ! chmod 755 "$banner" || ! mv -fT -- "$banner" /etc/update-motd.d/01-olympra; then
    rm -f -- "$banner"
    return 1
  fi

  if [[ -d /run/systemd/system ]] && [[ $(systemctl show --property=LoadState --value motd-news.timer) == loaded ]]; then
    systemctl disable --now motd-news.timer || return
    systemctl stop motd-news.service || return
    if systemctl is-failed --quiet motd-news.service; then
      systemctl reset-failed motd-news.service || return
    fi
  fi

  for hook in 00-header 10-help-text 10-uname 50-landscape-sysinfo 50-motd-news \
    80-esm 88-esm-announce 90-updates-available 91-release-upgrade 98-reboot-required; do
    path="/etc/update-motd.d/$hook"
    if [[ -L $path ]]; then
      install -d -m 755 /etc/olympra/disabled-motd || return
      mv -T --backup=numbered -- "$path" "/etc/olympra/disabled-motd/$hook" || return
    elif [[ -f $path ]]; then
      chmod a-x "$path" || return
    fi
  done
}
