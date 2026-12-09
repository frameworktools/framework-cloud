#!/bin/sh
# Prepares Framework Cloud and then runs the container's command: the web
# server by default, or e.g. `php artisan queue:work` for the worker.
set -e
cd /app
rm -f /tmp/framework-cloud-ready

if [ -z "$APP_KEY" ]; then
    # Let key:generate itself run without a key
    case "$*" in *key:generate*) exec "$@" ;; esac
    echo "APP_KEY is not set. Generate one and put it in .env next to compose.yml:" >&2
    echo "  docker compose run --rm --no-deps app php artisan key:generate --show" >&2
    exit 1
fi

# Single-user mode: requests from this computer reach the container from the
# Docker network's gateway, whose address differs between machines, so it is
# found here unless FW_SINGLE_USER_NETWORKS is set. Requests from other
# machines arrive from that gateway too, and the Host header is theirs to set,
# so only HTTP_BIND=127.0.0.1 keeps them out. compose.yml passes HTTP_BIND in.
if [ "${FW_SINGLE_USER:-false}" = "true" ]; then
    case "${HTTP_BIND:-}" in
        127.*|::1|"[::1]"|localhost) ;;
        *)
            echo "FW_SINGLE_USER=true signs in every request that reaches the server, so it needs HTTP_BIND=127.0.0.1." >&2
            echo "HTTP_BIND is ${HTTP_BIND:-not set}, which lets other machines on the network reach the port." >&2
            echo "Set HTTP_BIND=127.0.0.1 in .env, or set FW_SINGLE_USER=false." >&2
            exit 1
            ;;
    esac
fi
if [ "${FW_SINGLE_USER:-false}" = "true" ] && [ -z "$FW_SINGLE_USER_NETWORKS" ]; then
    gateway=$(ip route | awk '/^default/ { print $3; exit }')
    export FW_SINGLE_USER_NETWORKS="127.0.0.1/32,::1/128${gateway:+,$gateway/32}"
    echo "Single-user mode: signing in requests from ${gateway:-loopback only}" >&2
fi

# OAuth signing keys for connected AI apps (/mcp). PASSPORT_PRIVATE_KEY and
# PASSPORT_PUBLIC_KEY win; otherwise keys are made once in the storage volume.
if [ -z "$PASSPORT_PRIVATE_KEY" ] && [ ! -f storage/oauth-private.key ]; then
    php artisan passport:keys --no-interaction
fi

# Cache config, routes, and views for this start (environment included)
php artisan optimize --quiet

# Only one container prepares the database: the web server by default
if [ "${FW_PREPARE_DATABASE:-true}" = "true" ]; then
    tries=0
    until php artisan migrate --force --no-interaction; do
        tries=$((tries + 1))
        if [ "$tries" -ge 30 ]; then
            echo "The database is still unreachable after 30 tries. Check DB_HOST and the postgres container." >&2
            exit 1
        fi
        echo "Waiting for the database..." >&2
        sleep 2
    done

    # Built-in blueprints (unchanged ones are skipped) and the first admin
    # (FW_ADMIN_EMAIL), on every start
    php artisan db:seed --class='Database\Seeders\ProductionSeeder' --force --no-interaction

    # Tells compose the database is ready, so the worker can start
    touch /tmp/framework-cloud-ready
fi

# Flags go to FrankenPHP (`frankenphp run --config ...`)
exec docker-php-entrypoint "$@"
