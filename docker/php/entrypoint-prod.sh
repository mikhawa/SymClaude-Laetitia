#!/bin/sh
# Point d'entrée de l'image de production : masque de création de fichiers restrictif, refus de démarrer avec une
# configuration de développement ou incomplète, puis commande.
#
# Masque : Vich et Liip créent les images en 0666 et les dossiers en 0777 « moins le masque » : avec 0022 on obtient
# 0644 et 0755 (audit B6). Le masque est hérité par FPM et par le worker Messenger.
#
# Garde-fou (audit B1) : une préproduction qui démarrerait avec les valeurs de .env figées dans l'image (APP_SECRET vide,
# mot de passe de base de dev, hôte « localhost ») serait pire qu'une panne. Sont refusés : variable vide ou, pour
# DATABASE_URL, MAILER_DSN, DEFAULT_URI et SYMFONY_TRUSTED_HOSTS, valeur de développement. APP_SECRET doit avoir au
# moins 32 caractères ; APP_ENV doit être « prod » et APP_DEBUG « 0 ».
# Passerelle de paiement : voir le contrôle PAYMENT_GATEWAY plus bas (clés Stripe de test seulement).
# Exception explicite : PROD_LOCAL=1, posée UNIQUEMENT par compose.prod-local.yaml (essai local de la pile de
# production, qui utilise légitimement « localhost » et Mailpit). Elle désactive seulement les refus de « localhost »
# et de « mailer:1025 » ; le mot de passe de dev de la base reste refusé dans tous les cas.
# Exception étroite : MAILER_CAPTURE=1, posée UNIQUEMENT par deploiement/dokploy/compose.yaml (préproduction Dokploy dont les emails
# sont capturés par un service Mailpit de la pile, jamais envoyés). Elle n'autorise QUE le DSN exact
# « smtp://mailpit:1025 » ; hors de ce mode, un DSN visant « mailpit » est refusé. « localhost » reste refusé.
set -eu
umask 0022

refuser() {
    echo "entrypoint-prod : $* Démarrage refusé." >&2
    exit 1
}

verifier_non_vide() {
    eval "valeur=\${$1:-}"
    [ -n "$valeur" ] || refuser "$1 est vide ou absente (secrets.env ou onglet Environment de Dokploy incomplet)."
}

# $1 = variable, $2 = fragment interdit (valeur de développement)
verifier_absent() {
    eval "valeur=\${$1:-}"
    case "$valeur" in
        *"$2"*) refuser "$1 contient une valeur de développement (« $2 »)." ;;
    esac
}

# Ne s'applique qu'aux commandes de l'application ; « sh », « tar »... lancés par les scripts d'exploitation
# (sauvegarde) passent aussi par ici et ont droit au même contrôle : une configuration invalide (secrets.env ou Environment de Dokploy) bloque tout.
[ "${APP_ENV:-}" = "prod" ] || refuser "APP_ENV vaut « ${APP_ENV:-} » (attendu : prod)."
[ "${APP_DEBUG:-}" = "0" ] || refuser "APP_DEBUG vaut « ${APP_DEBUG:-} » (attendu : 0)."

for v in APP_SECRET DATABASE_URL MAILER_DSN DEFAULT_URI SYMFONY_TRUSTED_HOSTS; do
    verifier_non_vide "$v"
done
[ "${#APP_SECRET}" -ge 32 ] || refuser "APP_SECRET est trop court (32 caractères au moins : openssl rand -hex 32)."

verifier_absent DATABASE_URL app_dev_password
# Le mot de passe de la base est inséré dans l'URL : il ne doit contenir que des caractères sûrs (hexadécimal, ou
# déjà encodé en pourcentage). Un « @ », « / », « + », « : » ou « $ » casserait l'URL ou serait mal décodé.
mdp_base="$(printf '%s' "$DATABASE_URL" | sed -n 's#^[A-Za-z][A-Za-z0-9+.-]*://[^:/@]*:\(.*\)@[^@]*$#\1#p')"
if [ -n "$mdp_base" ]; then
    printf '%s' "$mdp_base" | grep -Eq '^[A-Za-z0-9._~%-]+$' \
        || refuser "le mot de passe de DATABASE_URL contient des caractères à encoder (utiliser openssl rand -hex 24)."
fi
if [ "${PROD_LOCAL:-}" = "1" ]; then
    echo "entrypoint-prod : PROD_LOCAL=1, essai local : localhost et Mailpit autorisés." >&2
else
    verifier_absent MAILER_DSN "mailer:1025"
    verifier_absent MAILER_DSN "localhost"
    if [ "${MAILER_CAPTURE:-}" = "1" ]; then
        [ "$MAILER_DSN" = "smtp://mailpit:1025" ] || refuser "MAILER_CAPTURE=1 n'autorise que MAILER_DSN=smtp://mailpit:1025."
        echo "entrypoint-prod : MAILER_CAPTURE=1, emails capturés par Mailpit (aucun envoi réel)." >&2
    else
        verifier_absent MAILER_DSN "mailpit"
    fi
    verifier_absent DEFAULT_URI "localhost"
    verifier_absent SYMFONY_TRUSTED_HOSTS "localhost"
fi

# Passerelle de paiement (ADR 0013 § 10) : « fake » ou « stripe » seulement. Avec « stripe », la clé doit être une clé de
# TEST (sk_test_ ou rk_test_) et le secret de webhook présent (whsec_) ; les valeurs ne sont jamais affichées.
case "${PAYMENT_GATEWAY:-fake}" in
    fake) ;;
    stripe)
        case "${STRIPE_SECRET_KEY:-}" in
            sk_test_?*|rk_test_?*) ;;
            *) refuser "PAYMENT_GATEWAY=stripe exige STRIPE_SECRET_KEY de test (sk_test_… ou rk_test_…) dans secrets.env ou l'Environment de Dokploy." ;;
        esac
        case "${STRIPE_WEBHOOK_SECRET:-}" in
            whsec_?*) ;;
            *) refuser "PAYMENT_GATEWAY=stripe exige STRIPE_WEBHOOK_SECRET (whsec_…) dans secrets.env ou l'Environment de Dokploy." ;;
        esac
        ;;
    *) refuser "PAYMENT_GATEWAY doit valoir « fake » ou « stripe »." ;;
esac

exec docker-php-entrypoint "$@"
