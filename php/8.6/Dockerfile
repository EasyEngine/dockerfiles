# The 8.6 base image has no pecl (docker-library/php#1654). Extensions are built with PIE from Packagist/GitHub (not pecl.php.net); docker-php-ext-enable below enables them.
# The latest releases of memcached, redis and apcu don't build on 8.6 yet; their upstream fixes are pinned instead.
ARG PIE_PACKAGES="\
	pecl/timezonedb:2026.6 \
	php-memcached/php-memcached:dev-master#0b52d3657140750fa0eddd20cdbfc6edc8fbdadd \
	phpredis/phpredis:dev-develop#5b60b125aba347159b0c9c319296fbb3c5ed9214 \
	apcu/apcu:dev-master#fb2c942552a3f5dab7f4dea4afb5cf0831222c57"

FROM php:8.6.1-fpm AS base

LABEL maintainer="Riddhesh Sanghvi <riddhesh237@gmail.com>"
LABEL org.label-schema.schema-version="1.0.0"
LABEL org.label-schema.vendor="EasyEngine"
LABEL org.label-schema.name="php"

RUN set -ex; \
	apt-get update; \
	apt-get install -y --no-install-recommends \
		imagemagick \
		less \
		mariadb-client msmtp \
		libfreetype6-dev \
		libjpeg-dev \
		libjpeg62-turbo-dev \
		libkrb5-dev \
		libmagickwand-dev \
		# ImageMagick's AVIF encoder; a libheif1 Recommends, so --no-install-recommends leaves it out.
		libheif-plugin-aomenc \
		libgraphicsmagick1-dev \
		libmcrypt-dev \
		libicu-dev \
		libmemcached-dev \
		libonig-dev \
		libxml2-dev \
		libpng-dev \
		libzip-dev \
		libssl-dev \
		libgmp-dev \
		tmux \
		unzip \
		vim \
		zip

# imap is left out until it builds on 8.6, so its libc-client-dev from sury isn't needed.
#RUN curl -fsSL https://packages.sury.org/php/README.txt | bash && \
#	apt-get update && \
#	apt-get install -y libc-client-dev

# Only this stage sees CI's GITHUB_TOKEN (the optional `github_token` BuildKit secret), and it only downloads: no extension code runs here.
FROM base AS extension-sources
ARG PIE_PACKAGES
RUN --mount=type=secret,id=github_token \
	set -eu; \
	if [ -s /run/secrets/github_token ]; then \
		COMPOSER_AUTH="{\"github-oauth\":{\"github.com\":\"$(cat /run/secrets/github_token)\"}}"; \
		export COMPOSER_AUTH; \
	fi; \
	set -x; \
	mkdir /pie; \
	curl -fsSL -o /pie/pie.phar https://github.com/php/pie/releases/download/1.6.4/pie.phar; \
	echo "16e87b4e3870dc3045690afaf0b6833dab4af23b418cebd121aedb96ffe1946d  /pie/pie.phar" | sha256sum -c -; \
	chmod +x /pie/pie.phar; \
	export PIE_WORKING_DIRECTORY=/pie/work COMPOSER_HOME=/pie/composer; \
	for p in $PIE_PACKAGES; do /pie/pie.phar download --no-interaction "$p"; done

FROM base
ARG PIE_PACKAGES
# Builds from the downloaded sources with no token and no network; the bind mount keeps PIE and the sources out of the image.
RUN --mount=type=bind,from=extension-sources,source=/pie,target=/pie,rw --network=none \
	set -eux; \
	export PIE_WORKING_DIRECTORY=/pie/work COMPOSER_HOME=/pie/composer; \
	# Build with the base image's hardening flags and strip the result, as docker-php-ext-install does.
	export CFLAGS="$PHP_CFLAGS" CPPFLAGS="$PHP_CPPFLAGS" LDFLAGS="$PHP_LDFLAGS"; \
	for p in $PIE_PACKAGES; do /pie/pie.phar install --no-interaction --skip-enable-extension "$p"; done; \
	# Record the exact commits PIE installed in the build log; fail if there are none.
	php -r '$n = 0; foreach (glob("/pie/work/*/pie.lock") as $f) foreach (json_decode(file_get_contents($f), true)["packages"] as $p) { echo "PIE installed ", $p["name"], " ", $p["version"], " ", $p["dist"]["reference"] ?? $p["source"]["reference"] ?? "?", "\n"; $n++; } exit($n ? 0 : 1);'; \
	( cd "$(php-config --extension-dir)" && strip --strip-all timezonedb.so memcached.so redis.so apcu.so )

