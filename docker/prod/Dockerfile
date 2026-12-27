# Image de PRODUCTION de DP Services (décision : déploiement Docker).
# Construction : docker build -f docker/prod/Dockerfile -t dpservices:$(git rev-parse --short HEAD) .
# Aucune clé ni donnée dans l'image : la configuration vient de l'environnement (.env.prod.local monté ou variables).

# --- 1. Dépendances PHP (sans outils de développement) ---
FROM composer:2 AS vendor
WORKDIR /app
COPY composer.json composer.lock symfony.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-interaction --ignore-platform-reqs
COPY . .
RUN composer dump-autoload --no-dev --classmap-authoritative --no-interaction

# --- 2. Fichiers front (Webpack Encore) ---
FROM node:22-alpine AS assets
WORKDIR /app
COPY package.json package-lock.json webpack.config.js ./
RUN npm ci --no-audit --no-fund
COPY assets ./assets
COPY --from=vendor /app/vendor ./vendor
RUN npm run build

# --- 3. Image finale PHP-FPM ---
FROM php:8.4-fpm-alpine AS app
# tzdata : sans lui, TZ=Europe/Paris est ignoré et crond tourne en UTC (vu au point D23).
# Lot 12 : icu-data-full, sinon Alpine n’a que l’anglais et les dates (« lundi 30 décembre ») sortent en anglais.
# Session 4, point B8 : extension gd (exigée par phpoffice/phpspreadsheet, ajoutée à la main sur l'ancien serveur).
RUN apk add --no-cache icu-libs icu-data-full libzip libpq fcgi tzdata libpng libjpeg-turbo freetype \
 && apk add --no-cache --virtual .build icu-dev libzip-dev postgresql-dev oniguruma-dev libpng-dev libjpeg-turbo-dev freetype-dev $PHPIZE_DEPS \
 && docker-php-ext-configure gd --with-freetype --with-jpeg \
 && docker-php-ext-install pdo_pgsql intl zip opcache gd \
 && pecl install redis && docker-php-ext-enable redis \
 && apk del .build

COPY docker/prod/php.ini /usr/local/etc/php/conf.d/zz-prod.ini
COPY docker/prod/fpm.conf /usr/local/etc/php-fpm.d/zz-prod.conf

WORKDIR /var/www/html
ENV APP_ENV=prod APP_DEBUG=0
# Session 4, point B12 : le code appartient à root, en lecture seule pour www-data
# (l'image officielle laisse /var/www/html en 1777). Seuls var/ (cache, journaux,
# photos des signalements) et public/uploads (photos des logements) sont inscriptibles.
COPY . .
COPY --from=vendor /app/vendor ./vendor
COPY --from=assets /app/public/build ./public/build
RUN rm -rf tests var/* .env.local .env.*.local docker/php docs/audit \
 && mkdir -p var/uploads/incidents var/sessions/prod public/uploads/properties \
 && chown -R root:root /var/www/html && chmod 755 /var/www/html \
 && chmod -R u=rwX,go=rX /var/www/html \
 && chown -R www-data:www-data var public/uploads

USER www-data
HEALTHCHECK --interval=30s --timeout=5s CMD SCRIPT_NAME=/ping SCRIPT_FILENAME=/ping REQUEST_METHOD=GET cgi-fcgi -bind -connect 127.0.0.1:9000 || exit 1
CMD ["php-fpm"]

# --- 4. Serveur web (fichiers statiques + relais vers PHP) ---
FROM nginx:1.27-alpine AS web
COPY docker/prod/nginx.conf /etc/nginx/conf.d/default.conf
COPY --from=app /var/www/html/public /var/www/html/public
