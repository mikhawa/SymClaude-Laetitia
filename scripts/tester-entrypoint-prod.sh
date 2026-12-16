#!/bin/sh
# Teste le garde-fou de docker/php/entrypoint-prod.sh sur MAILER_DSN / MAILER_CAPTURE (aucun conteneur : l'entrypoint
# est exécuté avec « exec docker-php-entrypoint » remplacé par un simple marqueur). Sortie non nulle au premier écart.
set -eu
cd "$(dirname "$0")/.."
tmp="$(mktemp)"
trap 'rm -f "$tmp"' EXIT
sed 's/^exec docker-php-entrypoint.*/echo PASSE/' docker/php/entrypoint-prod.sh > "$tmp"
[ "$(grep -c PASSE "$tmp")" -eq 1 ] || { echo "Marqueur introuvable : entrypoint modifié ?" >&2; exit 2; }

echec=0
# $1 = ok|ko ; suite = variables supplémentaires
essai() {
    attendu="$1"; shift
    sortie="$(env -i PATH="$PATH" APP_ENV=prod APP_DEBUG=0 APP_SECRET=0123456789abcdef0123456789abcdef \
        DATABASE_URL='mysql://app:x@database:3306/app' DEFAULT_URI='https://demo.exemple.org' \
        SYMFONY_TRUSTED_HOSTS='^demo\.exemple\.org\z' "$@" sh "$tmp" php-fpm 2>&1 || true)"
    case "$sortie" in *PASSE*) obtenu=ok ;; *) obtenu=ko ;; esac
    if [ "$obtenu" = "$attendu" ]; then echo "ok   : $* (attendu $attendu)"; else echo "ECHEC: $* (attendu $attendu, obtenu $obtenu)" >&2; echec=1; fi
}

essai ok MAILER_DSN=smtp://mailpit:1025 MAILER_CAPTURE=1
essai ko MAILER_DSN=smtp://mailpit:1025
essai ko MAILER_DSN=smtp://mailpit:1025 MAILER_CAPTURE=0
essai ko MAILER_DSN=smtp://mailpit:1025/x MAILER_CAPTURE=1
essai ko MAILER_DSN=smtp://u:p@evil.example:25 MAILER_CAPTURE=1
essai ko MAILER_DSN=smtp://mailer:1025 MAILER_CAPTURE=1
essai ko MAILER_DSN=smtp://localhost:1025 MAILER_CAPTURE=1
essai ko MAILER_DSN=smtp://mailpit:1025 MAILER_CAPTURE=1 DATABASE_URL='mysql://app:app_dev_password@database/app'
essai ok MAILER_DSN=smtp://u:p@smtp.exemple.org:587
essai ok MAILER_DSN=smtp://u:p@smtp.exemple.org:587 DATABASE_URL='mysql://app:0f3a9c@database:3306/app?serverVersion=11.4.0-MariaDB&charset=utf8mb4'
essai ok MAILER_DSN=smtp://u:p@smtp.exemple.org:587 DATABASE_URL='mysql://app:a%40b@database:3306/app'
essai ko MAILER_DSN=smtp://u:p@smtp.exemple.org:587 DATABASE_URL='mysql://app:a@b@database:3306/app'
essai ko MAILER_DSN=smtp://u:p@smtp.exemple.org:587 DATABASE_URL='mysql://app:a+b@database:3306/app'
essai ko MAILER_DSN=smtp://u:p@smtp.exemple.org:587 DATABASE_URL='mysql://app:a/b$c@database:3306/app'
essai ok PROD_LOCAL=1 MAILER_DSN=smtp://mailer:1025
exit "$echec"
