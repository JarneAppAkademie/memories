#!/bin/bash

# Build this fork and install it into a Nextcloud AIO container.
# Run on the Docker host from a checkout of this repo (only git + docker needed):
#   scripts/deploy-aio.sh [container]   (default: nextcloud-aio-nextcloud)
#
# The installed app is backed up next to this repo before it is replaced.
# Rollback:
#   docker exec <container> rm -rf /var/www/html/custom_apps/memories
#   docker cp <backup-dir> <container>:/var/www/html/custom_apps/memories
#   docker exec <container> chown -R www-data:www-data /var/www/html/custom_apps/memories

set -euo pipefail

NC="${1:-nextcloud-aio-nextcloud}"
APP=/var/www/html/custom_apps/memories
STAGE=/var/www/html/.memories-deploy
SRC="$(cd "$(dirname "$0")/.." && pwd)"
BACKUP="$(dirname "$SRC")/memories-backup-$(date +%Y%m%d-%H%M%S)"
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT
DIST="$TMP/memories"
# Build as the invoking user even under sudo, so repo files never end up root-owned
OWNER="${SUDO_UID:-$(id -u)}:${SUDO_GID:-$(id -g)}"
chown "$OWNER" "$TMP"

occ() { docker exec --user www-data "$NC" php occ "$@"; }

echo "==> Building frontend"
# --init makes Ctrl+C stop the container; --name blocks a second concurrent build
docker run --rm --init --name memories-build-js -v "$SRC":/app -w /app -e HOME=/tmp -u "$OWNER" \
    -e MEMORIES_WEB_PATH=/custom_apps/memories node:24 \
    sh -c "rm -rf js && npm ci --no-audit --no-fund && npm run build"

echo "==> Building go-vod"
docker run --rm --init --name memories-build-go -v "$SRC/go-vod":/src -v "$TMP":/out -w /src -u "$OWNER" \
    -e HOME=/tmp -e GOCACHE=/tmp/go-cache -e GOPATH=/tmp/go -e CGO_ENABLED=0 -e GOOS=linux -e GOARCH=amd64 golang:1.27 \
    sh -c "go test ./ffmpeg/ && go build -buildvcs=false -ldflags='-s -w' -o /out/go-vod-amd64"

# exiftool must match BinExt::EXIFTOOL_VER; the installed app's bin-ext may use another layout
EXIFTOOL_VER=$(grep -o "EXIFTOOL_VER = '[^']*" "$SRC/lib/Service/BinExt.php" | cut -d"'" -f2)
# The checksum catches changed file names at the same version
BIN_EXT="$EXIFTOOL_VER $(cksum < "$SRC/scripts/get-bin-ext.sh")"
if [ "$(cat "$SRC/bin-ext/.exiftool-ver" 2>/dev/null)" != "$BIN_EXT" ]; then
    echo "==> Fetching exiftool $EXIFTOOL_VER"
    docker run --rm --init --name memories-bin-ext -v "$SRC":/app -w /app -u "$OWNER" php:8-cli-alpine \
        sh scripts/get-bin-ext.sh
    echo "$BIN_EXT" > "$SRC/bin-ext/.exiftool-ver"
    chown "$OWNER" "$SRC/bin-ext/.exiftool-ver"
fi

echo "==> Backing up installed app to $BACKUP"
docker cp "$NC:$APP" "$BACKUP"

fork=$(grep -o '<version>[^<]*' "$SRC/appinfo/info.xml" | cut -d'>' -f2)
mkdir -p "$DIST"
cp -R "$SRC"/{appinfo,l10n,img,js,lib,templates,bin-ext,COPYING} "$SRC"/exiftest* "$DIST/"
cp "$TMP/go-vod-amd64" "$DIST/bin-ext/go-vod-amd64"

echo "==> Installing fork $fork into $NC"
# Stage outside the apps dir, then swap, so a failed copy leaves the old app in place
docker exec "$NC" rm -rf "$STAGE" "$STAGE.old"
docker cp "$DIST" "$NC:$STAGE"
docker exec "$NC" chown -R www-data:www-data "$STAGE"
occ maintenance:mode --on
trap 'occ maintenance:mode --off; rm -rf "$TMP"' EXIT
docker exec "$NC" sh -c "mv '$APP' '$STAGE.old' && mv '$STAGE' '$APP' || { [ -d '$APP' ] || mv '$STAGE.old' '$APP'; exit 1; }"
docker exec "$NC" rm -rf "$STAGE.old"
# Drop Memories' cached go-vod copy and stop the running one; it restarts on demand
docker exec "$NC" find /tmp -maxdepth 1 -type f -name 'go-vod-*' -delete
docker exec "$NC" pkill -f go-vod- || true
# Drop cached exiftool copies and the saved path; repair re-detects the bundled binary
docker exec "$NC" find /tmp -maxdepth 1 \( -name 'eperl-*' -o -name 'exiftool-*' \) -exec rm -rf {} +
occ config:system:delete memories.exiftool
occ config:system:delete memories.exiftool_no_local
trap 'rm -rf "$TMP"' EXIT
occ maintenance:mode --off
occ upgrade # refuses to run in maintenance mode
occ maintenance:repair
# Script URLs only change with the app version, which is pinned; bump Nextcloud's
# cachebuster or browsers and the service worker keep the previous frontend
BUSTER="$(occ config:app:get theming cachebuster --default-value=0)"
occ config:app:set theming cachebuster --value="$((BUSTER + 1))"
# Routes are cached in APCu keyed on app versions; restart PHP so new routes apply
echo "==> Restarting $NC"
docker restart "$NC" >/dev/null

echo "==> Done. Backup of the previous app: $BACKUP"
