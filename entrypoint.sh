#!/bin/bash
set -euo pipefail

APP_ROOT="/var/www/html"
cd "$APP_ROOT"

ensure_dir() {
    mkdir -p "$@"
    chown -R www-data:www-data "$@" 2>/dev/null || true
}

if [[ -f "$APP_ROOT/config/app.env" && ! -f "$APP_ROOT/.env" ]]; then
    ln -sf "$APP_ROOT/config/app.env" "$APP_ROOT/.env"
    echo "[cron-entrypoint] Linked .env -> config/app.env"
fi

ensure_dir \
    "$APP_ROOT/runtime" \
    "$APP_ROOT/runtime/cron" \
    "$APP_ROOT/runtime/cron/results" \
    "$APP_ROOT/runtime/cron/pending" \
    "$APP_ROOT/config"

exec "$@"
