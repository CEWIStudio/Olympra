#!/usr/bin/env bash
set -Eeuo pipefail
SOURCE=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)
. "$SOURCE/platform.sh"

olympra_platform ubuntu 24.04 noble
[[ $FOREMAN_RELEASE == 5.0 ]]
[[ $AGENT_RELEASE_URL == https://apt.voxpupuli.org/openvox8-release-ubuntu24.04.deb ]]
[[ $PLATFORM_KEY == ubuntu:24.04:noble:foreman-5.0 ]]
olympra_platform ubuntu 22.04 jammy
[[ $FOREMAN_RELEASE == 3.19 ]]
[[ $AGENT_RELEASE_URL == https://apt.puppet.com/puppet8-release-jammy.deb ]]
olympra_platform debian 12 bookworm
[[ $FOREMAN_RELEASE == 3.19 ]]
[[ $AGENT_RELEASE_URL == https://apt.puppet.com/puppet8-release-bookworm.deb ]]
for unsupported in 'ubuntu 24.04 jammy' 'ubuntu 22.04 noble' 'ubuntu 26.04 resolute' 'debian 13 trixie' 'alpine 3.20 alpine'; do
  read -r os version codename <<< "$unsupported"
  if olympra_platform "$os" "$version" "$codename"; then
    printf 'Onverwacht platform toegestaan: %s\n' "$unsupported" >&2
    exit 1
  fi
  [[ -z $FOREMAN_RELEASE && -z $AGENT_RELEASE_URL && -z $PLATFORM_KEY ]]
done
printf '%s\n' 'Platformtests geslaagd: 3 ondersteunde combinaties, 5 afwijzingen, geen stale repositorykeuze.'
