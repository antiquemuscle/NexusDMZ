#!/bin/bash
# From a workstation: copy the committed code (HEAD) to a server and deploy.
#   deploy/push.sh aisa /var/www/nexusdmz.lexainova.com
# Only committed files go (storage's folder skeleton included); the server's
# .env, backend/.env, vendor and whatever the app wrote in storage are kept.
# Needs passwordless sudo on the server.
set -euo pipefail
HOST="${1:?host}"; DIR="${2:?directory on the server}"
REPO="$(cd "$(dirname "$0")/.." && pwd)"
TMP="$(mktemp -d)"; trap 'rm -rf "$TMP"' EXIT
git -C "$REPO" archive HEAD | tar -x -C "$TMP"
git -C "$REPO" rev-parse --short HEAD > "$TMP/REVISION"
rsync -az --delete --rsync-path="sudo -n rsync" \
  --filter='P /.env' --filter='P /backend/.env' --filter='P /backend/vendor/' \
  --filter='P /backend/storage/**' --filter='P /backend/bootstrap/cache/*.php' \
  "$TMP/" "$HOST:$DIR/"
ssh "$HOST" "cd '$DIR' && sudo -n deploy/backup.sh && sudo -n deploy/deploy.sh"
