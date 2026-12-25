# Production image: WordPress, the pinned theme and plugins, and the repository's code, all
# read-only at run time. Build context: the repository root (`make image`).

FROM wordpress:cli-3.0.1-php8.3 AS wpcli

# The plugin's autoloader, without the development packages.
FROM composer:2.11.4 AS plugin
WORKDIR /build
COPY wp-content/plugins/fixwell-connect/composer.json wp-content/plugins/fixwell-connect/composer.lock ./
COPY wp-content/plugins/fixwell-connect/src src
RUN composer install --no-dev --optimize-autoloader --no-interaction --no-progress

FROM wordpress:7.2.0-php8.3-apache AS site
RUN apt-get update && apt-get install -y --no-install-recommends unzip && rm -rf /var/lib/apt/lists/*
COPY --from=wpcli /usr/local/bin/wp /usr/local/bin/wp
COPY provision/core.txt provision/plugins.txt provision/themes.txt /manifests/
RUN <<'BUILD'
#!/bin/bash
set -euo pipefail

core_pin="$(awk '!/^[[:space:]]*#/ && NF { print $1; exit }' /manifests/core.txt)"
core="$(php -r 'require "/usr/src/wordpress/wp-includes/version.php"; echo $wp_version;')"
if [[ "$core" != "$core_pin" ]]; then
    echo "provision/core.txt pins '$core_pin' but the base image holds '$core'" >&2
    exit 1
fi
# Themes have no checksums, and `wp plugin verify-checksums` needs an installed database.
wp core verify-checksums --allow-root --path=/usr/src/wordpress

cp -a /usr/src/wordpress /srv/site
cd /srv/site
rm -f .htaccess wp-config-docker.php wp-config-sample.php
# The bundled themes and plugins; only the manifests decide what the site has.
find wp-content/plugins wp-content/themes -mindepth 1 -maxdepth 1 ! -name index.php -exec rm -rf {} +

for kind in plugin theme; do
    while read -r -u 3 slug version _ || [[ -n "$slug" ]]; do
        [[ -n "$slug" ]] || continue
        curl --fail --silent --show-error --location --retry 3 --output /tmp/package.zip \
            "https://downloads.wordpress.org/$kind/$slug.$version.zip"
        unzip -q /tmp/package.zip -d "wp-content/${kind}s"
        rm /tmp/package.zip
    done 3<"/manifests/${kind}s.txt"
done
BUILD
COPY wp-content/mu-plugins /srv/site/wp-content/mu-plugins
COPY wp-content/themes/fixwell /srv/site/wp-content/themes/fixwell
# Named one by one: the tests and the development packages never reach the image.
COPY wp-content/plugins/fixwell-connect/fixwell-connect.php wp-content/plugins/fixwell-connect/uninstall.php \
    wp-content/plugins/fixwell-connect/readme.txt wp-content/plugins/fixwell-connect/composer.json \
    wp-content/plugins/fixwell-connect/composer.lock /srv/site/wp-content/plugins/fixwell-connect/
COPY wp-content/plugins/fixwell-connect/assets /srv/site/wp-content/plugins/fixwell-connect/assets
COPY wp-content/plugins/fixwell-connect/languages /srv/site/wp-content/plugins/fixwell-connect/languages
COPY wp-content/plugins/fixwell-connect/src /srv/site/wp-content/plugins/fixwell-connect/src
COPY --from=plugin /build/vendor /srv/site/wp-content/plugins/fixwell-connect/vendor
COPY deploy/wp-config.php /srv/site/wp-config.php

FROM wordpress:7.2.0-php8.3-apache AS runtime
# `wp db …` runs the database client.
RUN apt-get update && apt-get install -y --no-install-recommends mariadb-client && rm -rf /var/lib/apt/lists/*
# The base image's remoteip.conf believes X-Forwarded-For; deploy/apache.conf has this site's rule.
RUN a2dismod --force autoindex status \
    && a2disconf remoteip \
    && rm /etc/apache2/conf-available/remoteip.conf \
    && a2enmod remoteip \
    && echo 'Listen 8080' >/etc/apache2/ports.conf \
    && echo 'expose_php = Off' >/usr/local/etc/php/conf.d/fixwell.ini \
    && rm -rf /var/www/html /usr/src/wordpress /usr/local/bin/docker-entrypoint.sh
COPY --from=wpcli /usr/local/bin/wp /usr/local/bin/wp
COPY deploy/apache.conf /etc/apache2/sites-enabled/000-default.conf
COPY --from=site /srv/site /var/www/html
COPY provision /opt/fixwell/provision
COPY deploy/entrypoint.sh deploy/reset.sh deploy/healthcheck.sh deploy/lock.sh /opt/fixwell/deploy/
# Code belongs to root and is read-only for www-data. A new named volume takes the owner of
# uploads from here.
RUN chown -R root:root /var/www/html /opt/fixwell \
    && chmod -R u=rwX,go=rX /var/www/html /opt/fixwell /etc/apache2/sites-enabled/000-default.conf \
    && chmod 755 /opt/fixwell/deploy/*.sh \
    && install -d -o www-data -g www-data -m 755 /var/www/html/wp-content/uploads

# The base image declares VOLUME /var/www/html, which a child image cannot undo: Compose would
# keep the first deploy's code in an anonymous volume across releases. Flattening drops it.
FROM scratch
COPY --from=runtime / /
ENV PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin \
    PHP_INI_DIR=/usr/local/etc/php \
    APACHE_CONFDIR=/etc/apache2 \
    APACHE_ENVVARS=/etc/apache2/envvars \
    HOME=/tmp \
    WP_CLI_CACHE_DIR=/tmp/wp-cli-cache
WORKDIR /var/www/html
USER 33:33
EXPOSE 8080
STOPSIGNAL SIGWINCH
ENTRYPOINT ["/opt/fixwell/deploy/entrypoint.sh"]
CMD ["apache2-foreground"]
