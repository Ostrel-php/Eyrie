# Shared PHP image: cli (tests, benchmark) and fpm use the same extensions.
ARG PHP_VERSION=8.4
ARG VARIANT=cli
FROM php:${PHP_VERSION}-${VARIANT}-alpine
RUN apk add --no-cache libpq oniguruma \
 && apk add --no-cache --virtual .build-deps postgresql-dev oniguruma-dev \
 && docker-php-ext-install pdo_pgsql mbstring \
 && apk del .build-deps
COPY docker/php/php.ini /usr/local/etc/php/conf.d/zz-eyrie.ini
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
WORKDIR /app
