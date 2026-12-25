# Baja SAE Brasil phpBB instance — self-contained Dockerfile.
#
# This image is built from scratch (FROM php:8.3-fpm-alpine), no shared base.
# The duplication with phpbb-formula's Dockerfile is intentional: it lets us
# upgrade the two phpBB instances on independent cadences (e.g., bump Baja
# to phpBB 3.4 first, verify in prod for a week, then bump Formula). With a
# shared base image, both would have to move together unless we played
# careful version-pinning games.
#
# An exact patch tag, because the deploy builds without --pull: a floating
# tag such as 8.3-fpm-alpine would reuse whatever base image the host cached.
FROM php:8.3.38-fpm-alpine

# The phpBB version, and the one this image upgrades FROM (what production
# runs until then). Each download is checked against the SHA-256 published
# next to it: https://download.phpbb.com/pub/release/3.3/<version>/
#
# Changing these does NOT upgrade a running forum: its code is in a volume.
# See docs/phpbb-upgrade.md, which also says what to change here next time.
ARG PHPBB_VERSION=3.3.20
ARG PHPBB_SHA256=1121db76343d67749aa12091fdcf75089f5b0b99ab85c5968e70bc5d59d2e297
ARG PHPBB_PREVIOUS_VERSION=3.3.15
ARG PHPBB_PREVIOUS_SHA256=b4a1d0b579651dcdd55f02c0b742d23fb5d45f915de60628d5aadd34d32cf761

# Install build deps and runtime PHP extensions phpBB needs.
# su-exec lets the entrypoint run phpBB CLI commands as www-data so the
# generated cache/store files don't end up root-owned and unwritable by
# php-fpm.
RUN apk add --no-cache \
        curl \
        ca-certificates \
        libpng-dev \
        libjpeg-turbo-dev \
        freetype-dev \
        libxml2-dev \
        oniguruma-dev \
        icu-dev \
        libzip-dev \
        zip \
        unzip \
        gnu-libiconv \
        su-exec \
        gettext \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install -j$(nproc) \
        gd \
        mysqli \
        mbstring \
        xml \
        intl \
        opcache \
        zip

# Download and extract phpBB. The mv of install/ -> install.off prevents
# phpBB from locking down the front controller as "board unavailable" —
# we use seed data, the installer is unused.
WORKDIR /var/www/html
RUN curl -fsSL "https://download.phpbb.com/pub/release/3.3/${PHPBB_VERSION}/phpBB-${PHPBB_VERSION}.tar.bz2" \
        -o /tmp/phpbb.tar.bz2 \
    && echo "${PHPBB_SHA256}  /tmp/phpbb.tar.bz2" | sha256sum -c - \
    && tar -xjf /tmp/phpbb.tar.bz2 --strip-components=1 \
    && rm /tmp/phpbb.tar.bz2 \
    && mv /var/www/html/install /var/www/html/install.off \
    && chown -R www-data:www-data /var/www/html

# The file list of the previous version, for scripts/upgrade-phpbb.sh: it
# tells an old core file (deleted by an upgrade) from one an admin added
# (never deleted). Only the list stays in the image, not the files.
RUN mkdir -p /tmp/previous /usr/local/share/baja/phpbb \
    && curl -fsSL "https://download.phpbb.com/pub/release/3.3/${PHPBB_PREVIOUS_VERSION}/phpBB-${PHPBB_PREVIOUS_VERSION}.tar.bz2" \
        -o /tmp/previous.tar.bz2 \
    && echo "${PHPBB_PREVIOUS_SHA256}  /tmp/previous.tar.bz2" | sha256sum -c - \
    && tar -xjf /tmp/previous.tar.bz2 -C /tmp/previous --strip-components=1 \
    && mv /tmp/previous/install /tmp/previous/install.off \
    && ( cd /tmp/previous && find . -type f -print0 | xargs -0 sha256sum ) \
        > /usr/local/share/baja/phpbb/previous.sha256 \
    && echo "${PHPBB_PREVIOUS_VERSION}" > /usr/local/share/baja/phpbb/previous-version \
    && echo "${PHPBB_VERSION}" > /usr/local/share/baja/phpbb/version \
    && rm -rf /tmp/previous /tmp/previous.tar.bz2

# Brazilian Portuguese language pack (pt_br). phpBB ships English-only, but
# the migrated baja DB references pt_br in phpbb_lang / default_lang, so the
# files must be present or phpBB errors with "language not valid". Baked
# into both phpBB images so a future formula switch to pt_br is an ACP
# setting rather than an image change.
#
# Sourced from suportephpbb/phpbb — the community-maintained pack the phpbb.com
# customise DB points at. phpbb.com is not on the build network's allowlist;
# github.com is, so this follows the extension-fetch pattern below. Pinned
# to the commit of the pack's 3.3.x branch made for phpBB 3.3.20 (no
# versioned releases on that line). Revisit when ARG PHPBB_VERSION is
# bumped; strings missing at the pinned commit fall back to English rather
# than breaking.
RUN curl -fsSL "https://github.com/suportephpbb/phpbb/archive/fa064be937d5ea8a96ca8b6b4476aed3dec84348.tar.gz" \
        -o /tmp/lang_ptbr.tar.gz \
    && mkdir -p /tmp/lang_ptbr \
    && tar -xzf /tmp/lang_ptbr.tar.gz -C /tmp/lang_ptbr --strip-components=1 \
    && cp -r /tmp/lang_ptbr/language/pt_br /var/www/html/language/pt_br \
    && cp -r /tmp/lang_ptbr/styles/prosilver/theme/pt_br \
            /var/www/html/styles/prosilver/theme/pt_br \
    && rm -rf /tmp/lang_ptbr /tmp/lang_ptbr.tar.gz \
    && chown -R www-data:www-data \
        /var/www/html/language/pt_br \
        /var/www/html/styles/prosilver/theme/pt_br

