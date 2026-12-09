# Stage 1: Install dependencies
FROM ghcr.io/uangkuid/infra-php-base-frankenphp:latest AS vendor

WORKDIR /app
COPY . /app

RUN composer install --optimize-autoloader

# Stage 2: Build the Vite assets. Only the build inputs come in (never .env): the staffsus theme
# imports CSS from vendor/filament and scans app/Filament and resources/views for classes.
FROM node:22-alpine AS assets

WORKDIR /app
COPY package.json package-lock.json vite.config.js /app/
RUN npm ci

COPY resources /app/resources
COPY app /app/app
COPY --from=vendor /app/vendor /app/vendor

RUN npm run build

# Stage 3: FrankenPHP with app code, vendor and built assets
FROM ghcr.io/uangkuid/infra-php-base-frankenphp:latest

COPY --from=vendor /app /app
COPY --from=assets /app/public/build /app/public/build

COPY .env /app/.env

EXPOSE 8000

WORKDIR /app

RUN php artisan storage:link

ENTRYPOINT ["php", "artisan", "octane:frankenphp"]
