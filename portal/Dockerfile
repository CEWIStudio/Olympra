FROM composer:2 AS composer
FROM php:8.6.0-cli-trixie@sha256:d84acf3155d907afaa5afa9b9457c5f12016b6dc7ade84659f40cdc505cc087d AS runtime
RUN apt-get update && apt-get install -y --no-install-recommends libicu-dev libzip-dev libsqlite3-dev libpq-dev python3 python3-venv openssh-client unzip git ca-certificates \
    && docker-php-ext-install -j2 intl zip pcntl pdo_sqlite pdo_mysql pdo_pgsql bcmath \
    && rm -rf /var/lib/apt/lists/*
RUN python3 -m venv /opt/olympra-ansible && /opt/olympra-ansible/bin/pip install --no-cache-dir 'ansible-core==2.21.6'
COPY resources/provisioning/install-opentofu.py /tmp/install-opentofu.py
RUN python3 /tmp/install-opentofu.py && rm /tmp/install-opentofu.py && /opt/olympra-tofu/bin/tofu version
COPY certificates/ /usr/local/share/ca-certificates/olympra/
RUN update-ca-certificates
RUN printf 'memory_limit=512M\npost_max_size=6M\nupload_max_filesize=5M\nexpose_php=Off\n' > /usr/local/etc/php/conf.d/olympra.ini
COPY --from=composer /usr/bin/composer /usr/local/bin/composer
WORKDIR /var/www/olympra
ARG APP_UID=10001
ARG APP_GID=10001
RUN (getent group "$APP_GID" || groupadd -g "$APP_GID" olympra) && useradd -u "$APP_UID" -g "$APP_GID" -d /var/lib/olympra -M -s /usr/sbin/nologin olympra
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-interaction --prefer-dist --optimize-autoloader
COPY . .
RUN mkdir -p bootstrap/cache /var/lib/olympra storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs \
    && composer dump-autoload --no-dev --no-scripts --optimize && php artisan package:discover --ansi && php artisan filament:assets \
    && chmod -R a+rwX storage bootstrap/cache
RUN chmod -R a+rX resources/ansible resources/provisioning && for playbook in managed-access.yml managed-software.yml update.yml connection.yml coolify-host.yml; do \
      /opt/olympra-ansible/bin/ansible-playbook --syntax-check -i resources/ansible/validation-inventory.yml "resources/ansible/$playbook"; \
    done
ENV APP_ENV=production APP_DEBUG=false LOG_CHANNEL=stderr PHP_CLI_SERVER_WORKERS=6
USER olympra
EXPOSE 8000
CMD ["php", "artisan", "serve", "--host=0.0.0.0", "--port=8000", "--no-reload"]

FROM runtime AS portal
