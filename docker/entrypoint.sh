#!/bin/sh
set -e

cd /var/www/html

if [ -z "$APP_KEY" ]; then
    echo "APP_KEY is not set. Generate one with: echo \"base64:\$(openssl rand -base64 32)\"" >&2
    exit 1
fi

as_app() {
    setpriv --reuid=www-data --regid=www-data --init-groups "$@"
}

# Configuration comes from the container's environment, so it is cached at start, not at build.
as_app php artisan config:cache
as_app php artisan route:cache
as_app php artisan view:cache

case "$1" in
    web)
        as_app php artisan migrate --force
        exec apache2-foreground
        ;;
    worker)
        exec setpriv --reuid=www-data --regid=www-data --init-groups \
            php artisan queue:work --queue=default,"${DOCUMENTS_QUEUE:-documents}" --tries=1 --max-time=3600
        ;;
    scheduler)
        exec setpriv --reuid=www-data --regid=www-data --init-groups php artisan schedule:work
        ;;
    *)
        exec "$@"
        ;;
esac
