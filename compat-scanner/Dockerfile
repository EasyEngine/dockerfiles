FROM composer:2.11.3 AS composer

WORKDIR /opt/compat-scanner
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --no-progress --no-cache --optimize-autoloader

# Calibration sample for estimate mode: ~1 MiB of WordPress core from a pinned, checksummed release.
ARG WP_VERSION=7.1.4
ARG WP_SHA256=881e53a4681ff2cd911651b11cccdede5ae477ddf0765af5d6a1a8b219a1d835
COPY calibration/select.php /tmp/select.php
RUN set -eux; \
    wget -q -O /tmp/wp.tar.gz "https://wordpress.org/wordpress-${WP_VERSION}.tar.gz"; \
    echo "${WP_SHA256}  /tmp/wp.tar.gz" | sha256sum -c -; \
    tar -xzf /tmp/wp.tar.gz -C /tmp wordpress/wp-includes; \
    php /tmp/select.php /tmp/wordpress/wp-includes /opt/compat-scanner/calibration; \
    rm -rf /tmp/wp.tar.gz /tmp/wordpress /tmp/select.php

# Each target's own PHP for `php -l`: only it parses, reserves names and declares functions as the target does.
# Older Alpine bases bring their own libraries; the alpine3.24 ones use the final image's.
FROM php:8.0.30-cli-alpine3.16 AS php80
FROM php:8.1.34-cli-alpine3.22 AS php81
FROM php:8.2.36-cli-alpine3.24 AS php82
FROM php:8.3.37-cli-alpine3.24 AS php83
FROM php:8.5.13-cli-alpine3.24 AS php85
FROM php:8.6.0-cli-alpine3.24 AS php86
# Their libraries beside them, found through the binary's RPATH.
FROM php80 AS libs80
RUN apk add --no-cache patchelf && mkdir -p /out/lib && cp /usr/local/bin/php /out/ \
    && ldd /usr/local/bin/php | awk '$3 ~ /^\// && $1 !~ /musl/ { print $3 }' | xargs cp -L -t /out/lib \
    && patchelf --set-rpath /opt/php/8.0/lib /out/php
FROM php81 AS libs81
RUN apk add --no-cache patchelf && mkdir -p /out/lib && cp /usr/local/bin/php /out/ \
    && ldd /usr/local/bin/php | awk '$3 ~ /^\// && $1 !~ /musl/ { print $3 }' | xargs cp -L -t /out/lib \
    && patchelf --set-rpath /opt/php/8.1/lib /out/php

FROM php:8.4.28-cli-alpine3.24

LABEL org.label-schema.schema-version="1.0.0"
LABEL org.label-schema.vendor="EasyEngine"
LABEL org.label-schema.name="compat-scanner"
# What site-command checks before a scan: bump it when the env, arguments or report change incompatibly.
LABEL io.easyengine.compat-scanner.contract="2"

COPY --from=composer /opt/compat-scanner /opt/compat-scanner
COPY --from=libs80 /out/ /opt/php/8.0/
COPY --from=libs81 /out/ /opt/php/8.1/
COPY --from=php82 /usr/local/bin/php /opt/php/8.2/php
COPY --from=php83 /usr/local/bin/php /opt/php/8.3/php
COPY --from=php85 /usr/local/bin/php /opt/php/8.5/php
COPY --from=php86 /usr/local/bin/php /opt/php/8.6/php
RUN mkdir /opt/php/8.4 && ln -s /usr/local/bin/php /opt/php/8.4/php
COPY bin/ /opt/compat-scanner/bin/
COPY src/ /opt/compat-scanner/src/

USER 33:33
# 1G plus a PHPCS or lint child's 896M stays below EE's 2g container limit: PHP's own error (a tool_error), not a silent OOM kill, ends a scan that outgrows it.
ENTRYPOINT ["php", "-d", "memory_limit=1G", "-d", "display_errors=stderr", "/opt/compat-scanner/bin/compat-scanner.php"]
