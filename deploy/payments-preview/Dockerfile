# Use the official ECR mirror for Node and Composer and Docker Hub for PHP.
FROM public.ecr.aws/docker/library/node:22-bookworm-slim AS frontend
ARG VITE_TEST_META_PIXEL
ENV VITE_TEST_META_PIXEL=${VITE_TEST_META_PIXEL} VITE_TRACKING_ENV=test
WORKDIR /build
COPY bookboll-new-system/admin/package*.json ./
RUN npm ci
COPY bookboll-new-system/admin/ ./
COPY bookboll-new-system/shared/ /shared/
ENV VITE_API_URL=/api VITE_PAYMENTS_PREVIEW=true VITE_BOOKBOLL_WORKSPACE=true
ENV VITE_PREVIEW_HOSTS=bookboll-marketplace-preview.up.railway.app
ENV VITE_WEB_URL=https://bookboll-marketplace-preview.up.railway.app VITE_BUSINESS_URL=https://bookboll-business-preview.up.railway.app VITE_ADMIN_URL=https://bookboll-admin-preview.up.railway.app
RUN npm run build

FROM docker.io/library/php:8.4-fpm-bookworm
ENV FRONTEND_URL=https://bookboll-marketplace-preview.up.railway.app
RUN apt-get update && apt-get install -y --no-install-recommends nginx mariadb-client unzip git libzip-dev libicu-dev libpng-dev libjpeg62-turbo-dev libfreetype6-dev libonig-dev \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j2 pdo_mysql bcmath gd intl zip pcntl exif mbstring opcache \
    && rm -rf /var/lib/apt/lists/*
COPY --from=public.ecr.aws/docker/library/composer:2 /usr/bin/composer /usr/local/bin/composer
WORKDIR /app
COPY bookboll-BACKEND/ ./
COPY docs/payments/ /docs/payments/
RUN mkdir -p bootstrap/cache storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs \
    && composer install --no-dev --prefer-dist --no-interaction --no-scripts --optimize-autoloader \
    && chown -R www-data:www-data storage bootstrap/cache
RUN php tests/payment-report-rules.php
COPY --from=frontend /build/dist /app/public/admin-preview
COPY bookboll_live_with_yopmail_testing_data.sql /opt/bookboll-snapshot.sql
COPY deploy/payments-preview/nginx.conf /etc/nginx/nginx.conf
COPY deploy/payments-preview/start.sh /usr/local/bin/start-preview
RUN chmod +x /usr/local/bin/start-preview \
    && printf 'memory_limit=512M\nmax_execution_time=120\nupload_max_filesize=25M\npost_max_size=30M\nopcache.enable=1\nopcache.memory_consumption=128\nopcache.max_accelerated_files=20000\nopcache.validate_timestamps=0\n' > /usr/local/etc/php/conf.d/preview.ini
EXPOSE 8080
COPY --from=docker.io/stripe/stripe-cli:latest /bin/stripe /usr/local/bin/stripe
RUN stripe version
RUN apt-get update && DEBIAN_FRONTEND=noninteractive apt-get install -y --no-install-recommends mariadb-server && rm -rf /var/lib/apt/lists/*
COPY deploy/payments-preview/rehearse.* /opt/
RUN sed -i 's/\r$//' /opt/rehearse.sh && bash -n /opt/rehearse.sh && php -l /opt/rehearse.php
CMD ["/usr/local/bin/start-preview"]
