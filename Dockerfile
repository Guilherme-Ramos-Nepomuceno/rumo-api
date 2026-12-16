# =============================================================================
# rumo-api — Multi-stage Dockerfile
# Base: php:8.5-fpm-alpine (lightest official image)
# PHP 8.5 — Stable desde 20/11/2025 | Suporte ativo até 31/12/2027
#
# Um único container com PHP-FPM + nginx, ouvindo HTTP na porta $PORT
# (o Render define; local = 8080). O stage final é o de produção — o Render
# builda o último stage do arquivo.
# =============================================================================

# ─── Stage 1: Composer dependencies ─────────────────────────────────────────
FROM composer:2 AS vendor

WORKDIR /app

COPY composer.json composer.lock ./

RUN composer install \
    --no-dev \
    --no-interaction \
    --no-progress \
    --no-scripts \
    --prefer-dist \
    --optimize-autoloader \
    --ignore-platform-reqs

# ─── Stage 2: Production runtime ─────────────────────────────────────────────
FROM php:8.5-fpm-alpine AS production

# ── System labels ──────────────────────────────────────────────────────────
LABEL maintainer="rumo-api" \
      php.version="8.5" \
      description="Rumo API — Laravel 13 on PHP 8.5 Alpine"

# ── Build-time args ────────────────────────────────────────────────────────
ARG WWWUSER=1000
ARG WWWGROUP=1000

# ── Install system deps e ferramentas de build ────────────────────────────
RUN apk update && apk add --no-cache \
        # Ferramentas de build (necessárias para compilar extensões)
        build-base \
        autoconf \
        # Bibliotecas de sistema
        curl \
        nginx \
        unzip \
        libzip-dev \
        libpng-dev \
        libjpeg-turbo-dev \
        freetype-dev \
        icu-dev \
        icu-libs \
        oniguruma-dev \
        postgresql-dev \
        libxml2-dev \
    && rm -rf /var/cache/apk/*

# ── Install PHP extensions ─────────────────────────────────────────────────
RUN docker-php-ext-configure gd \
        --with-freetype \
        --with-jpeg \
    && docker-php-ext-install -j"$(nproc)" \
        pdo_pgsql \
        pgsql \
        zip \
        gd \
        intl \
        bcmath \
        pcntl \
    # Remove ferramentas de build após compilar (mantém imagem menor)
    && apk del build-base autoconf \
    && rm -rf /var/cache/apk/* /tmp/*

# ── Configuração do OPcache (otimizado para produção) ──────────────────────
RUN { \
        echo "opcache.enable=1"; \
        echo "opcache.memory_consumption=256"; \
        echo "opcache.interned_strings_buffer=16"; \
        echo "opcache.max_accelerated_files=20000"; \
        echo "opcache.validate_timestamps=0"; \
        echo "opcache.save_comments=1"; \
        echo "opcache.fast_shutdown=1"; \
    } > /usr/local/etc/php/conf.d/opcache.ini

# ── Configuração do PHP (limites e timezone) ───────────────────────────────
RUN { \
        echo "memory_limit=256M"; \
        echo "upload_max_filesize=64M"; \
        echo "post_max_size=64M"; \
        echo "max_execution_time=60"; \
        echo "date.timezone=America/Sao_Paulo"; \
        echo "expose_php=Off"; \
    } > /usr/local/etc/php/conf.d/rumo.ini

# ── Usuário não-root (segurança) ───────────────────────────────────────────
RUN addgroup -g "${WWWGROUP}" -S www \
    && adduser -u "${WWWUSER}" -S -G www www

# ── Diretório da aplicação ─────────────────────────────────────────────────
WORKDIR /var/www/html

# ── Copia vendor do stage anterior ────────────────────────────────────────
COPY --from=vendor --chown=www:www /app/vendor ./vendor

# ── Copia código-fonte (excluindo o que está no .dockerignore) ─────────────
COPY --chown=www:www . .

# ── Permissões de storage e cache ─────────────────────────────────────────
RUN mkdir -p storage/logs storage/framework/cache \
             storage/framework/sessions storage/framework/views \
             bootstrap/cache \
    && chmod -R 775 storage bootstrap/cache \
    && chown -R www:www storage bootstrap/cache

# ── nginx no mesmo container (sem root: pid, temporários e logs fora de /var)
COPY docker/nginx/nginx.conf /etc/nginx/nginx.conf
COPY docker/nginx/default.conf /etc/nginx/rumo-site.conf.template
RUN mkdir -p /var/lib/nginx /var/log/nginx /run/nginx \
    && chown -R www:www /var/lib/nginx /var/log/nginx /run/nginx

# ── Entrypoint: roda otimizações em runtime (precisa do .env) ─────────────
COPY --chown=www:www docker/entrypoint.sh /usr/local/bin/entrypoint.sh
COPY --chown=www:www docker/start-web.sh /usr/local/bin/start-web.sh
RUN chmod +x /usr/local/bin/entrypoint.sh /usr/local/bin/start-web.sh

USER www

ENV PORT=8080
EXPOSE 8080

HEALTHCHECK --interval=30s --timeout=10s --start-period=30s --retries=3 \
    CMD curl -fsS "http://127.0.0.1:${PORT}/up" > /dev/null || exit 1

ENTRYPOINT ["/usr/local/bin/entrypoint.sh"]
CMD ["/usr/local/bin/start-web.sh"]

# ─── Stage 3: Development (com extras de debug) ───────────────────────────
FROM production AS development

USER root

# xdebug para desenvolvimento
RUN apk add --no-cache --update linux-headers $PHPIZE_DEPS \
    && pecl install xdebug \
    && docker-php-ext-enable xdebug \
    && rm -rf /tmp/pear \
    && apk del $PHPIZE_DEPS

RUN { \
        echo "xdebug.mode=debug,develop"; \
        echo "xdebug.start_with_request=yes"; \
        echo "xdebug.client_host=host.docker.internal"; \
        echo "xdebug.client_port=9003"; \
        echo "xdebug.log=/tmp/xdebug.log"; \
    } > /usr/local/etc/php/conf.d/xdebug.ini

# Em dev, instalamos as dependências de desenvolvimento (Pail, Pint, etc)
COPY --from=vendor /usr/bin/composer /usr/bin/composer
RUN composer install --no-interaction --no-progress --no-scripts --prefer-dist --ignore-platform-reqs

# Em dev, o OPcache deve revalidar os arquivos em disco a cada request
# (necessário porque o código é montado via volume — validate_timestamps=0 em prod
#  significa que o container nunca detecta alterações nos arquivos PHP)
RUN echo "opcache.validate_timestamps=1" >> /usr/local/etc/php/conf.d/opcache.ini \
    && echo "opcache.revalidate_freq=0" >> /usr/local/etc/php/conf.d/opcache.ini

USER www

CMD ["/usr/local/bin/start-web.sh"]

# ─── Stage final: produção (é o que o Render builda) ─────────────────────
FROM production AS release
