#!/bin/sh
set -e

if [ -f "/app/composer.json" ] && [ ! -d "/app/vendor" ]; then
    composer install --no-interaction --no-progress --working-dir=/app
fi

mkdir -p /app/storage
chown www-data:www-data /app/storage

# Wait for MySQL, then apply pending migrations
if [ -n "$DB_HOST" ]; then
    echo "Waiting for database at $DB_HOST:$DB_PORT..."
    for i in $(seq 1 30); do
        if php -r "new PDO('mysql:host=$DB_HOST;port=$DB_PORT', getenv('DB_USERNAME'), getenv('DB_PASSWORD'));" 2>/dev/null; then
            break
        fi
        sleep 1
    done
    /app/vendor/bin/phinx migrate --configuration /app/phinx.php

    # Development: buckets and access key of the API, from the environment.
    # FILES_BOOTSTRAP_BUCKETS: names separated by spaces or commas, ":public"
    # for a public bucket, e.g. "api media:public"
    BUCKETS="${FILES_BOOTSTRAP_BUCKETS:-$FILES_BOOTSTRAP_BUCKET}"
    KEY_BUCKETS=""
    for spec in $(echo "$BUCKETS" | tr ',' ' '); do
        name="${spec%%:*}"
        if [ "${spec#*:}" = "public" ] && [ "$name" != "$spec" ]; then
            php /app/bin/console bucket:create "$name" --public --if-not-exists
        else
            php /app/bin/console bucket:create "$name" --if-not-exists
        fi
        KEY_BUCKETS="$KEY_BUCKETS --bucket=$name"
    done
    if [ -n "$FILES_BOOTSTRAP_KEY_ID" ] && [ -n "$FILES_BOOTSTRAP_SECRET" ]; then
        KEY_NAME="${FILES_BOOTSTRAP_KEY_NAME:-api}"
        php /app/bin/console key:create "$KEY_NAME" ${KEY_BUCKETS:---bucket=*} \
            --key-id="$FILES_BOOTSTRAP_KEY_ID" --secret="$FILES_BOOTSTRAP_SECRET" --if-not-exists
        # Existing key: give it the buckets added since
        php /app/bin/console key:buckets "$KEY_NAME" ${KEY_BUCKETS:---bucket=*}
    fi
fi

exec "$@"
