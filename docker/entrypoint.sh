#!/bin/sh
set -eu

mkdir -p \
    /var/www/html/storage/app/ephemeral_vault \
    /var/www/html/storage/framework/cache/data \
    /var/www/html/storage/framework/sessions \
    /var/www/html/storage/framework/views \
    /var/www/html/storage/logs \
    /var/www/html/bootstrap/cache

if [ ! -f /var/www/html/bootstrap/cache/packages.php ]; then
    php /var/www/html/artisan package:discover --ansi --no-interaction
fi

DB_CONN="${DB_CONNECTION:-pgsql}"
if [ "$DB_CONN" = "pgsql" ] || [ "$DB_CONN" = "mysql" ] || [ "$DB_CONN" = "mariadb" ]; then
    DB_WAIT_HOST="${DB_HOST:-postgres}"
    DB_WAIT_PORT="${DB_PORT:-5432}"
    echo "[entrypoint] Waiting for ${DB_CONN} at ${DB_WAIT_HOST}:${DB_WAIT_PORT}..."
    php -r '
        $host = getenv("DB_HOST") ?: "postgres";
        $port = (int) (getenv("DB_PORT") ?: 5432);
        $deadline = time() + 30;
        while (time() < $deadline) {
            $fp = @fsockopen($host, $port, $errno, $errstr, 2);
            if ($fp !== false) {
                fclose($fp);
                exit(0);
            }
            usleep(500000);
        }
        fwrite(STDERR, "[entrypoint] Database not reachable after 30s\n");
        exit(1);
    '
fi

if [ "${RUN_MIGRATIONS:-true}" = "true" ]; then
    php /var/www/html/artisan migrate --force --no-interaction
fi

exec "$@"
