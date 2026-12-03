#!/usr/bin/env bash
# Deploys the latest main branch of hofros-ws (Hofros API) on the server.
# Called by GitHub Actions over SSH (see .github/workflows/deploy.yml); can also be run by hand:
#   bash /srv/hofros/hofros-ws/scripts/deploy.sh
set -euo pipefail

# Everything runs inside main(): bash reads the whole function before starting, so the
# git reset below can safely replace this file while it runs.
main() {

  APP_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
  BRANCH="${DEPLOY_BRANCH:-main}"
  PHP="${PHP_BIN:-php}"
  PHP_FPM="${PHP_FPM_SERVICE:-php8.4-fpm}"
  cd "$APP_DIR"

  # Files created during the deploy stay writable for PHP-FPM (www-data group).
  umask 002

  # One deploy at a time.
  exec 9>"$APP_DIR/storage/deploy.lock"
  flock -n 9 || { echo "Another deploy is running."; exit 1; }

  step() { printf '\n==> %s\n' "$*"; }

  step "Fetching $BRANCH"
  git fetch --prune origin "$BRANCH"
  OLD_REV="$(git rev-parse HEAD)"
  git reset --hard "origin/$BRANCH"
  NEW_REV="$(git rev-parse HEAD)"
  echo "    $OLD_REV -> $NEW_REV"

  step "Installing dependencies"
  composer install --no-dev --prefer-dist --optimize-autoloader --no-interaction --no-progress

  step "Maintenance mode"
  "$PHP" artisan down --retry=15 || true
  trap '"$PHP" artisan up >/dev/null 2>&1 || true' EXIT

  step "Migrating"
  "$PHP" artisan migrate --force

  # Uploaded unit photos and website hero images live on the public disk.
  if [[ ! -e public/storage ]]; then
    step "Linking public storage"
    "$PHP" artisan storage:link
  fi

  step "Caching config, routes and views"
  "$PHP" artisan optimize:clear >/dev/null
  "$PHP" artisan config:cache
  "$PHP" artisan event:cache
  "$PHP" artisan route:cache
  "$PHP" artisan view:cache

  step "Going live"
  "$PHP" artisan up
  trap - EXIT

  step "Restarting queue workers"
  # Harmless when no worker runs; a worker started later (QUEUE_CONNECTION=database) reloads on the new code.
  "$PHP" artisan queue:restart

  step "Reloading PHP-FPM (clears opcache)"
  # Allowed without a password by /etc/sudoers.d/intranet-deploy; skipped if not.
  sudo -n systemctl reload "$PHP_FPM" 2>/dev/null || echo "    skipped (no sudo rule for systemctl reload $PHP_FPM)"

  printf '\nDeployed %s\n' "$(git log -1 --format='%h %s')"
}

main "$@"
exit $?
