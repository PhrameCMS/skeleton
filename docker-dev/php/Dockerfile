FROM php:8.5-fpm-alpine

RUN set -eux; \
    apk add --no-cache \
        bash \
        git \
        icu-libs \
        libpq \
        libzip \
        sqlite-libs \
        unzip; \
    apk add --no-cache --virtual .build-deps \
        $PHPIZE_DEPS \
        icu-dev \
        libzip-dev \
        postgresql-dev \
        sqlite-dev; \
    docker-php-ext-install -j"$(nproc)" \
        intl \
        pdo_mysql \
        pdo_pgsql \
        zip; \
    if ! php -m | grep -qi '^pdo_sqlite$'; then \
        docker-php-ext-install -j"$(nproc)" pdo_sqlite; \
    fi; \
    apk del .build-deps

COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer

RUN printf '%s\n' \
    '[global]' \
    'error_log = /proc/self/fd/2' \
    '' \
    '[www]' \
    'access.log = /proc/self/fd/2' \
    'clear_env = no' \
    'catch_workers_output = yes' \
    > /usr/local/etc/php-fpm.d/zz-phrame.conf \
    && printf '%s\n' \
    'expose_php = Off' \
    > /usr/local/etc/php/conf.d/zz-phrame.ini

WORKDIR /app
