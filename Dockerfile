# FrankenPHP (Caddy + PHP 8.4) serving the API in production mode.
FROM dunglas/frankenphp:1-php8.4 AS app
# The image runs as www-data on an unprivileged port (8000, or $PORT). The binary's
# file capability is removed, since hosts such as Render start containers with
# no-new-privileges and then refuse to run a binary that carries one.
RUN install-php-extensions pdo_pgsql intl opcache zip \
    && apt-get update && apt-get install -y --no-install-recommends libcap2-bin && rm -rf /var/lib/apt/lists/* \
    && setcap -r /usr/local/bin/frankenphp \
    && chown -R www-data:www-data /config/caddy /data/caddy
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
ENV APP_ENV=prod APP_DEBUG=0 COMPOSER_ALLOW_SUPERUSER=1
WORKDIR /app

COPY composer.json composer.lock symfony.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --no-interaction --no-progress
COPY . .
RUN composer dump-autoload --classmap-authoritative --no-dev \
    && composer dump-env prod \
    && php bin/console cache:warmup \
    && chown -R www-data:www-data var

ENV SERVER_ROOT=/app/public SERVER_NAME=:8000
EXPOSE 8000
USER www-data
# Migrates (and on the demo, reloads demo data) before serving; see bin/docker-start.
CMD ["/app/bin/docker-start"]