# Third-party extensions.
# bakasura/xforwardedfor: pinned to the commit of its v1.1.1, so that a
#   rebuild cannot bring in different code.
# vse/abbc3: 3.3.12, the last 3.3.x. 3.4.0 redesigns the posting toolbar.
RUN curl -fsSL "https://github.com/BakasuraRCE/phpbb-ext-xforwardedfor/archive/c303414da5ba0d285d47223fb00a332c94af3a0c.tar.gz" \
        -o /tmp/xforwardedfor.tar.gz \
    && mkdir -p /var/www/html/ext/bakasura/xforwardedfor \
    && tar -xzf /tmp/xforwardedfor.tar.gz --strip-components=3 \
        -C /var/www/html/ext/bakasura/xforwardedfor \
    && rm /tmp/xforwardedfor.tar.gz \
    \
    && curl -fsSL "https://github.com/iMattPro/abbc3/archive/28ba694643a5e36c83646eb5192abab303375a20.tar.gz" \
        -o /tmp/abbc3.tar.gz \
    && mkdir -p /var/www/html/ext/vse/abbc3 \
    && tar -xzf /tmp/abbc3.tar.gz --strip-components=1 \
        -C /var/www/html/ext/vse/abbc3 \
    && rm /tmp/abbc3.tar.gz \
    && chown -R www-data:www-data /var/www/html/ext

# Bake in the dev seed config.php — entrypoint copies it to the volume on
# first boot if no config.php exists yet.
#
# The entrypoint fills in the database password from the environment.
COPY baja-infra/phpbb-baja/config.php.template /var/www/html/config.php.template

# Bake the baja/auth extension into the image. Lands in the phpbb_baja_html
# volume on first volume creation, and in an existing one with a phpBB
# upgrade (docs/phpbb-upgrade.md).
#
# Build context is the monorepo root (compose sets context: ..) so this
# COPY reaches across into the PHP app's tree. Source-of-truth lives with
# the application code, not with this infra Dockerfile.
COPY baja-php/phpbb-extensions/baja-auth /var/www/html/ext/baja/auth

# The list of everything this image brings, for scripts/upgrade-phpbb.sh, and
# the script it runs in here. Keep this after the last COPY or RUN that
# writes to /var/www/html.
RUN cd /var/www/html && find . -type f -print0 | xargs -0 sha256sum \
        > /usr/local/share/baja/phpbb/new.sha256
COPY baja-infra/docker/phpbb/code-sync.sh /usr/local/bin/code-sync.sh
RUN chmod +x /usr/local/bin/code-sync.sh

# Forum branding (the prosilver logo). Lands OUTSIDE /var/www/html on
# purpose — the entrypoint installs it into the theme on every boot, so a
# logo swap is `docker compose build phpbb-baja && up -d` rather than the
# `down -v` volume wipe that baked-into-the-volume assets require. Drop a
# replacement at baja-infra/phpbb-baja/branding/site_logo.svg; the
# directory's README has the details. An empty branding dir is fine — the
# entrypoint then leaves phpBB's stock logo alone.
COPY baja-infra/phpbb-baja/branding/ /usr/local/share/baja/branding/

# Attachment upload limits. The base image's stock upload_max_filesize
# (2M) is below this board's phpBB attachment limit, so PHP rejected
# uploads phpBB would have accepted. Dropped into conf.d/ rather than
# edited into php.ini so it layers over the base image's defaults and
# survives a base-image bump. Paired with client_max_body_size in the
# nginx server block for phpbb-baja — the file's header comment carries
# the full layer ordering and the invariant between them.
COPY baja-infra/phpbb-baja/php-uploads.ini /usr/local/etc/php/conf.d/zz-uploads.ini

# Single entrypoint: handles dir perms, branding install, config.php
# seeding, MySQL readiness probe, extension enable, and dynamic config
# refresh, then exec's php-fpm.
COPY baja-infra/phpbb-baja/entrypoint.sh /usr/local/bin/entrypoint.sh
RUN chmod +x /usr/local/bin/entrypoint.sh

# The entrypoint's wait for MySQL (step 4). One script for both phpBB
# images, so the two waits cannot drift apart; see its header for why it
# waits by time and what happened on 2026-11-11 (BAJAAPP-98).
COPY baja-infra/docker/phpbb/wait-for-mysql.sh /usr/local/bin/wait-for-mysql.sh
RUN chmod +x /usr/local/bin/wait-for-mysql.sh

# Cron loop used by the cron sidecar service (see docker-compose.prod.yml).
COPY baja-infra/phpbb-baja/cron-loop.sh /usr/local/bin/cron-loop.sh
RUN chmod +x /usr/local/bin/cron-loop.sh

EXPOSE 9000

ENTRYPOINT ["/usr/local/bin/entrypoint.sh"]
CMD ["php-fpm"]
