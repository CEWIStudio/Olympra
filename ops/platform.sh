#!/usr/bin/env bash
# Repository selection only; sourcing this file never changes the host.
# These output variables are consumed by the calling installer.
# shellcheck disable=SC2034
olympra_platform() {
  FOREMAN_RELEASE=''
  AGENT_RELEASE_URL=''
  PLATFORM_KEY=''
  case "$1:$2:$3" in
    debian:12:bookworm)
      FOREMAN_RELEASE=3.19
      AGENT_RELEASE_URL=https://apt.puppet.com/puppet8-release-bookworm.deb
      ;;
    ubuntu:22.04:jammy)
      FOREMAN_RELEASE=3.19
      AGENT_RELEASE_URL=https://apt.puppet.com/puppet8-release-jammy.deb
      ;;
    ubuntu:24.04:noble)
      FOREMAN_RELEASE=5.0
      AGENT_RELEASE_URL=https://apt.voxpupuli.org/openvox8-release-ubuntu24.04.deb
      ;;
    *) return 1 ;;
  esac
  PLATFORM_KEY="$1:$2:$3:foreman-$FOREMAN_RELEASE"
}
