#!/usr/bin/env bash
set -Eeuo pipefail
SOURCE=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)
. "$SOURCE/preflight.sh"
for valid in olympra.winkel-ispelen.nl olympra.example.internal a.b; do
  olympra_valid_fqdn "$valid"
done
for invalid in olympra Olympra.example.nl -bad.example.nl bad-.example.nl bad..example.nl bad_name.example.nl bad.example.nl.; do
  if olympra_valid_fqdn "$invalid"; then
    printf 'Ongeldige naam toegelaten: %s\n' "$invalid" >&2
    exit 1
  fi
done
printf '%s\n' 'FQDN-tests geslaagd: geldige namen en ongeldige labels.'
