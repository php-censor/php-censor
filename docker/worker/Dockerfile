FROM php:8.4-alpine

LABEL org.opencontainers.image.authors="Dmitry Khomutov <poisoncorpsee@gmail.com>"

WORKDIR /var/www/html

RUN apk add --no-cache \
        git \
        openssh-client \
        gettext \
        libpq \
        libzip \
    && apk add --no-cache --virtual .build-deps \
        $PHPIZE_DEPS \
        linux-headers \
        postgresql-dev \
        zlib-dev \
        libzip-dev \
    && docker-php-ext-install -j"$(nproc)" pdo pdo_mysql pdo_pgsql zip bcmath \
    && pecl install xdebug \
    && docker-php-ext-enable xdebug \
    && echo "xdebug.mode=coverage" >> /usr/local/etc/php/conf.d/docker-php-ext-xdebug.ini \
    && rm -rf /tmp/pear \
    && apk del .build-deps

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

# Copy source code
COPY . .

RUN composer install --no-dev --optimize-autoloader --prefer-dist --no-interaction

COPY --chmod=755 docker/worker/entrypoint.sh /entrypoint.sh
COPY docker/config.tmpl.yml /config.tmpl.yml

ENV DB_HOST=db \
    DB_TYPE=pgsql \
    DB_NAME=php_censor \
    DB_USER=php_censor \
    DB_PASSWORD=changePassword \
    SITE_URL=http://php-censor.test \
    BEANSTALK_HOST=queue \
    BEANSTALK_QUEUE_NAME=php_censor

ENTRYPOINT ["/entrypoint.sh"]
