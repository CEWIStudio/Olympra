#!/bin/bash
set -euo pipefail
umask 077
dir=/run/olympra-bootstrap
install -d -m 0700 "$dir"
[[ $1 =~ ^[0-9a-f]{32}$ ]]
run="$dir/$1"
mkdir "$run"
cd "$run"
finish() {
    rm -f script runner
    printf 'exit:%s\n' "$1" > status.tmp
    mv -f status.tmp status
}
trap 'finish 125' EXIT
cat > script
test -s script
printf 'running\n' > status.tmp
mv -f status.tmp status
cat > runner <<'RUNNER'
set -eu
cd "$1"
exec 3< script
rm -f script runner
result=0
/usr/bin/timeout --kill-after=15s 600 /bin/bash /dev/fd/3 || result=$?
printf 'exit:%s\n' "$result" > status.tmp
mv -f status.tmp status
RUNNER

# One bootstrap at a time. Only systemd owns the long-running process.
systemd-run --quiet --collect --unit=olympra-bootstrap /bin/bash "$run/runner" "$run"
trap - EXIT
