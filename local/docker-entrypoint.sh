#!/bin/sh
# Entrypoint for the application container.
#
# Two jobs, both of which only make sense for the long-running php-fpm process:
# make var/ writable by the pool user, and make sure a warm cache exists before
# the first request arrives. One-off commands (`docker-compose run php ...`)
# skip both, so they start instantly.
set -e

APP_ENV="${APP_ENV:-prod}"
export APP_ENV

if [ "$1" = "php-fpm" ]; then
    # var/ holds the compiled container, Twig templates, the Doctrine caches and
    # the cache.programmes pool - all written at runtime by the pool user, which
    # is www-data. The repository is bind-mounted, so this cannot be baked into
    # the image.
    mkdir -p var/cache var/log
    chown -R www-data:www-data var 2>/dev/null || chmod -R a+rwX var

    # A cold prod cache means the first request compiles the container and every
    # template it touches, which is slow enough to look like a hang and can time
    # out behind nginx. Warm it here instead. Deliberately not a rebuild: if the
    # cache is already there it is left alone, so a restart is instant. Run
    # `docker-compose exec php bin/console cache:clear --env=prod` after changing
    # config or templates.
    if [ ! -d "var/cache/$APP_ENV" ]; then
        echo "[entrypoint] warming $APP_ENV cache" >&2
        su -s /bin/sh -c "bin/console cache:warmup --env=$APP_ENV --no-debug" www-data \
            || echo "[entrypoint] cache warmup failed; the first request will compile instead" >&2
    fi
fi

exec docker-php-entrypoint "$@"
