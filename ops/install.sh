#!/usr/bin/env bash
set -euo pipefail

if [[ $EUID -ne 0 ]]; then echo 'Run with sudo.' >&2; exit 1; fi
source /etc/os-release
if [[ ${ID:-} != ubuntu || ${VERSION_ID%%.*} -lt 24 ]]; then
    echo 'Ubuntu 24.04 LTS or a newer Ubuntu release is required.' >&2
    exit 1
fi
repo=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd)
free_mb=$(df -Pm /var/lib | awk 'NR==2 {print $4}')
ram_mb=$(awk '/MemTotal:/ {print int($2/1024)}' /proc/meminfo)
printf 'CPU: %s | RAM: %s MB | Available storage: %s MB\n' "$(nproc)" "$ram_mb" "$free_mb"
df -h / /var/lib
if (( free_mb < 3500 || ram_mb < 700 )); then
    echo 'Install requires at least 3500 MB free and 700 MB RAM for core services and rootless builds.' >&2
    exit 1
fi

export DEBIAN_FRONTEND=noninteractive
apt-get update
apt-get install -y --no-install-recommends python3 python3-venv nginx certbot python3-certbot-nginx \
    podman uidmap fuse-overlayfs slirp4netns dbus-user-session logrotate ca-certificates curl rsync openssl
if ! getent passwd nuqta >/dev/null; then
    useradd --create-home --home-dir /var/lib/nuqta --shell /usr/sbin/nologin nuqta
fi
for subid in /etc/subuid /etc/subgid; do
    if ! awk -F: '$1=="nuqta" && $3>=65536 {found=1} END{exit !found}' "$subid"; then
        echo "NUQTA requires a free non-overlapping 65536-ID mapping in $subid. Use usermod --add-subuids/--add-subgids." >&2
        exit 1
    fi
done
install -d -o nuqta -g nuqta -m 0700 /var/lib/nuqta/data /var/lib/nuqta/backups
install -d -m 0755 /opt/nuqta /opt/nuqta/ops
install -d -m 0700 /etc/nuqta
rsync -a --chown=root:root --chmod=D755,F644 --exclude=__pycache__ "$repo/app/" /opt/nuqta/app/
rsync -a --chown=root:root --chmod=D755,F644 "$repo/ops/" /opt/nuqta/ops/
chmod 0755 /opt/nuqta/ops/*.sh
install -m 0644 "$repo/requirements.txt" /opt/nuqta/
python3 -m venv /opt/nuqta/.venv
/opt/nuqta/.venv/bin/pip install --disable-pip-version-check --no-cache-dir -r /opt/nuqta/requirements.txt
apt-get clean

if [[ ! -e /etc/nuqta/nuqta.env ]]; then
    install -m 0600 "$repo/.env.example" /etc/nuqta/nuqta.env
fi
loginctl enable-linger nuqta
service_uid=$(id -u nuqta)
systemctl start "user@${service_uid}.service"
runuser -u nuqta -- env HOME=/var/lib/nuqta XDG_RUNTIME_DIR="/run/user/$service_uid" \
    DBUS_SESSION_BUS_ADDRESS="unix:path=/run/user/$service_uid/bus" podman build --file /opt/nuqta/ops/Runnerfile --tag localhost/nuqta-runner:1 /opt/nuqta/ops
runuser -u nuqta -- env HOME=/var/lib/nuqta XDG_RUNTIME_DIR="/run/user/$service_uid" \
    DBUS_SESSION_BUS_ADDRESS="unix:path=/run/user/$service_uid/bus" /opt/nuqta/ops/smoke-runner.sh
install -m 0644 /opt/nuqta/ops/nuqta-{web,worker,backup}.service /etc/systemd/system/
install -m 0644 /opt/nuqta/ops/nuqta-backup.timer /etc/systemd/system/
install -d /etc/systemd/journald.conf.d
install -m 0644 /opt/nuqta/ops/nuqta-journal.conf /etc/systemd/journald.conf.d/80-nuqta.conf
systemctl daemon-reload
systemctl restart systemd-journald
echo 'Configure /etc/nuqta/nuqta.env, then run /opt/nuqta/ops/deploy.sh DOMAIN EMAIL.'
