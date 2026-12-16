#!/usr/bin/env bash
set -euo pipefail

if [[ $EUID -ne 0 || $# -ne 2 ]]; then echo 'Usage: sudo deploy.sh DOMAIN EMAIL' >&2; exit 1; fi
domain=$1
email=$2
if [[ ! $domain =~ ^([a-z0-9]([a-z0-9-]*[a-z0-9])?\.)+[a-z]{2,63}$ ]]; then
    echo 'A valid lowercase DNS hostname is required.' >&2; exit 1
fi
env_file=/etc/nuqta/nuqta.env
grep -Eq '^ADMIN_PASSWORD=[A-Za-z0-9_-]{24,}$' "$env_file" || { echo 'Set a 24+ character URL-safe ADMIN_PASSWORD.' >&2; exit 1; }
grep -Fxq "PUBLIC_ORIGIN=https://$domain" "$env_file" || { echo "Set PUBLIC_ORIGIN=https://$domain." >&2; exit 1; }
site=/etc/nginx/sites-available/nuqta
if [[ ! -e $site ]]; then
    sed "s/__DOMAIN__/$domain/g" /opt/nuqta/ops/nginx.conf > "$site"
elif ! grep -Fq "server_name $domain;" "$site"; then
    echo 'Existing NUQTA Nginx configuration has a different hostname.' >&2; exit 1
fi
ln -sfn "$site" /etc/nginx/sites-enabled/nuqta
nginx -t
systemctl enable --now nginx
systemctl reload nginx
certbot --nginx --redirect --keep-until-expiring --non-interactive --agree-tos --email "$email" -d "$domain"
systemctl enable --now nuqta-web.service nuqta-worker.service nuqta-backup.timer
systemctl restart nuqta-web.service nuqta-worker.service
for attempt in {1..15}; do
    if curl --fail --silent "https://$domain/healthz"; then printf '\n'; exit 0; fi
    sleep 2
done
echo 'HTTPS health check failed; inspect systemctl status and journalctl.' >&2
exit 1
