FROM php:8.2-apache-bookworm

RUN apt-get update && apt-get install -y --no-install-recommends \
        libzip-dev \
        libcurl4-openssl-dev \
        libonig-dev \
        unzip \
        git \
        curl \
    && docker-php-ext-install pdo_mysql curl zip mbstring \
    && a2enmod rewrite headers \
    && rm -rf /var/lib/apt/lists/*

# Allow .htaccess overrides for FreeSaaS front controllers
RUN sed -i 's/AllowOverride None/AllowOverride All/g' /etc/apache2/apache2.conf

WORKDIR /var/www/html
COPY . /var/www/html
COPY cfg/config.example.ini /usr/local/share/freesaas/config.example.ini
# Sparse image: platform folders only. Product modules arrive via install.
# Build with --build-arg FULL_MODULES=1 to keep the whole tree (dev/demo).
ARG FULL_MODULES=0
RUN if [ "$FULL_MODULES" != "1" ]; then \
      find /var/www/html/modules -mindepth 1 -maxdepth 1 -type d \
        ! -name core ! -name updates -exec rm -rf {} +; \
    fi

RUN mkdir -p /var/www/html/cfg/modules /var/www/html/var /var/www/html/log /var/www/html/assets/uploads/logo \
    && chown -R www-data:www-data /var/www/html/cfg /var/www/html/var /var/www/html/log /var/www/html/assets/uploads \
    && chmod -R ug+rwX /var/www/html/cfg /var/www/html/var /var/www/html/log /var/www/html/assets/uploads \
    && chmod +x /var/www/html/docker/entrypoint.sh

EXPOSE 80

HEALTHCHECK --interval=30s --timeout=5s --start-period=20s --retries=3 \
  CMD curl -fsS -o /dev/null http://127.0.0.1/login || exit 1

ENTRYPOINT ["/bin/bash", "/var/www/html/docker/entrypoint.sh"]
