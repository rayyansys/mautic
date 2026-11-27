# syntax=docker/dockerfile:1.7
#
# Production image for Rayyan's Mautic fork (ghcr.io/rayyansys/mautic).
#
# One image serves every role; the command picks it:
#   web      apache2-foreground                     (default CMD, port 8080)
#   worker   php bin/console messenger:consume <transport> ...
#   cron     php bin/console mautic:<command> ...
#   setup    mautic-setup                           (install or migrate, then reload plugins)
#
# Build from the repository root:
#   docker build -f docker/rayyan/Dockerfile -t ghcr.io/rayyansys/mautic:<tag> .

ARG PHP_VERSION=8.5.13
ARG NODE_VERSION=24

FROM node:${NODE_VERSION}-bookworm-slim AS node

# PHP with the extensions Mautic needs. Build dependencies are purged and only
# the shared libraries the extensions link against are kept (the same approach
# as the official php images).
FROM php:${PHP_VERSION}-apache AS php
RUN set -eux; \
    savedAptMark="$(apt-mark showmanual)"; \
    apt-get update; \
    apt-get install -y --no-install-recommends \
        libcurl4-openssl-dev libfreetype6-dev libicu-dev libjpeg62-turbo-dev \
        libpng-dev libwebp-dev libxml2-dev libzip-dev; \
    docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp; \
    # OPcache is compiled into PHP 8.5, so it is not in this list. pcntl lets
    # messenger workers stop cleanly on SIGTERM instead of being killed mid-message.
    docker-php-ext-install -j"$(nproc)" bcmath exif gd intl mysqli pcntl pdo_mysql sockets zip; \
    apt-mark auto '.*' > /dev/null; \
    [ -z "$savedAptMark" ] || apt-mark manual $savedAptMark; \
    find /usr/local/lib/php/extensions -type f -name '*.so' -exec ldd '{}' ';' \
        | awk '/=>/ { so = $(NF-1); if (index(so, "/usr/local/") == 1) { next }; gsub("^/(usr/)?", "", so); print so }' \
        | sort -u | xargs -r dpkg-query --search | cut -d: -f1 | sort -u | xargs -r apt-mark manual; \
    apt-get purge -y --auto-remove -o APT::AutoRemove::RecommendsImportant=false; \
    rm -rf /var/lib/apt/lists/*; \
    php -m | grep -qi 'Zend OPcache'

# Build the application: PHP dependencies, JS bundles and generated assets.
FROM php AS build
RUN apt-get update \
 && apt-get install -y --no-install-recommends git unzip \
 && rm -rf /var/lib/apt/lists/*
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY --from=node /usr/local/bin/node /usr/local/bin/node
COPY --from=node /usr/local/lib/node_modules /usr/local/lib/node_modules
RUN ln -s ../lib/node_modules/npm/bin/npm-cli.js /usr/local/bin/npm \
 && ln -s ../lib/node_modules/npm/bin/npx-cli.js /usr/local/bin/npx \
 && echo 'memory_limit = -1' > /usr/local/etc/php/conf.d/zz-build.ini
ENV COMPOSER_ALLOW_SUPERUSER=1 \
    COMPOSER_NO_INTERACTION=1 \
    APP_ENV=prod \
    APP_DEBUG=0
WORKDIR /app
COPY . .
# ext-imap is only needed by the monitored-inbox feature (mautic:email:fetch),
# which Rayyan does not use: SES reports bounces and complaints instead. PHP 8.4+
# no longer bundles it, and Mautic's installer treats it as optional.
RUN --mount=type=cache,target=/root/.composer/cache \
    composer install --no-dev --no-scripts --no-progress --prefer-dist \
        --optimize-autoloader --ignore-platform-req=ext-imap
# The same steps as composer's post-install-cmd, minus git hooks and the motd.
RUN --mount=type=cache,target=/root/.npm \
    npm ci --prefer-offline --no-audit \
 && npx patch-package \
 && npm ci --prefix plugins/GrapesJsBuilderBundle --prefer-offline --no-audit \
 && npm run build --prefix plugins/GrapesJsBuilderBundle \
 && php bin/console mautic:assets:generate \
 && php bin/console assets:install --symlink --relative ./
# Drop what the runtime does not need. node_modules is removed except for the
# packages Mautic still serves from it (the same list docker-mautic keeps).
RUN find node_modules -mindepth 1 -maxdepth 1 -not \( -name jquery -o -name vimeo-froogaloop2 \) -exec rm -rf '{}' + \
 && rm -rf docker plugins/GrapesJsBuilderBundle/node_modules var/cache/* var/logs/* var/tmp/* \
 && rm -f .env.local .env.test .env.test.local config/local.php

FROM php AS runtime
LABEL org.opencontainers.image.source="https://github.com/rayyansys/mautic" \
      org.opencontainers.image.description="Mautic (Rayyan fork) for Kubernetes" \
      org.opencontainers.image.licenses="GPL-3.0-or-later"
ENV APP_ENV=prod \
    APP_DEBUG=0 \
    APACHE_RUN_USER=www-data \
    APACHE_RUN_GROUP=www-data
COPY docker/rayyan/php.ini /usr/local/etc/php/conf.d/zz-mautic.ini
COPY docker/rayyan/apache.conf /etc/apache2/sites-available/000-default.conf
RUN set -eux; \
    a2enmod rewrite headers expires deflate; \
    a2disconf other-vhosts-access-log; \
    # Listen on 8080 so Apache runs as www-data without root.
    echo 'Listen 8080' > /etc/apache2/ports.conf; \
    printf 'ServerTokens Prod\nServerSignature Off\nTraceEnable Off\n' > /etc/apache2/conf-available/zz-hardening.conf; \
    a2enconf zz-hardening; \
    chown -R www-data:www-data /var/run/apache2 /var/lock/apache2 /var/log/apache2; \
    mkdir -p /var/www/health && echo ok > /var/www/health/healthz
COPY --from=build --chown=www-data:www-data /app /var/www/html
COPY --chmod=755 docker/rayyan/entrypoint.sh /usr/local/bin/mautic-entrypoint
COPY --chmod=755 docker/rayyan/mautic-setup.sh /usr/local/bin/mautic-setup
WORKDIR /var/www/html
USER www-data
# Persistent data lives under these paths; mount volumes here:
#   config/  media/files/  media/images/  var/import/
EXPOSE 8080
ENTRYPOINT ["mautic-entrypoint"]
CMD ["apache2-foreground"]
