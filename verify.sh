#!/usr/bin/env bash
# Run from the unpacked package on Linux. Syntax/tests never contact guest hosts.
set -Eeuo pipefail
cd -- "$(dirname -- "${BASH_SOURCE[0]}")"
bash -n install.sh
bash -n ops/install-hub.sh
bash -n ops/restrict-management.sh
bash -n ops/platform.sh
bash -n ops/test_platform.sh
bash ops/test_platform.sh
bash -n ops/time-sync.sh
bash -n ops/test_time_sync.sh
bash ops/test_time_sync.sh
bash -n ops/preflight.sh
bash -n ops/test_preflight.sh
bash ops/test_preflight.sh
bash -n ops/https-check.sh
bash -n ops/test_https_check.sh
bash ops/test_https_check.sh
bash -n portal/resources/provisioning/guest.sh
bash -n verify.sh
python3 -m unittest discover -s ops -p test_target.py -v
python3 -m unittest discover -s ops -p test_local_hostkey.py -v
python3 -m unittest discover -s ops -p test_legacy_migration.py -v
python3 -m unittest discover -s ops -p test_public_origin.py -v
if command -v ansible-playbook >/dev/null; then
  export ANSIBLE_ROLES_PATH="$PWD/ansible/roles"
  export ANSIBLE_LOCAL_TEMP
  ANSIBLE_LOCAL_TEMP=$(mktemp -d)
  trap 'rm -rf -- "$ANSIBLE_LOCAL_TEMP"' EXIT
  for playbook in ansible/baseline.yml ansible/inventory-software.yml ansible/deploy-gitlab.yml; do
    ansible-playbook --syntax-check -i ansible/inventory.yml.example "$playbook"
  done
fi
printf '%s\n' 'Linux-syntax en targettests afgerond. Voor Laravel-tests: composer install en php artisan test in portal/.'
