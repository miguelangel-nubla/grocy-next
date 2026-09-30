#!/usr/bin/env bash
# Stock QU change regression test against a real grocy-next container.
#   tests/qu_stock_change/run.sh                  # IMAGE (default grocy-next:test) as built
#   IMAGE=ghcr.io/...:main-abc MOUNT_MIGRATIONS=1 tests/qu_stock_change/run.sh
#       # quick local check: an existing image with this checkout's migrations mounted
set -euo pipefail

HERE="$(cd "$(dirname "$0")" && pwd)"
ROOT="$(cd "$HERE/../.." && pwd)"
IMAGE="${IMAGE:-grocy-next:test}"
NAME="grocy-qu-stock-change-$$"

args=(--rm -d --name "$NAME" --tmpfs /config -e PUID=1000 -e PGID=1000 -e TZ=UTC)
if [ "${MOUNT_MIGRATIONS:-0}" = 1 ]; then
  args+=(-v "$ROOT/grocy-source/migrations:/app/www/migrations:ro")
fi

cleanup() { docker rm -f "$NAME" >/dev/null 2>&1 || true; }
trap cleanup EXIT

docker run "${args[@]}" "$IMAGE" >/dev/null
# `/` runs the migrations; the first request on a cold start can redirect before the DB exists.
for _ in $(seq 1 60); do
  if docker exec "$NAME" sh -c 'curl -fsS -o /dev/null http://localhost/ && test -s /config/data/grocy.db' 2>/dev/null; then
    break
  fi
  sleep 2
done
docker exec "$NAME" sh -c 'curl -fsS -o /dev/null http://localhost/'

docker cp "$HERE/assertions.php" "$NAME:/tmp/assertions.php"
docker exec "$NAME" php /tmp/assertions.php
