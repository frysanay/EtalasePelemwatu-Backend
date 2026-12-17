#!/usr/bin/env sh
set -eu

cd /var/www/html

# Sesuaikan port Apache dengan variabel PORT dari platform (Render/Railway/dll.)
PORT="${PORT:-8080}"
sed -ri "s/^Listen [0-9]+/Listen ${PORT}/g" /etc/apache2/ports.conf
sed -ri "s/<VirtualHost \*:[0-9]+>/<VirtualHost *:${PORT}>/g" /etc/apache2/sites-available/000-default.conf

# Pastikan direktori tulis tersedia
mkdir -p \
    storage/framework/cache/data \
    storage/framework/sessions \
    storage/framework/views \
    storage/logs \
    storage/app/private \
    storage/app/public \
    storage/app/backups \
    bootstrap/cache \
    public/uploads

# Deteksi otomatis APP_URL dari URL publik Render/Railway jika belum diset
if [ -z "${APP_URL:-}" ] || [ "$APP_URL" = "http://localhost:8000" ]; then
    if [ -n "${RENDER_EXTERNAL_URL:-}" ]; then
        export APP_URL="${RENDER_EXTERNAL_URL%/}"
    elif [ -n "${RAILWAY_PUBLIC_DOMAIN:-}" ]; then
        export APP_URL="https://${RAILWAY_PUBLIC_DOMAIN}"
    fi
fi

# Pastikan APP_KEY valid (32 byte atau base64:...) agar Encrypter tidak crash
if [ -z "${APP_KEY:-}" ]; then
    KEY_FILE="/var/www/html/storage/app/.app_key"
    if [ -f "$KEY_FILE" ]; then
        APP_KEY="$(cat "$KEY_FILE")"
    else
        APP_KEY="base64:$(php -r 'echo base64_encode(random_bytes(32));')"
        printf '%s' "$APP_KEY" > "$KEY_FILE"
    fi
    export APP_KEY
    echo "[entrypoint] APP_KEY belum diset; menggunakan key otomatis."
else
    case "$APP_KEY" in
        base64:*)
            ;;
        *)
            if [ "${#APP_KEY}" -ne 32 ]; then
                APP_KEY="base64:$(php -r 'echo base64_encode(hash("sha256", getenv("APP_KEY"), true));')"
                export APP_KEY
            fi
            ;;
    esac
fi

# Petakan DATABASE_URL standar platform ke DB_URL & DB_CONNECTION Laravel
if [ -z "${DB_URL:-}" ] && [ -n "${DATABASE_URL:-}" ]; then
    export DB_URL="$DATABASE_URL"
fi

if [ -n "${DB_URL:-}" ]; then
    case "$DB_URL" in
        postgres://*|postgresql://*)
            export DB_CONNECTION="${DB_CONNECTION:-pgsql}"
            ;;
        mysql://*|mariadb://*)
            export DB_CONNECTION="${DB_CONNECTION:-mysql}"
            ;;
    esac
fi

export DB_CONNECTION="${DB_CONNECTION:-sqlite}"

if [ "$DB_CONNECTION" = "sqlite" ]; then
    export DB_DATABASE="${DB_DATABASE:-/var/www/html/database/database.sqlite}"
    mkdir -p "$(dirname "$DB_DATABASE")"
    touch "$DB_DATABASE"
fi

export TRUSTED_PROXIES="${TRUSTED_PROXIES:-*}"

# Bersihkan cache lama lalu jalankan migrasi (retry jika database baru booting)
php artisan config:clear --no-interaction || true
php artisan route:clear --no-interaction || true
php artisan view:clear --no-interaction || true

attempt=0
until php artisan migrate --force --no-interaction; do
    attempt=$((attempt + 1))
    if [ "$attempt" -ge 5 ]; then
        echo "[entrypoint] Migrasi database gagal setelah 5 percobaan."
        exit 1
    fi
    echo "[entrypoint] Menunggu database siap (percobaan ${attempt}/5)..."
    sleep 3
done

php artisan db:seed --class=DatabaseSeeder --force --no-interaction

if [ "${SEED_DEMO:-false}" = "true" ]; then
    php artisan db:seed --class=DemoPotensiSeeder --force --no-interaction
fi

# Optimasi cache produksi
php artisan config:cache --no-interaction
php artisan route:cache --no-interaction
php artisan view:cache --no-interaction

chown -R www-data:www-data /var/www/html/storage /var/www/html/bootstrap/cache /var/www/html/public/uploads
if [ "$DB_CONNECTION" = "sqlite" ]; then
    chown -R www-data:www-data "$(dirname "$DB_DATABASE")"
fi

exec apache2-foreground
