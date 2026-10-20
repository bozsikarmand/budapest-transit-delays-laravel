# Késésfigyelo (Laravel) - egyetlen konténer: web + ütemező + SQLite
# Asset-építés külön szakaszban (Tailwind v4 + Vite), a PHP-kép csak a
# kész build-et kapja meg - így a futó konténerben nincs node.
FROM node:24-alpine AS assets
WORKDIR /assets
COPY package.json package-lock.json ./
RUN npm ci --no-audit --no-fund
COPY vite.config.js ./
COPY resources/css ./resources/css
RUN npm run build

FROM php:8.4-cli

RUN apt-get update && apt-get install -y --no-install-recommends \
      libzip-dev libpq-dev unzip \
    && docker-php-ext-install zip pdo_pgsql pcntl \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

# A statikus GTFS-betolto a teljes zipet (70 MB+) dolgozza fel memoriaban -
# az alap 128 MB CLI limit eleg hozza (OOM az elso eles proban). 1 GB/PHP-folyamat.
RUN echo 'memory_limit = 1G' > /usr/local/etc/php/conf.d/kfg-memory.ini

WORKDIR /app
COPY . .

# Tailwind/Vite build a node-szakaszból
COPY --from=assets /assets/public/build ./public/build

RUN composer install --no-dev --optimize-autoloader \
    && mkdir -p database && touch database/database.sqlite

EXPOSE 8000
CMD ["sh", "docker/entrypoint.sh"]
