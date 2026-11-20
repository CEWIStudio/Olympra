set -Eeuo pipefail
umask 077
export OLYMPRA_AUTOMATION_KEY
python3 - <<'PY'
import base64, hashlib, os, pathlib, pwd, re, subprocess
key = base64.b64decode(os.environ['OLYMPRA_AUTOMATION_KEY']).decode().strip()
if not re.fullmatch(r'ssh-ed25519 [A-Za-z0-9+/=]+(?: [^\r\n]*)?', key): raise RuntimeError('Invalid automation public key')
name = 'olympra-automation'
marker = pathlib.Path('/var/lib/olympra-automation.owner')
fingerprint = hashlib.sha256(' '.join(key.split()[:2]).encode()).hexdigest()
try:
    account = pwd.getpwnam(name)
    if not marker.is_file() or marker.is_symlink() or marker.read_text() != fingerprint:
        raise RuntimeError('Existing automation account belongs to another installation')
except KeyError:
    subprocess.run(['useradd', '--create-home', '--shell', '/bin/bash', name], check=True)
    marker.write_text(fingerprint)
    marker.chmod(0o600)
subprocess.run(['passwd', '-l', name], check=True)
for file, content, mode in [
    ('/etc/ssh/olympra-automation-key', 'restrict '+key+'\n', 0o644),
    ('/etc/sudoers.d/olympra-automation', name+' ALL=(ALL:ALL) NOPASSWD: ALL\n', 0o440),
    ('/etc/ssh/sshd_config.d/01-olympra-automation.conf', 'Match User olympra-automation\n    AuthorizedKeysFile /etc/ssh/olympra-automation-key\n    AuthenticationMethods publickey\n    AuthorizedKeysCommand none\n    PasswordAuthentication no\n    KbdInteractiveAuthentication no\n    PermitUserRC no\nMatch all\n', 0o644),
]:
    path = pathlib.Path(file)
    if path.is_symlink(): raise RuntimeError('Unsafe automation path')
    path.write_text(content)
    path.chmod(mode)
subprocess.run(['/usr/sbin/visudo', '-cf', '/etc/sudoers.d/olympra-automation'], check=True)
if pathlib.Path('/run/sshd').is_symlink(): raise RuntimeError('Unsafe sshd directory')
pathlib.Path('/run/sshd').mkdir(mode=0o755, exist_ok=True)
subprocess.run(['/usr/sbin/sshd', '-t'], check=True)
subprocess.run(['systemctl', 'reload', 'ssh'], check=True)
PY
