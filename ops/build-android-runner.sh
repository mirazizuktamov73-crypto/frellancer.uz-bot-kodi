#!/usr/bin/env bash
set -euo pipefail
if [[ $EUID -ne 0 || ${1:-} != --accept-android-sdk-licenses ]]; then
    echo 'Usage: sudo build-android-runner.sh --accept-android-sdk-licenses' >&2
    exit 1
fi
disk=$(df -Pm /var/lib/nuqta | awk 'NR==2 {print $4}')
ram=$(awk '/MemTotal:/ {print int($2/1024)}' /proc/meminfo)
printf 'Available storage: %s MB | RAM: %s MB\n' "$disk" "$ram"
if (( disk < 6500 || ram < 1900 )) || [[ $(uname -m) != x86_64 ]]; then
    echo 'Android runner requires x86_64, 6500 MB free and about 2 GiB RAM.' >&2
    exit 1
fi
runuser -u nuqta -- env HOME=/var/lib/nuqta XDG_RUNTIME_DIR="/run/user/$(id -u nuqta)" \
    DBUS_SESSION_BUS_ADDRESS="unix:path=/run/user/$(id -u nuqta)/bus" podman build --file /opt/nuqta/ops/AndroidRunnerfile --tag localhost/nuqta-android:1 /opt/nuqta/ops
echo 'Set ANDROID_RUNNER_IMAGE=localhost/nuqta-android:1 and restart nuqta-worker and nuqta-web.'
