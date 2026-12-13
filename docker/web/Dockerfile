FROM php:8.4-fpm-alpine

LABEL org.opencontainers.image.authors="Dmitry Khomutov <poisoncorpsee@gmail.com>"

WORKDIR /var/www/html

RUN apk add --no-cache \
        git \
        openssh-client \
        gettext \
        libpq \
        libzip \
        libldap \
    && apk add --no-cache --virtual .build-deps \
        $PHPIZE_DEPS \
        postgresql-dev \
        openldap-dev \
        zlib-dev \
        libzip-dev \
    && docker-php-ext-install -j"$(nproc)" pdo pdo_mysql pdo_pgsql ldap zip bcmath \
    && apk del .build-deps

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

# Copy source code
COPY . .

RUN composer install --no-dev --optimize-autoloader --prefer-dist --no-interaction \
    && chown -R www-data:www-data runtime public/artifacts app

COPY --chmod=755 docker/web/entrypoint.sh /entrypoint.sh
COPY docker/config.tmpl.yml /config.tmpl.yml

ENV ADMIN_NAME=admin \
    ADMIN_EMAIL=admin@php-censor.test \
    ADMIN_PASSWORD=admin \
    DB_HOST=db \
    DB_TYPE=pgsql \
    DB_NAME=php_censor \
    DB_USER=php_censor \
    DB_PASSWORD=changePassword \
    SITE_URL=http://php-censor.test \
    BEANSTALK_HOST=queue \
    BEANSTALK_QUEUE_NAME=php_censor

EXPOSE 9000

ENTRYPOINT ["/entrypoint.sh"]
