FROM php:8.5.7-fpm

# Xdebug is a dev tool: only docker-compose.local.yml passes INSTALL_XDEBUG=true.
ARG INSTALL_XDEBUG=false

COPY --from=mlocati/php-extension-installer /usr/bin/install-php-extensions /usr/local/bin/

RUN install-php-extensions bcmath intl mbstring opcache pcntl pdo_mysql zip

# Xdebug (local only). install-php-extensions auto-enables it, so drop its ini: the extension is
# loaded solely by zz-xdebug.ini, which the entrypoint fills when XDEBUG_ENABLED=true.
COPY php/xdebug.ini /tmp/xdebug-settings.ini
RUN if [ "$INSTALL_XDEBUG" = "true" ]; then \
        install-php-extensions xdebug \
        && rm -f /usr/local/etc/php/conf.d/docker-php-ext-xdebug.ini \
        && cp /tmp/xdebug-settings.ini /usr/local/etc/php/conf.d/xdebug-settings.ini; \
    fi \
    && rm -f /tmp/xdebug-settings.ini

ENV TZ=Europe/Skopje \
    LANG=en_US.UTF-8 \
    DEBIAN_FRONTEND=noninteractive

# php-fpm-healthcheck talks FastCGI to the pool's status page (needs cgi-fcgi from libfcgi-bin).
RUN apt-get update && apt-get install -y --no-install-recommends libfcgi-bin procps \
    && curl -fsSL -o /usr/local/bin/php-fpm-healthcheck https://raw.githubusercontent.com/renatomefi/php-fpm-healthcheck/master/php-fpm-healthcheck \
    && chmod +x /usr/local/bin/php-fpm-healthcheck \
    && apt-get clean && rm -rf /var/lib/apt/lists/*

WORKDIR /var/www/html

RUN groupadd --gid 1000 laravel && useradd --uid 1000 --gid laravel --shell /bin/bash --create-home laravel

RUN mkdir -p /var/log/php && chown -R laravel:laravel /var/log/php /var/www/html

COPY php/www.conf /usr/local/etc/php-fpm.d/www.conf
COPY php/php.ini /usr/local/etc/php/conf.d/zz-app.ini

COPY php/php-entrypoint.sh /usr/local/bin/docker-entrypoint
RUN chmod +x /usr/local/bin/docker-entrypoint

# Writable by the runtime user so the entrypoint can load Xdebug when XDEBUG_ENABLED=true.
RUN touch /usr/local/etc/php/conf.d/zz-xdebug.ini && \
    chown laravel:laravel /usr/local/etc/php/conf.d/zz-xdebug.ini

USER laravel

ENTRYPOINT ["docker-entrypoint"]
CMD ["php-fpm"]
