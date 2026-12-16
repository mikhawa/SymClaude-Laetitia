# syntax=docker/dockerfile:1
#
# Dockerfile multi-étapes (ADR 0009 § 3). Aucun Node.js : le front passe par AssetMapper.
#
#   php-base    PHP 8.5-fpm + extensions (intl, pdo_mysql, zip, gd, pcntl) -- socle commun
#   dev         php-base + pcov, git, Composer, utilisateur aligné sur l'hôte (compose.yaml, code monté)
#   build       Composer sans paquets --dev, cache de production réchauffé, assets compilés
#   prod        image « php » de production (php-fpm et worker Messenger), code figé et non inscriptible
#   nginx-prod  image « nginx » de production (fichiers publics compilés seulement, aucun source PHP)
#
# Construction : docker build --target prod -t maison-clavier:php-<sha> .
#                docker build --target nginx-prod -t maison-clavier:nginx-<sha> .
# Les images de base sont épinglées par digest (relevés le 2026-12-04) ; Dependabot (écosystème « docker »)
# propose leur mise à jour. Pour relever un digest : docker buildx imagetools inspect <image:tag>

# ---------------------------------------------------------------------------------------------------------
FROM composer:2@sha256:7300b1d7254fa3d1db0d6b30f006f7898fc768f28db6720607cb66e59566032f AS composer-bin

# ---------------------------------------------------------------------------------------------------------
FROM php:8.5-fpm@sha256:d553ecd923f2c205b416b0823015d9dc1553ac6f45cc9eda534eccb5fa7fd1d9 AS php-base

# Compilation des extensions avec les paquets -dev, puis retrait de ces paquets en gardant les bibliothèques
# d'exécution réellement liées (schéma des images officielles) : l'image reste petite. OPcache est intégré à PHP 8.5.
# pcntl : le worker Messenger s'arrête proprement sur SIGTERM au lieu d'être tué en plein envoi.
# Les caches APT (montages de cache BuildKit) ne font pas partie de l'image : ils évitent seulement de
# retélécharger les paquets quand une construction est relancée (réseau lent).
RUN --mount=type=cache,target=/var/cache/apt,sharing=locked \
    --mount=type=cache,target=/var/lib/apt,sharing=locked \
    set -eux; \
    rm -f /etc/apt/apt.conf.d/docker-clean; \
    echo 'Binary::apt::APT::Keep-Downloaded-Packages "true";' > /etc/apt/apt.conf.d/keep-cache; \
    savedAptMark="$(apt-mark showmanual)"; \
    apt-get update; \
    apt-get install -y --no-install-recommends libicu-dev libzip-dev libpng-dev libjpeg-dev libfreetype6-dev libwebp-dev; \
    docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp; \
    docker-php-ext-install -j"$(nproc)" intl pdo_mysql zip gd pcntl; \
    apt-mark auto '.*' > /dev/null; \
    [ -z "$savedAptMark" ] || apt-mark manual $savedAptMark; \
    find /usr/local -type f -executable -exec ldd '{}' ';' \
        | awk '/=>/ { so = $(NF-1); if (index(so, "/usr/local/") == 1) { next }; gsub("^/(usr/)?", "", so); print so }' \
        | sort -u \
        | xargs -r dpkg-query --search \
        | grep -v "^diversion by " \
        | cut -d: -f1 \
        | sort -u \
        | xargs -r apt-mark manual; \
    apt-get purge -y --auto-remove -o APT::AutoRemove::RecommendsImportant=false; \
    php --version; php -m | grep -E '^(intl|pdo_mysql|zip|gd|pcntl|Zend OPcache)$'

# ---------------------------------------------------------------------------------------------------------
FROM php-base AS dev

ARG UID=1000
ARG GID=1000

RUN --mount=type=cache,target=/var/cache/apt,sharing=locked \
    --mount=type=cache,target=/var/lib/apt,sharing=locked \
    apt-get update && apt-get install -y --no-install-recommends git unzip

