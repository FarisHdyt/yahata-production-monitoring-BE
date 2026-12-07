FROM php:8.3-cli

# Dependency sistem dan ekstensi PHP
RUN apt-get update && apt-get install -y \
    git \
    unzip \
    libpq-dev \
    libzip-dev \
    && docker-php-ext-install pdo_pgsql zip \
    && apt-get clean \
    && rm -rf /var/lib/apt/lists/*

# Composer
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/html

# Install dependency dulu (layer ini di-cache selama composer.json / composer.lock tidak berubah)
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --no-interaction --prefer-dist

# Copy seluruh project, lalu buat autoload dan daftar package (package:discover)
COPY . .
RUN mkdir -p storage/logs storage/framework/cache/data storage/framework/sessions storage/framework/views bootstrap/cache \
    && composer dump-autoload --optimize --no-dev --no-interaction

# Server bawaan PHP dengan 4 worker supaya beberapa request bisa dilayani bersamaan
ENV PHP_CLI_SERVER_WORKERS=4

EXPOSE 8000

# Pakai port dari platform (variabel PORT) jika ada, jika tidak 8000
CMD php artisan serve --host=0.0.0.0 --port=${PORT:-8000}