# Transmission à php-fpm DERRIÈRE TRAEFIK (variante Dokploy, deploiement/dokploy/compose.yaml). Remplace fastcgi-symfony.inc.
# Politique : PHP ne croit AUCUN en-tête X-Forwarded-* (TRUSTED_PROXIES vide). nginx est la seule source de vérité :
#   - IP du client : module realip (default.conf), dernier élément de X-Forwarded-For (posé par Traefik) si la requête
#     vient d'une plage privée ; sinon l'IP du pair. REMOTE_ADDR est donc déjà l'IP réelle.
#   - schéma et port : le site n'est servi qu'en HTTPS par Traefik -> HTTPS on, port 443, forcés ici.
#   - tous les en-têtes de transfert d'origine sont vidés (un fastcgi_param HTTP_* remplace l'en-tête reçu).
# Un conteneur voisin qui joindrait nginx directement ne peut donc fausser ni le schéma ni les liens ; l'IP, elle, reste
# forgeable par lui : d'où « Isolated Deployment » dans Dokploy (aucun voisin sur le réseau de nginx).
fastcgi_pass php:9000;
include fastcgi_params;
fastcgi_param SCRIPT_FILENAME $realpath_root/index.php;
fastcgi_param SCRIPT_NAME /index.php;
fastcgi_param DOCUMENT_ROOT $realpath_root;
fastcgi_read_timeout 60s;
fastcgi_param HTTP_PROXY "";
fastcgi_param HTTPS on;
fastcgi_param REQUEST_SCHEME https;
fastcgi_param SERVER_PORT 443;
fastcgi_param REMOTE_ADDR $remote_addr;
fastcgi_param HTTP_X_FORWARDED_FOR "";
fastcgi_param HTTP_X_FORWARDED_PROTO "";
fastcgi_param HTTP_X_FORWARDED_HOST "";
fastcgi_param HTTP_X_FORWARDED_PORT "";
fastcgi_param HTTP_X_FORWARDED_PREFIX "";
fastcgi_param HTTP_FORWARDED "";
