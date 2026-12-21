# openSIS Classic CE 9.3 — Azure Container Apps image
# PHP 8.2 + Apache, MySQL via mysqli (see README: MySQL 5.7/8.0 or MariaDB 10.4).
# Data.php is regenerated from environment variables at container start
# (entrypoint), so the container stays stateless — see docker-entrypoint.sh.

FROM php:8.2-apache

# System deps: htmldoc enables PDF report cards (optional, HTML is default);
# lib*-dev packages are required to compile the PHP extensions below.
RUN apt-get update && apt-get install -y --no-install-recommends \
      htmldoc \
      libzip-dev \
      libpng-dev \
      libjpeg-dev \
      libfreetype6-dev \
      libcurl4-openssl-dev \
      libxml2-dev \
      unzip \
    && docker-php-ext-configure gd --with-jpeg --with-freetype \
    && docker-php-ext-install -j"$(nproc)" mysqli gd zip curl xml opcache \
    && rm -rf /var/lib/apt/lists/*
    # NOTE: do not purge the lib*-dev packages — `--auto-remove` also removes the
    # runtime .so libraries (libzip.so.5 etc.), silently breaking the compiled
    # PHP extensions at startup.

# openSIS uses short PHP timeouts poorly on large imports; align with upstream guidance.
RUN { \
      echo 'memory_limit=256M'; \
      echo 'upload_max_filesize=32M'; \
      echo 'post_max_size=32M'; \
      echo 'max_execution_time=300'; \
      echo 'error_reporting=E_ALL & ~E_NOTICE & ~E_DEPRECATED & ~E_WARNING'; \
      echo 'display_errors=Off'; \
      echo 'log_errors=On'; \
      echo 'auto_prepend_file=/usr/local/etc/php/docker-php-prepend.php'; \
    } > /usr/local/etc/php/conf.d/opensis.ini

# OPcache cuts per-request compilation of ~80 PHP files in Warehouse.php.
# Keep validate_timestamps=1 so runtime writes (e.g. Rollover.php rewriting Data.php) are picked up.
RUN { \
      echo 'opcache.enable=1'; \
      echo 'opcache.memory_consumption=128'; \
      echo 'opcache.interned_strings_buffer=16'; \
      echo 'opcache.max_accelerated_files=4000'; \
      echo 'opcache.validate_timestamps=1'; \
      echo 'opcache.revalidate_freq=10'; \
    } > /usr/local/etc/php/conf.d/opcache.ini

# Enable browser caching for versioned static CSS, JS, and fonts only.
# Exclude raster images (.png/.jpg/.gif) so updated student photos/logos are not served stale.
RUN a2enmod expires headers && { \
      echo '<FilesMatch "\.(css|js|woff2?|ttf|eot|otf|svg)$">'; \
      echo '    Header set Cache-Control "public, max-age=604800"'; \
      echo '</FilesMatch>'; \
    } > /etc/apache2/conf-available/opensis-cache.conf \
    && a2enconf opensis-cache

COPY docker-php-prepend.php /usr/local/etc/php/docker-php-prepend.php

COPY . /var/www/html/

# The database is installed (2026-07-19) — ship without the installer so it can
# never be re-run against the live DB. Re-add temporarily if a fresh install or
# version upgrade is ever needed.
RUN rm -rf /var/www/html/install

# assets/ and backup paths need to be writable by Apache at runtime.
RUN chown -R www-data:www-data /var/www/html

COPY docker-entrypoint.sh /usr/local/bin/docker-entrypoint.sh
RUN chmod +x /usr/local/bin/docker-entrypoint.sh

EXPOSE 80
ENTRYPOINT ["docker-entrypoint.sh"]
CMD ["apache2-foreground"]
