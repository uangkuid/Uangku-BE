# Stage 1: Install dependencies
FROM ghcr.io/uangkuid/infra-php-base-frankenphp:latest AS vendor

WORKDIR /app
COPY . /app

RUN composer install --optimize-autoloader

# Stage 2: Build the Vite assets (the staffsus Filament theme imports CSS from vendor/filament)
FROM node:22-alpine AS assets

WORKDIR /app
COPY --from=vendor /app /app

RUN npm ci && npm run build

# Stage 3: FrankenPHP with app code, vendor and built assets
FROM ghcr.io/uangkuid/infra-php-base-frankenphp:latest

COPY --from=vendor /app /app
COPY --from=assets /app/public/build /app/public/build

COPY .env /app/.env

EXPOSE 8000

WORKDIR /app

RUN php artisan storage:link

ENTRYPOINT ["php", "artisan", "octane:frankenphp"]
