FROM php:8.3-cli-alpine

RUN apk add --no-cache \
    git \
    unzip \
    libpq-dev \
    sqlite-dev \
    && docker-php-ext-install pdo pdo_pgsql pdo_mysql pdo_sqlite

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /app

COPY gateway/composer.json gateway/composer.lock ./
RUN composer install --no-dev --no-scripts --no-interaction --prefer-dist

COPY gateway/ ./
RUN composer dump-autoload --optimize \
    && mkdir -p storage/logs storage/framework/cache/data storage/framework/sessions storage/framework/views bootstrap/cache database \
    && touch database/database.sqlite

COPY docker/gateway/entrypoint.sh /usr/local/bin/entrypoint.sh
RUN chmod +x /usr/local/bin/entrypoint.sh

EXPOSE 8081
ENTRYPOINT ["/usr/local/bin/entrypoint.sh"]
