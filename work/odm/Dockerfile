ARG V=8.5
FROM eyrie-php:${V}-cli
RUN apk add --no-cache openssl libstdc++ && apk add --no-cache --virtual .b $PHPIZE_DEPS openssl-dev \
 && pecl install mongodb-2.5.10 && docker-php-ext-enable mongodb && docker-php-ext-install pcntl && apk del .b
