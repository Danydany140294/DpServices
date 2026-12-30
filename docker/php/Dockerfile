FROM php:8.4-fpm-alpine

RUN apk add --no-cache \
    git curl zip unzip \
    libzip-dev postgresql-dev \
    icu-dev oniguruma-dev \
    libpng-dev libjpeg-turbo-dev freetype-dev \
    autoconf g++ make \
    nodejs npm

# gd : exigée par phpoffice/phpspreadsheet (même réglage que docker/prod/Dockerfile).
RUN docker-php-ext-configure gd --with-freetype --with-jpeg \
 && docker-php-ext-install \
    pdo pdo_pgsql zip intl opcache mbstring gd

RUN pecl install redis && docker-php-ext-enable redis

COPY --from=composer:latest /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/html

COPY docker/php/php.ini /usr/local/etc/php/conf.d/custom.ini