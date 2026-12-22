# ---------- Stage 1: build aset front-end (Vite + Tailwind) ----------
FROM node:20-alpine AS assets
WORKDIR /app
COPY package.json package-lock.json ./
RUN npm ci
COPY vite.config.js tailwind.config.js postcss.config.js ./
COPY resources ./resources
RUN npm run build

# ---------- Stage 2: aplikasi PHP 8.4 + Apache ----------
FROM php:8.4-apache

ENV TZ=Asia/Jakarta
RUN apt-get update \
 && apt-get install -y --no-install-recommends git unzip libzip-dev libicu-dev tzdata \
 && docker-php-ext-install pdo_mysql zip bcmath intl opcache pcntl \
 && a2enmod rewrite headers \
 && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY docker/apache-vhost.conf /etc/apache2/sites-available/000-default.conf
COPY docker/php.ini /usr/local/etc/php/conf.d/zz-app.ini

WORKDIR /var/www/html

# Dependency PHP dulu (supaya layer ini ter-cache)
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-interaction

# Kode aplikasi + hasil build Vite
COPY . .
COPY --from=assets /app/public/build ./public/build

RUN composer dump-autoload --optimize --no-dev \
 && mkdir -p storage/app/public storage/logs \
             storage/framework/cache/data storage/framework/sessions storage/framework/views \
             bootstrap/cache \
 && rm -rf public/storage \
 && ln -s /var/www/html/storage/app/public public/storage \
 && chown -R www-data:www-data storage bootstrap/cache

EXPOSE 80
