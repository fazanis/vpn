FROM php:8.3-fpm-bookworm AS backend
WORKDIR /var/www/app
RUN apt-get update && apt-get install -y --no-install-recommends unzip libzip-dev libpng-dev libjpeg-dev libfreetype6-dev \
 && docker-php-ext-configure gd --with-freetype --with-jpeg \
 && docker-php-ext-install -j2 gd pdo_mysql bcmath zip pcntl \
 && cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini" \
 && rm -rf /var/lib/apt/lists/*
COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer
COPY . .
RUN mkdir -p bootstrap/cache storage/app/public storage/app/private storage/logs \
 && mkdir -p storage/framework/cache/data storage/framework/sessions storage/framework/views \
 && COMPOSER_ALLOW_SUPERUSER=1 composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader \
 && composer check-platform-reqs --no-dev \
 && chown -R www-data:www-data storage bootstrap/cache

FROM node:22-bookworm-slim AS assets
WORKDIR /build
COPY package*.json ./
RUN npm ci --include=dev
COPY --from=backend /var/www/app/vendor/laravel/framework/src/Illuminate/Pagination/resources/views ./vendor/laravel/framework/src/Illuminate/Pagination/resources/views
COPY resources ./resources
COPY public ./public
COPY *.config.js ./
RUN npm run build && test -s public/build/manifest.json

FROM backend AS app
COPY --from=assets /build/public/build public/build
RUN ln -s ../storage/app/public public/storage
USER www-data
CMD ["php-fpm"]

FROM nginx:stable-alpine AS web
COPY --from=assets /build/public /var/www/app/public
COPY production/nginx.conf /etc/nginx/conf.d/default.conf
