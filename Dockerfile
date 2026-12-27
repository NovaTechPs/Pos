FROM php:8.5-fpm-bookworm AS backend
# The live database's major version, shown on its Info page in Render. pg_dump refuses to back up a server newer than
# itself and Debian's own is 15, so the client comes from PostgreSQL's repository, with libpq of the same version.
# Keep the postgres service in .github/workflows/tests.yml on this version too.
ARG POSTGRES_VERSION=18
RUN install -d /usr/share/postgresql-common/pgdg \
    && curl -fsSL -o /usr/share/postgresql-common/pgdg/apt.postgresql.org.asc https://www.postgresql.org/media/keys/ACCC4CF8.asc \
    && . /etc/os-release \
    && echo "deb [signed-by=/usr/share/postgresql-common/pgdg/apt.postgresql.org.asc] https://apt.postgresql.org/pub/repos/apt $VERSION_CODENAME-pgdg main $POSTGRES_VERSION" > /etc/apt/sources.list.d/pgdg.list \
    && apt-get update && apt-get install -y --no-install-recommends \
    git unzip nginx libpng-dev libonig-dev libxml2-dev libzip-dev default-mysql-client \
    "postgresql-client-$POSTGRES_VERSION" "libpq5=$POSTGRES_VERSION.*" "libpq-dev=$POSTGRES_VERSION.*" \
    && docker-php-ext-install pdo_mysql pdo_pgsql mbstring exif pcntl bcmath gd calendar zip \
    && rm -rf /var/lib/apt/lists/*
RUN printf 'upload_max_filesize=100M\npost_max_size=110M\nmax_execution_time=600\nmemory_limit=512M\n' > /usr/local/etc/php/conf.d/tenant-backups.ini
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
WORKDIR /var/www
COPY . .
RUN composer install --no-interaction --prefer-dist --optimize-autoloader --no-dev --no-scripts \
    && composer check-platform-reqs --no-dev

FROM node:22-bookworm-slim AS assets
WORKDIR /build
COPY package.json package-lock.json ./
RUN npm ci
COPY . .
COPY --from=backend /var/www/vendor ./vendor
RUN npm run build


FROM backend
COPY --from=assets /build/public/build ./public/build
COPY nginx.conf /etc/nginx/sites-available/default
COPY docker/opcache.ini /usr/local/etc/php/conf.d/zz-opcache.ini
COPY docker/php-fpm-pool.conf /usr/local/etc/php-fpm.d/zz-pool.conf
ENV APP_ENV=production APP_DEBUG=false PHP_FPM_MAX_CHILDREN=10
RUN mkdir -p storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs \
    && chown -R www-data:www-data storage bootstrap/cache \
    && chmod -R 775 storage bootstrap/cache
COPY docker/start.sh /usr/local/bin/start-pos
RUN sed -i 's/\r$//' /usr/local/bin/start-pos && chmod +x /usr/local/bin/start-pos
EXPOSE 80
CMD ["/usr/local/bin/start-pos"]