RUN set -eux; \
	# imagick 3.8.1 lacks the 8.6 fix (Imagick/imagick#795), and PIE would report a commit's version as dev-master.
	# Set the version from package.xml as pecl's packaging does; a git source reports @PACKAGE_VERSION@, which WordPress rejects (it then falls back to GD).
	docker-php-source extract; \
	mkdir /usr/src/php/ext/imagick; \
	curl -fsSL -o /tmp/imagick.tar.gz https://github.com/Imagick/imagick/archive/55ed2e9fda264395636a2e27e51f31673f5566ab.tar.gz; \
	echo "81a24f34334cb620ea16ed563afdc3b61b60ab321f2d817dd0412a8f20ddedf6  /tmp/imagick.tar.gz" | sha256sum -c -; \
	tar -xzf /tmp/imagick.tar.gz -C /usr/src/php/ext/imagick --strip-components=1; \
	rm /tmp/imagick.tar.gz; \
	imagick_version=$(sed -n '/<version>/,/<\/version>/s/.*<release>\(.*\)<\/release>.*/\1/p' /usr/src/php/ext/imagick/package.xml); \
	sed -i "s/@PACKAGE_VERSION@/${imagick_version:?}/" /usr/src/php/ext/imagick/php_imagick.h; \
	docker-php-ext-install imagick; \
	# mcrypt and imap don't build on 8.6 yet, even from their upstream heads.
	docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp; \
	docker-php-ext-configure zip; \
	docker-php-ext-install gd; \
	docker-php-ext-install mysqli; \
	docker-php-ext-install pdo_mysql; \
	docker-php-ext-install soap; \
	docker-php-ext-install intl; \
	docker-php-ext-install zip; \
	docker-php-ext-install exif; \
	docker-php-ext-install calendar; \
	docker-php-ext-install gmp; \
	docker-php-ext-install pcntl; \
	docker-php-ext-install shmop; \
	docker-php-ext-install sockets; \
	docker-php-ext-install sysvsem; \
	docker-php-ext-install sysvshm; \
	docker-php-ext-install bcmath; \
	# No longer built into the base image as of 8.6.
	docker-php-ext-install mbstring; \
	docker-php-ext-enable memcached redis apcu timezonedb; \
	docker-php-source delete; \
	apt-get purge -y --auto-remove -o APT::AutoRemove::RecommendsImportant=false; \
	rm -rf /var/lib/apt/lists/*;

# set recommended PHP.ini settings
# see https://secure.php.net/manual/en/opcache.installation.php
RUN { \
		echo 'opcache.memory_consumption=128'; \
		echo 'opcache.interned_strings_buffer=8'; \
		echo 'opcache.max_accelerated_files=4000'; \
		echo 'opcache.revalidate_freq=2'; \
		echo 'opcache.fast_shutdown=1'; \
		echo 'opcache.enable_cli=1'; \
	} > /usr/local/etc/php/conf.d/opcache-recommended.ini

# Donwload and install composer
RUN curl -sSL "https://getcomposer.org/installer" | php \
		&& mv composer.phar /usr/local/bin/composer

# Install wp-cli
RUN curl -fsSLo /usr/local/bin/wp https://github.com/wp-cli/wp-cli/releases/download/v3.0.1/wp-cli-3.0.1.phar \
		&& echo "1483f4d6e463633adf961044b8dee3d231e74a5b44351cc37705ae42d48314262bd8f026218347211fab8b515d270f678d9665b97359de90c050403c70b6b66d  /usr/local/bin/wp" | sha512sum -c - \
		&& chmod +x /usr/local/bin/wp

# Setup a config file
RUN mkdir -p /etc/wp-cli
RUN { \
		echo 'path: /var/www/htdocs'; \
		} > /etc/wp-cli/config.yml

RUN mkdir /usr/local/etc/misc && \
touch /usr/local/etc/misc/msmtprc && \
ln -s /usr/local/etc/misc/msmtprc /etc/msmtprc && \
chown www-data:www-data /usr/local/etc/misc/msmtprc && \
chown www-data:www-data /etc/msmtprc

#RUN latest_build=$(curl -s https://download.newrelic.com/php_agent/release/ | grep 'linux\.tar\.gz"' | head -n 1 | sed 's/.*"\(.*\)".*/\1/') && \
#curl -L "https://download.newrelic.com$latest_build" | tar -C /tmp -zx && \
#export NR_INSTALL_USE_CP_NOT_LN=1 && \
#export NR_INSTALL_SILENT=1 && \
#/tmp/newrelic-php5-*/newrelic-install install && \
#rm -rf /tmp/newrelic-php5-* /tmp/nrinstall*
#
#ENV NR_PORT=/run/newrelic/newrelic.sock

# Setup logs
RUN mkdir -p /var/log/php; \
	chown -R www-data: /var/log/php; \
	rm /usr/local/etc/php-fpm.d/*;
COPY php.ini /usr/local/etc/php/php.ini
COPY easyengine.conf /usr/local/etc/php-fpm.d/easyengine.conf

COPY expose_off.ini /usr/local/etc/php/conf.d/expose_off.ini
COPY bashrc /root/.bashrc
COPY bashrc /var/www/.bashrc
COPY docker-entrypoint.sh /usr/local/bin/
#COPY newrelic.ini /usr/local/etc/php/conf.d/newrelic.ini
#COPY newrelic.ini /data/newrelic.ini

WORKDIR /var/www/htdocs
RUN usermod -s /bin/bash www-data
USER www-data

ENTRYPOINT ["docker-entrypoint.sh"]
CMD ["php-fpm"]
