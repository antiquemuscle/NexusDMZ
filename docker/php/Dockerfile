FROM php:8.4-fpm

RUN apt-get update && apt-get install -y \
    libpq-dev libzip-dev git curl unzip \
    && docker-php-ext-install pdo pdo_pgsql zip \
    && pecl install redis \
    && docker-php-ext-enable redis \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY zz-dmz-pool.conf /usr/local/etc/php-fpm.d/zz-dmz-pool.conf

WORKDIR /var/www/html
CMD ["php-fpm"]
