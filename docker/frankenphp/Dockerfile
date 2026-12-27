ARG PHP_VERSION=8.4
FROM dunglas/frankenphp:1.14.1-php${PHP_VERSION}
RUN install-php-extensions pdo_pgsql pdo_mysql mbstring bcmath intl mongodb
COPY docker/php/php.ini /usr/local/etc/php/conf.d/zz-eyrie.ini
WORKDIR /app