# pcov : mesure de couverture de tests. RÉSERVÉ À CETTE ÉTAPE : ne jamais l'installer dans `prod`.
RUN pecl install pcov && docker-php-ext-enable pcov

COPY --from=composer-bin /usr/bin/composer /usr/bin/composer

# Utilisateur aligné sur l'UID/GID de l'hôte (évite les fichiers root dans le dépôt)
RUN (getent group ${GID} || groupadd -g ${GID} app) \
    && useradd -m -u ${UID} -g ${GID} -s /bin/bash app \
    && sed -i 's/^user = .*/user = app/; s/^group = .*/group = app/' /usr/local/etc/php-fpm.d/www.conf

ENV COMPOSER_HOME=/home/app/.composer
USER app
WORKDIR /var/www/html

# ---------------------------------------------------------------------------------------------------------
FROM php-base AS build

COPY --from=composer-bin /usr/bin/composer /usr/bin/composer

ENV APP_ENV=prod \
    APP_DEBUG=0 \
    COMPOSER_ALLOW_SUPERUSER=1 \
    COMPOSER_NO_INTERACTION=1

WORKDIR /app

# 1. Dépendances seules (couche mise en cache tant que composer.lock ne change pas).
COPY composer.json composer.lock symfony.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-progress

# 2. Code, puis autoload optimisé sans paquets --dev (classmap autoritaire : aucun accès disque pour trouver une classe).
COPY . .
RUN composer dump-autoload --no-dev --optimize --classmap-authoritative

