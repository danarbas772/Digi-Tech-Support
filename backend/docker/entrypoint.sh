#!/bin/sh
set -eu

cd /var/www/html

mkdir -p \
  storage/app/public \
  storage/app/private \
  storage/framework/cache/data \
  storage/framework/sessions \
  storage/framework/views \
  storage/logs \
  bootstrap/cache

chown -R www-data:www-data storage bootstrap/cache

# Pastikan storage symlink (public/storage -> storage/app/public) tersedia
if [ ! -L public/storage ] && [ ! -e public/storage ]; then
  su-exec www-data php artisan storage:link --no-interaction >/dev/null 2>&1 || ln -s ../storage/app/public public/storage || true
fi

# Gunakan APP_KEY dari env, atau generate & simpan key persisten di volume storage agar stabil antar-restart
KEY_FILE="storage/framework/docker_app_key"
if [ -z "${APP_KEY:-}" ]; then
  if [ -s "$KEY_FILE" ]; then
    APP_KEY="$(cat "$KEY_FILE")"
  else
    APP_KEY="base64:$(php -r 'echo base64_encode(random_bytes(32));')"
    printf '%s' "$APP_KEY" > "$KEY_FILE"
    chown www-data:www-data "$KEY_FILE"
    chmod 640 "$KEY_FILE"
  fi
  export APP_KEY
fi

# Tunggu database siap jika memakai MySQL
if [ "${DB_CONNECTION:-mysql}" = "mysql" ] && [ -n "${DB_HOST:-}" ]; then
  echo "Waiting for MySQL at ${DB_HOST}:${DB_PORT:-3306}..."
  max_tries=45
  attempt=1
  until php -r '
    $host = getenv("DB_HOST") ?: "db";
    $port = getenv("DB_PORT") ?: "3306";
    $db   = getenv("DB_DATABASE") ?: "digits";
    $user = getenv("DB_USERNAME") ?: "digits";
    $pass = getenv("DB_PASSWORD") ?: "";
    try {
      new PDO("mysql:host={$host};port={$port};dbname={$db}", $user, $pass, [PDO::ATTR_TIMEOUT => 2]);
      exit(0);
    } catch (Throwable $e) {
      exit(1);
    }
  ' >/dev/null 2>&1; do
    if [ "$attempt" -ge "$max_tries" ]; then
      echo "MySQL did not become ready after ${max_tries} attempts." >&2
      exit 1
    fi
    attempt=$((attempt + 1))
    sleep 2
  done
  echo "MySQL is ready."
fi

if [ "${1:-}" = "php-fpm" ]; then
  if [ "${RUN_MIGRATIONS:-true}" = "true" ]; then
    echo "Running database migrations..."
    su-exec www-data php artisan migrate --force --no-interaction
  fi

  if [ "${RUN_SEED:-false}" = "true" ]; then
    echo "Running database seeders..."
    su-exec www-data php artisan db:seed --force --no-interaction
  fi

  if [ "${APP_ENV:-production}" = "production" ]; then
    su-exec www-data php artisan config:cache --no-interaction >/dev/null 2>&1 || true
    su-exec www-data php artisan route:cache --no-interaction >/dev/null 2>&1 || true
    su-exec www-data php artisan view:cache --no-interaction >/dev/null 2>&1 || true
  else
    su-exec www-data php artisan config:clear --no-interaction >/dev/null 2>&1 || true
    su-exec www-data php artisan route:clear --no-interaction >/dev/null 2>&1 || true
  fi

  exec "$@"
fi

# Untuk worker (queue / scheduler) atau perintah artisan ad-hoc, jalankan sebagai www-data bila masih root
if [ "$(id -u)" -eq 0 ]; then
  exec su-exec www-data "$@"
fi

exec "$@"
