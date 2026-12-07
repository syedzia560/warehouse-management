#!/usr/bin/env bash
set -euo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT"
for binary in php composer npm initdb pg_ctl; do
  if ! command -v "$binary" >/dev/null 2>&1; then
    printf 'Missing prerequisite: %s. See README.md.\n' "$binary" >&2
    exit 1
  fi
done
# This is a separate project cluster. Never modify or reset Homebrew's shared cluster.
RUNTIME="$ROOT/.runtime"
CLUSTER="$RUNTIME/postgres"
SOCKET="$RUNTIME/postgres-socket"
mkdir -p "$RUNTIME" "$SOCKET"
chmod 700 "$RUNTIME" "$SOCKET"
if [ ! -f "$CLUSTER/PG_VERSION" ]; then
  PASSWORD_FILE="$(mktemp "$RUNTIME/pg-password.XXXXXX")"
  trap 'if [ -n "${PASSWORD_FILE:-}" ]; then rm -f "$PASSWORD_FILE"; fi' EXIT
  chmod 600 "$PASSWORD_FILE"
  php -r 'echo bin2hex(random_bytes(32)), PHP_EOL;' > "$PASSWORD_FILE"
  initdb -D "$CLUSTER" --encoding=UTF8 --locale=C -U hides_local_admin \
    --auth-local=trust --auth-host=scram-sha-256 --pwfile="$PASSWORD_FILE"
  rm -f "$PASSWORD_FILE"
  PASSWORD_FILE=""
fi
if ! pg_ctl -D "$CLUSTER" status >/dev/null 2>&1; then
  pg_ctl -D "$CLUSTER" -l "$RUNTIME/postgres.log" \
    -o "-p 55432 -h 127.0.0.1 -k '$SOCKET'" -w start
fi
(cd backend && composer install --no-interaction --prefer-dist)
php scripts/configure-local.php "$SOCKET"
(cd backend && php artisan config:clear && php artisan migrate --seed --force && php artisan migrate:status)
set +e
php scripts/configure-local.php --has-owner
OWNER_STATUS=$?
set -e
if [ "$OWNER_STATUS" -eq 1 ]; then
  read -r -p 'Enter your real owner email address: ' OWNER_EMAIL
  (cd backend && php artisan hides:owner "$OWNER_EMAIL")
elif [ "$OWNER_STATUS" -ne 0 ]; then
  printf 'Could not verify the owner account. Setup stopped.\n' >&2
  exit "$OWNER_STATUS"
else
  printf 'Existing user accounts preserved.\n'
fi
(cd frontend && npm ci && npm run build)
printf '\nDatabase migrations and setup completed. No sample business data was inserted.\n'
printf 'Frontend: http://127.0.0.1:5173\n'
printf '\nStart Laravel in a terminal:\n  cd %q/backend && php artisan serve --host=127.0.0.1 --port=8000\n' "$ROOT"
printf '\nIf the frontend is not already running, start it in another terminal:\n  cd %q/frontend && npm run dev\n' "$ROOT"
