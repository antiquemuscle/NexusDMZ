#!/bin/bash
# From a workstation: copy the committed code (HEAD) to a server and deploy.
#   deploy/push.sh aisa /var/www/nexusdmz.lexainova.com
# Only committed files go; the server's .env, backend/.env, storage and
# vendor stay. Needs passwordless sudo on the server.
set -euo pipefail
HOST="${1:?host}"; DIR="${2:?directory on the server}"
REPO="$(cd "$(dirname "$0")/.." && pwd)"
TMP="$(mktemp -d)"; trap 'rm -rf "$TMP"' EXIT
git -C "$REPO" archive HEAD | tar -x -C "$TMP"
git -C "$REPO" rev-parse --short HEAD > "$TMP/REVISION"
rsync -az --delete --rsync-path="sudo -n rsync" \
  --exclude=/.env --exclude=/backend/.env --exclude=/backend/storage/ --exclude=/backend/vendor/ \
  --exclude=/backend/bootstrap/cache/*.php \
  "$TMP/" "$HOST:$DIR/"
ssh "$HOST" "cd '$DIR' && sudo -n deploy/backup.sh && sudo -n deploy/deploy.sh"
