#!/usr/bin/env bash
# Explicitly restrict management ports; never flush unrelated firewall rules.
set -Eeuo pipefail
umask 077
[[ $EUID -eq 0 ]] || exit 1
fqdn=$1
transition=${2:-}
[[ -z $transition || $transition == keep-legacy-portal ]] || exit 1
[[ $fqdn =~ ^[a-z0-9][a-z0-9.-]+[a-z0-9]$ ]] || exit 1
apt-get install -y nftables
install -d -m 755 /etc/nftables.d /usr/local/libexec /etc/olympra
cat > /etc/nftables.d/olympra-management.nft <<'NFT'
table inet olympra_management {
  chain input {
    type filter hook input priority -10; policy drop;
    iifname "lo" accept
    tcp dport { 80, 8443, 8444, 8445, 9080, 9443 } reject with tcp reset
    ct state established,related accept
    tcp dport { 22, 443 } accept
    meta l4proto { icmp, ipv6-icmp } accept
    udp sport 67 udp dport 68 accept
  }
}
NFT
if [[ $transition == keep-legacy-portal ]]; then
  sed -i -e 's/8443, 8444, 8445/8443, 8445/' -e 's/{ 22, 443 }/{ 22, 443, 8444 }/' /etc/nftables.d/olympra-management.nft
fi
cat > /usr/local/libexec/olympra-management-firewall <<'FIREWALL'
#!/usr/bin/env bash
set -Eeuo pipefail
umask 077
plan=$(mktemp)
trap 'rm -f -- "$plan"' EXIT
if nft list table inet olympra_management >/dev/null 2>&1; then
  printf 'delete table inet olympra_management\n' > "$plan"
fi
cat /etc/nftables.d/olympra-management.nft >> "$plan"
nft --check --file "$plan"
nft --file "$plan"
FIREWALL
chmod 755 /usr/local/libexec/olympra-management-firewall
cat > /etc/systemd/system/olympra-management-firewall.service <<'UNIT'
[Unit]
Description=Olympra management port restrictions
After=nftables.service
Before=apache2.service foreman-proxy.service
[Service]
Type=oneshot
ExecStart=/usr/local/libexec/olympra-management-firewall
ExecReload=/usr/local/libexec/olympra-management-firewall
RemainAfterExit=yes
[Install]
WantedBy=multi-user.target
UNIT
systemctl daemon-reload
systemctl enable --now olympra-management-firewall
# Load rules before reconfiguration, including on repeated upgrade runs.
/usr/local/libexec/olympra-management-firewall
if [[ ! -f /etc/olympra/foreman-restricted ]]; then
  foreman-installer --full-help > /root/olympra-secrets/network-installer-help.txt
  for option in --foreman-server-port --foreman-server-ssl-port --foreman-foreman-url --foreman-proxy-foreman-base-url; do
    grep -Fq -- "$option" /root/olympra-secrets/network-installer-help.txt || { echo "Niet ondersteund: $option" >&2; exit 1; }
  done
  foreman-installer --foreman-server-port=9080 --foreman-server-ssl-port=9443 \
    --foreman-foreman-url="https://$fqdn:9443" \
    --foreman-proxy-foreman-base-url="https://$fqdn:9443" >> /root/olympra-secrets/network-installer.log 2>&1
  printf 'restricted\n' > /etc/olympra/foreman-restricted
fi
