# Shared PHP image: cli (tests, benchmark) and fpm use the same extensions.
ARG PHP_VERSION=8.4
ARG VARIANT=cli
FROM php:${PHP_VERSION}-${VARIANT}-alpine
ARG VARIANT
# git: the backward compatibility check clones the last tag
RUN apk add --no-cache git libpq oniguruma icu-libs \
 && apk add --no-cache --virtual .build-deps postgresql-dev oniguruma-dev icu-dev \
 && docker-php-ext-install pdo_pgsql pdo_mysql mbstring bcmath intl \
 && apk del .build-deps
# The document mapper. From its archive, as the images of PHP 8.6 have no pecl
ARG MONGODB_EXTENSION=2.5.10
RUN apk add --no-cache openssl libstdc++ \
 && apk add --no-cache --virtual .mongodb-deps $PHPIZE_DEPS openssl-dev curl \
 && mkdir /tmp/mongodb \
 && curl --fail --silent --show-error --location "https://pecl.php.net/get/mongodb-${MONGODB_EXTENSION}.tgz" | tar xz -C /tmp/mongodb --strip-components=1 "mongodb-${MONGODB_EXTENSION}" \
 && cd /tmp/mongodb && phpize && ./configure --quiet && make --quiet -j"$(nproc)" && make install \
 && docker-php-ext-enable mongodb \
 && rm -rf /tmp/mongodb && apk del .mongodb-deps
# PCOV measures the code coverage (make coverage), in the CLI image only. It stays off unless a run enables it,
# so that the tests and the benchmark measure PHP without it. The images of PHP 8.6 have no pecl: the coverage is
# measured with PHP 8.4
RUN if [ "$VARIANT" = cli ] && command -v pecl >/dev/null; then \
      apk add --no-cache --virtual .pcov-deps $PHPIZE_DEPS linux-headers \
      && pecl install pcov \
      && docker-php-ext-enable pcov \
      && echo 'pcov.enabled=0' > /usr/local/etc/php/conf.d/zz-pcov.ini \
      && apk del .pcov-deps; \
    fi
COPY docker/php/php.ini /usr/local/etc/php/conf.d/zz-eyrie.ini
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
WORKDIR /app
