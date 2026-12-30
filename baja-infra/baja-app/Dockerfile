# An exact patch tag, because the deploy builds without --pull: a floating
# tag such as 8.3-fpm-alpine would reuse whatever base image the host cached.
FROM php:8.3.38-fpm-alpine

# Install runtime deps + build deps for PHP extensions.
# Build deps are tagged via --virtual .build-deps so we can remove them after.
RUN apk add --no-cache \
        curl \
        ca-certificates \
        git \
        unzip \
        libpng-dev \
        libjpeg-turbo-dev \
        libwebp-dev \
        freetype-dev \
        libxml2-dev \
        oniguruma-dev \
        icu-dev \
        libzip-dev \
    && apk add --no-cache --virtual .build-deps \
        autoconf \
        gcc \
        g++ \
        make \
        pkgconf \
        linux-headers \
    && docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp \
    && docker-php-ext-install -j$(nproc) \
        gd \
        exif \
        mysqli \
        pdo_mysql \
        mbstring \
        xml \
        intl \
        opcache \
        pcntl \
        zip \
    && pecl install redis \
    && docker-php-ext-enable redis \
    && apk del .build-deps \
    && rm -rf /var/cache/apk/* /tmp/pear

# Install composer from the official image
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

# Worker pools: a general one and a separate one for lap counting uploads.
# The file explains the sizes. "zzz-" makes it load after the image's own.
COPY php-fpm-pools.conf /usr/local/etc/php-fpm.d/zzz-baja-pools.conf

# No arguments in the traces of errors.
COPY errors.ini /usr/local/etc/php/conf.d/zz-baja-errors.ini

WORKDIR /var/www/html

# Entrypoint: ensures vendor exists, then starts php-fpm
COPY entrypoint.sh /usr/local/bin/entrypoint.sh
RUN chmod +x /usr/local/bin/entrypoint.sh

ENTRYPOINT ["/usr/local/bin/entrypoint.sh"]
CMD ["php-fpm"]
