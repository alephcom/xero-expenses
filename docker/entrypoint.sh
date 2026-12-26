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

# Assistants' signing keys. Kept on the app-storage volume, because replacing them disconnects every assistant.
if [ "$1" = web ] && [ -z "$PASSPORT_PRIVATE_KEY$PASSPORT_PUBLIC_KEY" ]; then
    case "$MCP_ENABLED" in
        "" | 0 | false | False | FALSE | "(false)") ;;
        *)
            keys=storage/app/passport
            if [ ! -s "$keys/oauth-private.key" ]; then
                echo "Creating the assistants' signing keys in $keys."
                as_app php artisan passport:keys --force
                as_app mkdir -p "$keys"
                as_app chmod 700 "$keys"
                # The private key goes last: a start cut off before that makes a new pair.
                as_app mv storage/oauth-public.key "$keys/"
                as_app mv storage/oauth-private.key "$keys/"
            fi
            PASSPORT_PRIVATE_KEY=$(as_app cat "$keys/oauth-private.key")
            PASSPORT_PUBLIC_KEY=$(as_app cat "$keys/oauth-public.key")
            export PASSPORT_PRIVATE_KEY PASSPORT_PUBLIC_KEY
            ;;
    esac
fi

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
