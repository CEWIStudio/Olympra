set -Eeuo pipefail
umask 077
exec > /var/log/olympra-bootstrap.log 2>&1
export DEBIAN_FRONTEND=noninteractive
if command -v cloud-init >/dev/null; then
  result=0
  cloud-init status --wait || result=$?
  [[ $result -eq 0 || $result -eq 2 ]]
fi
. /etc/os-release
[[ $ID == debian || $ID == ubuntu ]]
[[ $(dpkg --print-architecture) == amd64 ]]
# Resume an interrupted package transaction before asking apt to install more.
dpkg --configure -a
apt-get update
apt-get install -y ca-certificates curl openssh-server python3 sudo uidmap dbus-user-session slirp4netns fuse-overlayfs qemu-guest-agent
install -d -m 755 /etc/apt/keyrings /usr/local/libexec /etc/ssh/sshd_config.d
curl --fail --silent --show-error --location --proto '=https' "https://download.docker.com/linux/$ID/gpg" -o /etc/apt/keyrings/olympra-docker.asc
chmod 644 /etc/apt/keyrings/olympra-docker.asc
printf 'deb [arch=amd64 signed-by=/etc/apt/keyrings/olympra-docker.asc] https://download.docker.com/linux/%s %s stable\n' "$ID" "$VERSION_CODENAME" > /etc/apt/sources.list.d/olympra-docker.list
apt-get update
apt-get install -y docker-ce docker-ce-cli docker-ce-rootless-extras docker-buildx-plugin
systemctl disable --now docker.service docker.socket
id olympra-apps >/dev/null 2>&1 || useradd --create-home --shell /bin/bash olympra-apps
passwd -l olympra-apps
deploy_uid=$(id -u olympra-apps)
loginctl enable-linger olympra-apps
systemctl start "user@${deploy_uid}.service"
if ! runuser -u olympra-apps -- env DOCKER_HOST="unix:///run/user/$deploy_uid/docker.sock" docker info >/dev/null 2>&1; then
  runuser -u olympra-apps -- env XDG_RUNTIME_DIR="/run/user/$deploy_uid" DBUS_SESSION_BUS_ADDRESS="unix:path=/run/user/$deploy_uid/bus" dockerd-rootless-setuptool.sh install
fi
runuser -u olympra-apps -- env DOCKER_HOST="unix:///run/user/$deploy_uid/docker.sock" docker info >/dev/null
export OLYMPRA_CONFIG OLYMPRA_TARGET
python3 - <<'PY'
import base64, json, os, pathlib, re, subprocess, pwd
config = json.loads(base64.b64decode(os.environ['OLYMPRA_CONFIG']))
if config.get('vmRoot'):
    layout = pathlib.Path('/usr/local/libexec/olympra-guest-layout')
    assert not layout.is_symlink()
    layout.write_bytes(base64.b64decode(config['layoutHelper'], validate=True))
    layout.chmod(0o755)
    subprocess.run(['/usr/bin/python3', str(layout), config['vmRoot']], check=True)
target = pathlib.Path('/usr/local/libexec/olympra-target')
target.write_bytes(base64.b64decode(os.environ['OLYMPRA_TARGET']))
target.chmod(0o755)
public_key = config['publicKey']
assert re.fullmatch(r'ssh-ed25519 [A-Za-z0-9+/=]+(?: [^\r\n]*)?', public_key)
ssh = pathlib.Path('/home/olympra-apps/.ssh')
ssh.mkdir(mode=0o700, exist_ok=True)
authorized = ssh / 'authorized_keys'
authorized.write_text('command="/usr/local/libexec/olympra-target",restrict '+public_key+'\n')
authorized.chmod(0o600)
owner = pwd.getpwnam('olympra-apps')
for path in (ssh, authorized): os.chown(path, owner.pw_uid, owner.pw_gid)
for user in config['users']:
    name = user['name']
    assert re.fullmatch(r'[a-z_][a-z0-9_-]{0,30}', name)
    assert name not in ['root', 'olympra-apps', 'olympra-bootstrap', 'olympra', 'daemon', 'nobody', 'www-data']
    assert user['publicKeys'] and all(re.fullmatch(r'(ssh-ed25519|ssh-rsa|ecdsa-sha2-nistp(256|384|521)) [A-Za-z0-9+/=]+(?: [^\r\n]*)?', key) for key in user['publicKeys'])
    subprocess.run(['useradd', '--create-home', '--shell', '/bin/bash', name], check=True)
    subprocess.run(['passwd', '-l', name], check=True)
    account = pwd.getpwnam(name)
    directory = pathlib.Path(account.pw_dir) / '.ssh'
    directory.mkdir(mode=0o700, exist_ok=True)
    keys = directory / 'authorized_keys'
    keys.write_text('\n'.join(user['publicKeys'])+'\n')
    keys.chmod(0o600)
    for path in (directory, keys): os.chown(path, account.pw_uid, account.pw_gid)
    if user.get('sudo'):
        grant = pathlib.Path('/etc/sudoers.d/olympra-'+name)
        grant.write_text(name+' ALL=(ALL:ALL) NOPASSWD: ALL\n')
        grant.chmod(0o440)
        subprocess.run(['/usr/sbin/visudo', '-cf', str(grant)], check=True)
PY
if id olympra-bootstrap >/dev/null 2>&1; then
  rm -f /home/olympra-bootstrap/.ssh/authorized_keys
  usermod --shell /usr/sbin/nologin olympra-bootstrap
  passwd -l olympra-bootstrap
fi
printf 'PasswordAuthentication no\nKbdInteractiveAuthentication no\nPubkeyAuthentication yes\nPermitRootLogin no\n' > /etc/ssh/sshd_config.d/00-olympra.conf
test ! -L /run/sshd
install -d -m 755 /run/sshd
/usr/sbin/sshd -t
/usr/sbin/sshd -T | grep -x 'passwordauthentication no' >/dev/null
/usr/sbin/sshd -T | grep -x 'permitrootlogin no' >/dev/null
systemctl enable --now ssh
systemctl start qemu-guest-agent
systemctl reload ssh
