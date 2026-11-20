#!/usr/bin/env bash
# The JSON file is installation metadata, not executable shell configuration.
set -Eeuo pipefail
umask 077
[[ $EUID -eq 0 ]] || { echo 'Root vereist.' >&2; exit 1; }
layout_root=$(python3 - <<'PY'
import json, os, pathlib, re
file = pathlib.Path('/etc/olympra/paths.json')
stored = json.loads(file.read_text())['root'] if file.is_file() else None
root = os.environ.get('OLYMPRA_ROOT', stored or '/srv/olympra')
if not isinstance(root, str) or not re.fullmatch(r'/srv/[A-Za-z0-9][A-Za-z0-9._/-]{0,180}', root) or any(p in ('', '.', '..') for p in root[1:].split('/')):
    raise SystemExit('OLYMPRA_ROOT moet een absoluut pad onder /srv zijn, zonder relatieve delen of shelltekens.')
if stored and root != stored:
    raise SystemExit('OLYMPRA_ROOT is al vastgelegd. Gebruik een gecontroleerde datamigratie om dit te wijzigen.')
if str(pathlib.Path(root).resolve()) != root:
    raise SystemExit('OLYMPRA_ROOT mag geen symlink naar een andere locatie zijn.')
print(root)
PY
)
install -d -m 755 "$layout_root"
install -d -m 711 "$layout_root/storage"
install -d -m 700 "$layout_root/ssh" "$layout_root/stacks"
for layout_environment in test acceptatie productie; do
  install -d -m 700 "$layout_root/stacks/$layout_environment"
done
layout_alias() {
  local layout_source=$1 layout_destination=$2
  if [[ -L $layout_source ]]; then
    [[ $(readlink -f -- "$layout_source") == "$layout_destination" ]] || { echo "Bestaande alias $layout_source heeft een andere bestemming; geen automatische overname." >&2; exit 1; }
  elif [[ -e $layout_source ]]; then
    [[ -d $layout_source ]] || { echo "Bestaand pad $layout_source is geen map." >&2; exit 1; }
    echo "Bestaande map blijft behouden: $layout_source"
    return
  fi
  install -d -m 700 "$layout_destination"
  if [[ ! -L $layout_source ]]; then ln -s -- "$layout_destination" "$layout_source"; fi
}
layout_alias /opt/olympra "$layout_root"
layout_alias /var/lib/olympra "$layout_root/storage/olympra"
layout_alias /var/lib/olympra-coolify "$layout_root/storage/coolify"
install -d -m 755 /etc/olympra
OLYMPRA_LAYOUT_ROOT="$layout_root" python3 - <<'PY'
import json, os, pathlib
root = os.environ['OLYMPRA_LAYOUT_ROOT']
data = dict(root=root, application=str(pathlib.Path('/opt/olympra').resolve()),
            storage=str(pathlib.Path('/var/lib/olympra').resolve()), coolifyStorage=str(pathlib.Path('/var/lib/olympra-coolify').resolve()),
            ssh=str(pathlib.Path('/var/lib/olympra/.ssh').resolve()), stacks=root+'/stacks')
file = pathlib.Path('/etc/olympra/paths.json')
temporary = file.with_suffix('.pending')
temporary.write_text(json.dumps(data, indent=2)+'\n')
temporary.chmod(0o644)
temporary.replace(file)
PY
