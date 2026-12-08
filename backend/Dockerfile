FROM composer:2 AS composer
FROM php:8.5-fpm-alpine
RUN apk add --no-cache postgresql-client libpq-dev icu-dev libzip-dev oniguruma-dev linux-headers libpng-dev libjpeg-turbo-dev freetype-dev && docker-php-ext-configure gd --with-freetype --with-jpeg && docker-php-ext-install gd pdo_pgsql bcmath intl mbstring zip opcache
COPY --from=composer /usr/bin/composer /usr/bin/composer
WORKDIR /var/www/html
COPY . .
COPY docker/runtime.ini /usr/local/etc/php/conf.d/hides-runtime.ini
RUN mkdir -p storage/app/private storage/logs storage/framework/cache/data storage/framework/sessions storage/framework/views bootstrap/cache && composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader && chown -R www-data:www-data storage bootstrap/cache
USER www-data
EXPOSE 9000
CMD ["php-fpm"]
