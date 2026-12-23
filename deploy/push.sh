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

# Never step on someone else's change (user, 2026-12-23): the server must hold
# exactly what we deployed last (its REVISION). Anything changed, added or
# removed there since stops the push; FORCE=1 deploys anyway.
DEPLOYED="$(ssh "$HOST" "sudo -n cat '$DIR/REVISION' 2>/dev/null" || true)"
EXCLUDES=(--exclude='/.env' --exclude='/backend/.env' --exclude='/backend/vendor/' --exclude='/backend/storage/' --exclude='/backend/bootstrap/cache/' --exclude='/backend/node_modules/')
if [ -n "$DEPLOYED" ] && git -C "$REPO" cat-file -e "$DEPLOYED^{commit}" 2>/dev/null; then
  LAST="$(mktemp -d)"; trap 'rm -rf "$TMP" "$LAST"' EXIT
  git -C "$REPO" archive "$DEPLOYED" | tar -x -C "$LAST"
  echo "$DEPLOYED" > "$LAST/REVISION"
  DRIFT="$(rsync -nrc --delete --itemize-changes --rsync-path="sudo -n rsync" "${EXCLUDES[@]}" "$HOST:$DIR/" "$LAST/" | grep -v '^\.d' || true)"
  if [ -n "$DRIFT" ] && [ "${FORCE:-}" != "1" ]; then
    echo "STOPPED: $HOST:$DIR has changed since $DEPLOYED was deployed:" >&2
    echo "$DRIFT" | sed 's/^/  /' >&2
    echo "Bring those changes into the repo first (or FORCE=1 to overwrite them)." >&2
    exit 1
  fi
elif [ "${FORCE:-}" != "1" ]; then
  echo "STOPPED: $HOST:$DIR has no REVISION we know ('$DEPLOYED'), so its changes can't be checked. FORCE=1 to deploy anyway." >&2
  exit 1
fi

rsync -az --delete --rsync-path="sudo -n rsync" \
  --filter='P /.env' --filter='P /backend/.env' --filter='P /backend/vendor/' \
  --filter='P /backend/storage/**' --filter='P /backend/bootstrap/cache/*.php' \
  "$TMP/" "$HOST:$DIR/"
ssh "$HOST" "cd '$DIR' && sudo -n deploy/backup.sh && sudo -n deploy/deploy.sh"
