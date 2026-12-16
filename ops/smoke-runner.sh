#!/usr/bin/env bash
set -euo pipefail
image=${1:-localhost/nuqta-runner:1}
tmp=$(mktemp -d)
trap 'rm -rf -- "$tmp"' EXIT
mkdir -p "$tmp/web" "$tmp/python"
printf '<!doctype html><title>Smoke</title>\n' > "$tmp/web/index.html"
printf "require('node:test')('runner', () => require('node:assert').strictEqual(2 + 2, 4));\n" > "$tmp/web/smoke.test.cjs"
printf 'import unittest\n\nclass Smoke(unittest.TestCase):\n    def test_runner(self):\n        self.assertEqual(2 + 2, 4)\n' > "$tmp/python/test_smoke.py"
for kind in web python; do
  podman run --rm --pull=never --network=none --http-proxy=false --userns=keep-id \
    --read-only --read-only-tmpfs=false --cap-drop=all --security-opt=no-new-privileges --log-driver=none \
    --memory=384m --memory-swap=384m --pids-limit=160 --cpus=1 \
    --tmpfs /tmp:rw,nosuid,nodev,noexec,mode=1777,size=96m --volume "$tmp/$kind:/input:ro" "$image" "$kind"
done
