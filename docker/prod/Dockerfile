FROM php:8.4-apache-bookworm@sha256:9e811795a606ca7f8586dee48d32acf444985c19ac252d70d181cd71a4603898 AS combat-engine
RUN apt-get update && apt-get install -y --no-install-recommends g++ zlib1g-dev \
 && rm -rf /var/lib/apt/lists/*
COPY app/native/combat_engine.cpp /tmp/combat_engine.cpp
RUN g++ -std=c++20 -O3 -fno-fast-math -ffp-contract=off -Wall -Wextra /tmp/combat_engine.cpp -lz -o /usr/local/bin/genesis-combat-engine

FROM node:24-bookworm-slim AS assets
WORKDIR /app
COPY app/package.json app/package-lock.json ./
RUN npm ci
COPY app/assets ./assets
COPY app/webpack.config.mjs ./
RUN npm run build

FROM php:8.4-apache-bookworm@sha256:9e811795a606ca7f8586dee48d32acf444985c19ac252d70d181cd71a4603898 AS runtime
RUN apt-get update && apt-get install -y --no-install-recommends libicu-dev librabbitmq-dev libzip-dev libjpeg62-turbo-dev libpng-dev libwebp-dev libstdc++6 zlib1g unzip git \
 && docker-php-ext-configure gd --with-jpeg --with-webp \
 && docker-php-ext-install intl pdo_mysql zip opcache pcntl gd \
 && pecl install amqp-2.2.0 && docker-php-ext-enable amqp \
 && a2enmod rewrite headers && rm -rf /var/lib/apt/lists/*
COPY --from=combat-engine /usr/local/bin/genesis-combat-engine /usr/local/bin/genesis-combat-engine
COPY --from=composer:2@sha256:af98f42dfff7c68ba8d53c2164fd9fde1087b7d449514baa38c418b1f6bc4bac /usr/bin/composer /usr/local/bin/composer
WORKDIR /app
ENV APP_ENV=prod APP_DEBUG=0
COPY app/composer.json app/composer.lock app/symfony.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --no-interaction --prefer-dist
COPY app/bin ./bin
COPY app/config ./config
COPY app/migrations ./migrations
COPY app/src ./src
COPY app/templates ./templates
COPY docs/REGLES.md docs/DECISIONS.md docs/wiki.json docs/EDITEURS_ADMIN.md /docs/
COPY app/public ./public
COPY --from=assets /app/public/build ./public/build
ENV APACHE_MAX_REQUEST_WORKERS=24
COPY docker/prod/prefork.conf /etc/apache2/mods-available/mpm_prefork.conf
COPY docker/prod/status.conf /etc/apache2/conf-enabled/gr-status.conf
COPY docker/prod/apache.conf /etc/apache2/sites-available/000-default.conf
RUN a2disconf other-vhosts-access-log && apache2ctl -t && composer dump-autoload --no-dev --classmap-authoritative --no-scripts \
 && touch .env \
 && php bin/console assets:install public --no-interaction \
 && rm -rf var/cache/* \
 && mkdir -p var/cache var/log var/run var/sessions var/operations var/rapports-partages var/guild-media \
 && chown -R www-data:www-data var \
 && chmod 0700 var/rapports-partages var/guild-media \
 && printf 'date.timezone=UTC\nexpose_php=Off\ndisplay_errors=Off\nlog_errors=On\n' > /usr/local/etc/php/conf.d/genesis.ini
