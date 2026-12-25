# Forafa-App Backend (PHP Native) — target: Render free web service (Docker)
# Letakkan file ini di server/Dockerfile pada branch be/server.
FROM composer:2 AS vendor
WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --optimize-autoloader --no-interaction --prefer-dist

FROM php:8.3-cli

# Ekstensi yang dibutuhkan backend: PDO MySQL untuk database cloud.
RUN apt-get update \
    && apt-get install -y --no-install-recommends ca-certificates \
    && docker-php-ext-install pdo_mysql \
    && rm -rf /var/lib/apt/lists/*

WORKDIR /app
COPY . /app
COPY --from=vendor /app/vendor /app/vendor

# Jangan ikutkan file sensitif / alat pengembangan ke image produksi.
RUN rm -f .env .env.example setup.php seed.php database.sql \
    && rm -rf tests

# Render menyediakan variabel PORT; PHP built-in server memakai router.php
# yang sama seperti saat pengembangan lokal.
ENV PORT=10000
EXPOSE 10000
CMD ["sh", "-c", "php -S 0.0.0.0:${PORT} router.php"]
