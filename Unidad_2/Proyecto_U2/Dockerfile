FROM php:8.4-cli
RUN apt-get update && apt-get install -y libpq-dev libicu-dev libzip-dev libsqlite3-dev git unzip \
    && docker-php-ext-install pdo_pgsql pdo_sqlite intl zip pcntl \
    && rm -rf /var/lib/apt/lists/*
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
WORKDIR /var/www/html
ENV COMPOSER_ALLOW_SUPERUSER=1
