FROM php:8.4-fpm-alpine

LABEL org.opencontainers.image.authors="Dmitry Khomutov <poisoncorpsee@gmail.com>"

WORKDIR /var/www/html

RUN apk add --no-cache \
        git \
        openssh-client \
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

# Default environment variables for the application config ("%env(VAR)%" placeholders
# in docker/config.tmpl.yml are resolved from these at runtime). Override them via
# docker-compose "environment"/"env_file" or "docker run -e".
ENV ADMIN_NAME=admin \
    ADMIN_EMAIL=admin@php-censor.test \
    ADMIN_PASSWORD=admin \
    DB_HOST=db \
    DB_TYPE=pgsql \
    DB_NAME=php_censor \
    DB_USER=php_censor \
    DB_PASSWORD=changePassword \
    APP_URL=http://php-censor.test \
    QUEUE_HOST=queue \
    QUEUE_PORT=11300 \
    QUEUE_NAME=php_censor \
    QUEUE_LIFETIME=600

EXPOSE 9000

ENTRYPOINT ["/entrypoint.sh"]
