set -euo pipefail
u=$(id -u olympra-apps)
d() { runuser -u olympra-apps -- env DOCKER_HOST=unix:///run/user/$u/docker.sock docker "$@"; }
pg() { d exec olympra-central-postgres psql -XqAt -U postgres -v ON_ERROR_STOP=1 "$@"; }
exec 9>/var/lib/olympra-central-pg/.stack-readers.lock
flock -w 5 9
hba=/var/lib/olympra-central-pg/runtime/pg_hba.conf
[[ -f $hba && ! -L $hba ]]
[[ $(d exec olympra-central-postgres psql -XAt -U postgres -d DATABASENAME -c 'SELECT pg_get_userbyid(datdba) FROM pg_database WHERE datname=current_database()') == OWNERNAME ]]
backup=$(mktemp "${hba}.backup.XXXXXX")
next=$(mktemp "${hba}.next.XXXXXX")
cp -p "$hba" "$backup"
success=0
cleanup() {
 if [[ $success == 0 ]]; then
   pg -d postgres -c 'ALTER ROLE READERNAME NOLOGIN' >/dev/null 2>&1 || true
   mv -f "$backup" "$hba"
   pg -d postgres -c 'SELECT pg_reload_conf()' >/dev/null 2>&1 || true
 fi
 rm -f "$backup" "$next"
}
trap cleanup EXIT
if ! grep -Fq 'olympra reader READERNAME' "$hba"; then
 { printf '%s\n' '# olympra reader READERNAME' 'hostssl DATABASENAME READERNAME all scram-sha-256' 'host all READERNAME all reject'; cat "$hba"; } > "$next"
 chmod --reference="$hba" "$next"
 chown --reference="$hba" "$next"
 mv -f "$next" "$hba"
fi
[[ $(pg -d postgres -c 'SELECT count(*) FROM pg_hba_file_rules WHERE error IS NOT NULL') == 0 ]]
[[ $(pg -d postgres -c 'SELECT pg_reload_conf()') == t ]]
d exec -i olympra-central-postgres psql -XqAt -U postgres -v ON_ERROR_STOP=1 -d DATABASENAME <<'SQL'
BEGIN;
SELECT 'CREATE ROLE READERNAME NOLOGIN' WHERE NOT EXISTS(SELECT FROM pg_roles WHERE rolname='READERNAME') \gexec
GRANT CONNECT ON DATABASE DATABASENAME TO READERNAME;
GRANT USAGE ON SCHEMA public TO READERNAME;
GRANT SELECT ON ALL TABLES IN SCHEMA public TO READERNAME;
DO $check$
BEGIN
 IF has_database_privilege('READERNAME', current_database(), 'CREATE,TEMP')
 OR EXISTS(SELECT FROM pg_namespace WHERE nspname NOT LIKE 'pg_%' AND has_schema_privilege('READERNAME',oid,'CREATE'))
 OR EXISTS(SELECT FROM pg_class c JOIN pg_namespace n ON n.oid=c.relnamespace WHERE n.nspname NOT LIKE 'pg_%' AND n.nspname <> 'information_schema' AND c.relkind IN ('r','p','v','m','f') AND has_table_privilege('READERNAME',c.oid,'INSERT,UPDATE,DELETE,TRUNCATE,TRIGGER'))
 OR EXISTS(SELECT FROM pg_proc f JOIN pg_namespace n ON n.oid=f.pronamespace WHERE n.nspname NOT LIKE 'pg_%' AND f.prosecdef AND has_schema_privilege('READERNAME',n.oid,'USAGE') AND has_function_privilege('READERNAME',f.oid,'EXECUTE'))
 THEN RAISE EXCEPTION 'reader has unsafe privileges'; END IF;
END
$check$;
ALTER ROLE READERNAME LOGIN PASSWORD 'READERPASS';
COMMIT;
SQL
d exec -i olympra-pgadmin /venv/bin/python3 - <<'PY'
import base64
import json
import os
import pathlib
import sqlite3
import subprocess
import sys
import tempfile
from types import SimpleNamespace
import psycopg
from psycopg import sql
kwargs=dict(host="DATABASEHOST", port=DATABASEPORT, user="READERNAME", password="READERPASS", sslmode="require", connect_timeout=5)
with psycopg.connect(dbname="DATABASENAME", **kwargs) as c:
    with c.cursor() as cur:
        cur.execute("SELECT tablename FROM pg_tables WHERE schemaname='public' ORDER BY tablename LIMIT 1")
        table=sql.Identifier("public",cur.fetchone()[0])
        cur.execute(sql.SQL("SELECT 1 FROM {} LIMIT 1").format(table))
        try:
            cur.execute(sql.SQL("DELETE FROM {} WHERE false").format(table))
            raise RuntimeError("write unexpectedly permitted")
        except psycopg.errors.InsufficientPrivilege:
            c.rollback()
    print("TLS login and SELECT succeeded; DELETE denied")
try:
    with psycopg.connect(dbname="postgres", **kwargs):
        raise RuntimeError("other database unexpectedly accessible")
except psycopg.OperationalError:
    print("Other database denied")

sys.path.insert(0, "/pgadmin4")
import config
from pgadmin.utils.paths import get_storage_directory

email = base64.b64decode("PGADMINACCOUNT", validate=True).decode()
storage = pathlib.Path(get_storage_directory(SimpleNamespace(username=email)))
assert storage.parent.resolve() == pathlib.Path(config.STORAGE_DIR).resolve() and not storage.is_symlink()
storage.mkdir(mode=0o700, exist_ok=True)
passfile = storage / "READERNAME.pgpass"
with tempfile.NamedTemporaryFile(mode="w", dir=storage, delete=False) as f:
    print("DATABASEHOST:DATABASEPORT:DATABASENAME:READERNAME:READERPASS", file=f)
os.replace(f.name, passfile)
with psycopg.connect(host="DATABASEHOST", port=DATABASEPORT, user="READERNAME", dbname="DATABASENAME",
                     passfile=str(passfile), sslmode="require", connect_timeout=5):
    pass
with sqlite3.connect("file:" + config.SQLITE_PATH + "?mode=ro", uri=True) as db:
    registered = db.execute('SELECT 1 FROM server JOIN "user" ON server.user_id = "user".id '
                            'WHERE "user".username = ? AND server.username = ? AND server.maintenance_db = ?',
                            (email, "READERNAME", "DATABASENAME")).fetchone()
if not registered:
    with tempfile.NamedTemporaryFile(mode="w") as f:
        json.dump({"Servers": {"1": {"Name": STACKDISPLAYNAME, "Group": "Servers", "Host": "DATABASEHOST",
                     "Port": DATABASEPORT, "MaintenanceDB": "DATABASENAME", "Username": "READERNAME",
                     "SSLMode": "require", "PassFile": "/" + passfile.name,
                     "DBRestriction": "DATABASENAME", "DBRestrictionType": "databases"}}}, f)
        f.flush()
        subprocess.run([sys.executable, "/pgadmin4/setup.py", "load-servers", f.name, "--user", email],
                       check=True, stdout=subprocess.DEVNULL)
PY
success=1
