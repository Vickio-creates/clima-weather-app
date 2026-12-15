# Pin the PHP 8.4 Apache base to the reviewed linux/amd64 image digest.
FROM --platform=linux/amd64 php:8.4.28-apache-bookworm@sha256:2e43e341f1cf73ca233b1c4b4dc478c25faf4aef7cf6fdfe760f6b9ebae91104

ENV APP_ENV=production \
    PYTHONDONTWRITEBYTECODE=1 \
    PYTHONUNBUFFERED=1

RUN set -eux; \
    apt-get update; \
    apt-get install -y --no-install-recommends ca-certificates python3 libcurl4 libcurl4-openssl-dev libonig5 libonig-dev; \
    docker-php-ext-install -j"$(nproc)" curl mbstring pdo_mysql; \
    apt-get purge -y --auto-remove libcurl4-openssl-dev libonig-dev; \
    rm -rf /var/lib/apt/lists/*; \
    test -r /etc/ssl/certs/ca-certificates.crt; \
    php -r '$required = ["pdo_mysql", "mysqlnd", "curl", "mbstring", "session", "openssl"]; foreach ($required as $extension) { if (!extension_loaded($extension)) { fwrite(STDERR, "Required PHP extension missing.\n"); exit(1); } } if (!defined("PDO::MYSQL_ATTR_SSL_CA") || !defined("PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT") || !in_array("argon2id", password_algos(), true) || !function_exists("proc_open") || !is_executable("/usr/bin/python3")) { fwrite(STDERR, "Required runtime capability missing.\n"); exit(1); }'; \
    mkdir -p /var/www/clima-public /var/lib/php/sessions; \
    chown www-data:www-data /var/lib/php/sessions; \
    chmod 0700 /var/lib/php/sessions; \
    chmod 1777 /tmp; \
    a2dissite 000-default; \
    a2enmod alias authz_core headers; \
    ln -s /etc/apache2/sites-available/clima.conf /etc/apache2/sites-enabled/clima.conf

COPY --chown=root:root docker/apache-ports.conf.template /etc/apache2/ports.conf.template
COPY --chown=root:root docker/apache-vhost.conf.template /etc/apache2/sites-available/clima.conf.template
COPY --chown=root:root docker/php-production.ini /usr/local/etc/php/conf.d/zz-clima-production.ini
COPY --chown=root:root docker/entrypoint.sh /usr/local/bin/clima-entrypoint
RUN chmod 0555 /usr/local/bin/clima-entrypoint

# The web root receives only pages and assets that the application uses.
COPY --chown=root:root index.html login.html signup.html app.html forecast.html assistant-chat.html alerts.html recommendations.html profile.html profile-edit.html settings.html healthz.php /var/www/clima-public/
COPY --chown=root:root onboarding/*.html /var/www/clima-public/onboarding/
COPY --chown=root:root style/ /var/www/clima-public/style/
COPY --chown=root:root scripts/*.js /var/www/clima-public/scripts/
COPY --chown=root:root assets/images/ /var/www/clima-public/assets/images/

# PHP handlers, helpers, and Python engines remain outside Apache's document root.
COPY --chown=root:root api.php location-search.php /opt/clima/
COPY --chown=root:root backend/ /opt/clima/backend/

RUN set -eux; \
    find /var/www/clima-public /opt/clima -type d -exec chmod 0555 {} +; \
    find /var/www/clima-public /opt/clima -type f -exec chmod 0444 {} +

WORKDIR /opt/clima
EXPOSE 10000
ENTRYPOINT ["/usr/local/bin/clima-entrypoint"]