# 3. Valeurs NON sensibles de .env figées dans .env.local.php (APP_SECRET y est vide). Les variables d'environnement
#    réelles (secrets.env) l'emportent toujours. Puis ressources publiques, cache de production réchauffé.
#    Valeurs factices : elles ne servent qu'à compiler le conteneur et ne sont écrites dans aucun fichier de l'image.
RUN composer dump-env prod \
    && APP_SECRET=construction-sans-valeur php bin/console assets:install public --env=prod \
    && APP_SECRET=construction-sans-valeur php bin/console asset-map:compile --env=prod \
    && APP_SECRET=construction-sans-valeur php bin/console cache:warmup --env=prod \
    && APP_SECRET=construction-sans-valeur php bin/console lint:container --env=prod \
    && rm -rf var/log/* docker bin/phpunit \
    && find public -type d -exec chmod 755 {} + && find public -type f -exec chmod 644 {} +

# ---------------------------------------------------------------------------------------------------------
FROM php-base AS prod

# libfcgi-bin : `cgi-fcgi`, pour le contrôle de santé de php-fpm (aucun autre outil : ni Composer, ni git, ni pcov).
RUN --mount=type=cache,target=/var/cache/apt,sharing=locked \
    --mount=type=cache,target=/var/lib/apt,sharing=locked \
    apt-get update && apt-get install -y --no-install-recommends libfcgi-bin \
    && cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini" \
    # Le conteneur tourne sous « app » : les directives user/group du pool par défaut seraient ignorées.
    && sed -i 's/^user = /;user = /; s/^group = /;group = /' /usr/local/etc/php-fpm.d/www.conf \
    && groupadd -g 1000 app \
    && useradd -u 1000 -g app -M -d /nonexistent -s /usr/sbin/nologin app

COPY docker/php/conf.d/prod.ini /usr/local/etc/php/conf.d/zz-prod.ini
COPY docker/php/fpm/zz-prod.conf /usr/local/etc/php-fpm.d/zz-prod.conf
# --chmod : le mode du fichier versionné (100644 dans ce dépôt) ne doit pas décider de l'exécutabilité du point d'entrée.
COPY --chmod=755 docker/php/entrypoint-prod.sh /usr/local/bin/entrypoint-prod

ENV APP_ENV=prod \
    APP_DEBUG=0

# Le code appartient à root et n'est pas modifiable par l'utilisateur d'exécution. Seuls var/ et les points de
# montage des volumes (uploads, miniatures, état partagé) appartiennent à « app » (un volume nommé vierge hérite
# du propriétaire du dossier de l'image).
COPY --from=build --chown=root:root /app /var/www/html
WORKDIR /var/www/html
# /var/www/html est créé par l'image php officielle en 1777 (www-data) : on le reprend à root, en 0755.
RUN chown root:root /var/www/html && chmod 755 /var/www/html \
    && mkdir -p var/log var/share public/uploads/products public/media/cache \
    && chown -R app:app var public/uploads public/media \
    && chmod 755 var public/uploads public/uploads/products public/media public/media/cache

LABEL org.opencontainers.image.title="Maison Clavier (php)" \
      org.opencontainers.image.description="Application Symfony : php-fpm et worker Messenger (préproduction)"

USER app
EXPOSE 9000
ENTRYPOINT ["entrypoint-prod"]
CMD ["php-fpm"]

# ---------------------------------------------------------------------------------------------------------
FROM nginx:1.30-alpine@sha256:f0727776f9401cbf050049551a438f4a5343b007220b14c9432af54a0bb9a849 AS nginx-prod

# Fichiers publics compilés de la même construction que l'image php (URL versionnées identiques). Aucun source
# PHP : le contrôleur frontal n'est pas copié (nginx ne fait que transmettre à php-fpm).
COPY --from=build /app/public /var/www/html/public
# Les points de montage des volumes « uploads » et « media_cache » appartiennent à l'utilisateur 1000 (« app » dans
# l'image php) : un volume nommé vierge hérite du propriétaire du dossier de la PREMIÈRE image qui le monte, et c'est
# php qui y écrit. Le journal d'accès par défaut de nginx.conf (format « main » : chaîne de requête et référent, donc
# jetons de vérification d'email) est supprimé : seul celui de default.conf.template reste (sans chaîne de requête).
RUN rm -f /var/www/html/public/index.php \
    && mkdir -p /var/www/acme /var/www/html/public/uploads/products /var/www/html/public/media/cache \
    && chown 1000:1000 /var/www/html/public/uploads /var/www/html/public/uploads/products /var/www/html/public/media /var/www/html/public/media/cache \
    && sed -i '/^[[:space:]]*access_log /d' /etc/nginx/nginx.conf \
    && ! grep -q 'access_log' /etc/nginx/nginx.conf

# Gabarits : l'image officielle substitue les variables au démarrage (filtre dans compose.prod.yaml).
COPY docker/nginx/prod/default.conf.template /etc/nginx/templates/default.conf.template
COPY docker/nginx/prod/en-tetes.inc.template /etc/nginx/templates/en-tetes.inc.template
COPY docker/nginx/prod/fastcgi-symfony.inc /etc/nginx/fastcgi-symfony.inc
# Variante « derrière un proxy inverse » (Dokploy/Traefik : HTTP clair sur le port 80, sans TLS) : gabarits dans un
# AUTRE dossier, jamais chargés par défaut. Sélection : NGINX_ENVSUBST_TEMPLATE_DIR=/etc/nginx/templates-proxy
# (deploiement/dokploy/compose.yaml). Sans cette variable, rien ne change pour compose.prod.yaml.
COPY docker/nginx/prod-proxy/default.conf.template /etc/nginx/templates-proxy/default.conf.template
COPY docker/nginx/prod-proxy/en-tetes.inc.template /etc/nginx/templates-proxy/en-tetes.inc.template
COPY docker/nginx/prod-proxy/fastcgi-symfony-proxy.inc /etc/nginx/fastcgi-symfony-proxy.inc

LABEL org.opencontainers.image.title="Maison Clavier (nginx)" \
      org.opencontainers.image.description="nginx : TLS, fichiers statiques, FastCGI vers php-fpm (préproduction)"
