#!/bin/sh
# Auto-deploy (copy at /opt/snappdf/deploy.sh, cron every 5 minutes as root): rebuilds only when
# origin/master has a new commit. Pass --force to redeploy anyway.
set -eu
cd "$(dirname "$0")"
git -C src fetch -q origin master
if [ "$(git -C src rev-parse HEAD)" = "$(git -C src rev-parse origin/master)" ] && [ "${1:-}" != "--force" ]; then
    exit 0
fi
git -C src reset -q --hard origin/master
COMPOSER_ALLOW_SUPERUSER=1 composer install -q -d src --no-dev --no-interaction --no-progress --optimize-autoloader
systemctl restart snappdf
sleep 2
code=$(curl -s -o /dev/null -w '%{http_code}' -X POST http://127.0.0.1:8096/api/pdf -H 'Content-Type: application/json' -d '{}')
echo "$(date -u +%FT%TZ) deployed $(git -C src rev-parse --short HEAD), api answered $code (401 expected)"
