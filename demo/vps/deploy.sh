#!/bin/sh
# Auto-deploy for the VPS (copy at /opt/snappdf/deploy.sh). Cron runs it every 5 minutes;
# it rebuilds only when origin/master has a new commit. Pass --force to rebuild anyway.
set -eu
cd "$(dirname "$0")"
git -C src fetch -q origin master
if [ "$(git -C src rev-parse HEAD)" = "$(git -C src rev-parse origin/master)" ] && [ "${1:-}" != "--force" ]; then
    exit 0
fi
git -C src reset -q --hard origin/master
docker compose -f compose.yml up -d --build
docker image prune -f > /dev/null
echo "$(date -u +%FT%TZ) deployed $(git -C src rev-parse --short HEAD)"
