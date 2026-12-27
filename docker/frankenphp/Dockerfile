ARG PHP_VERSION=8.4
FROM dunglas/frankenphp:1.14.1-php${PHP_VERSION}
RUN install-php-extensions pdo_pgsql pdo_mysql mbstring bcmath intl
# The document mapper. From its archive, as the images of PHP 8.6 have no pecl
ARG MONGODB_EXTENSION=2.5.10
RUN apt-get update && apt-get install --yes --no-install-recommends $PHPIZE_DEPS libssl-dev pkg-config curl \
 && mkdir /tmp/mongodb \
 && curl --fail --silent --show-error --location "https://pecl.php.net/get/mongodb-${MONGODB_EXTENSION}.tgz" | tar xz -C /tmp/mongodb --strip-components=1 "mongodb-${MONGODB_EXTENSION}" \
 && cd /tmp/mongodb && phpize && ./configure --quiet && make --quiet -j"$(nproc)" && make install \
 && docker-php-ext-enable mongodb \
 && rm -rf /tmp/mongodb /var/lib/apt/lists/*
COPY docker/php/php.ini /usr/local/etc/php/conf.d/zz-eyrie.ini
WORKDIR /app
