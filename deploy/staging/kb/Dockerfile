# Build context: /opt/spot-staging/kb (git checkout). Vite assets are built here — never upload local bundles.
FROM serversideup/php:8.3-fpm-nginx AS vendor

USER root
WORKDIR /app

# Filament requires ext-intl
RUN install-php-extensions intl

COPY composer.json composer.lock ./
RUN composer install --no-dev --optimize-autoloader --no-interaction --prefer-dist --no-scripts

FROM node:22-bookworm-slim AS assets

WORKDIR /app

COPY package.json package-lock.json ./
RUN npm ci

COPY . .
COPY --from=vendor /app/vendor ./vendor
RUN npm run build

FROM serversideup/php:8.3-fpm-nginx

USER root
WORKDIR /var/www/html

RUN install-php-extensions intl \
 && apt-get update \
 && apt-get install -y --no-install-recommends git unzip \
 && rm -rf /var/lib/apt/lists/*

COPY --chown=www-data:www-data . /var/www/html
COPY --from=assets --chown=www-data:www-data /app/public/build /var/www/html/public/build

# Fail the build if composer fails. Skip post-install artisan scripts that need a real DB;
# publish Filament frontend assets with a throwaway .env instead.
RUN set -eux; \
    test -f composer.json; \
    mkdir -p storage/framework/cache storage/framework/sessions storage/framework/views storage/logs bootstrap/cache; \
    chown -R www-data:www-data storage bootstrap/cache; \
    composer install --no-dev --optimize-autoloader --no-interaction --prefer-dist --no-scripts; \
    composer dump-autoload --optimize --no-interaction; \
    test -f vendor/autoload.php; \
    cp .env.example .env; \
    php artisan key:generate --force --no-interaction; \
    php artisan package:discover --ansi; \
    php artisan filament:assets --no-interaction; \
    rm -f .env

USER www-data

ENV SSL_MODE=off
ENV PHP_OPCACHE_ENABLE=1

# Web container boot runs `artisan optimize --except=views`. Migrations stay manual.
ENV AUTORUN_ENABLED=true \
    AUTORUN_LARAVEL_MIGRATION=false \
    AUTORUN_LARAVEL_STORAGE_LINK=false \
    AUTORUN_LARAVEL_VIEW_CACHE=false
