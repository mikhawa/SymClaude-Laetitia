# 0014 — Préproduction sur le Dokploy du CF2M

[Retour à l'accueil](../../../README.md)

- **Date :** 2026-12-16
- **Statut :** acceptée le 2026-12-16 par l'utilisatrice (décisions du § 2 à § 9, audit court du 2026-12-16 compris)
- **Auteur :** agent `architecte`
- **Liens :** ADR 0008 (CSP, HSTS, en-têtes), **0009** (préproduction sur VPS : image, entrypoint, limites de la démo, durcissements ; amendement 13 qui renvoie ici), 0007 (back-office : action « marquer l'email vérifié »), 0013 (`PAYMENT_GATEWAY`, `fake` par défaut) ; `deploiement/dokploy/compose.yaml`, `deploiement/dokploy/env.exemple`, `docker/nginx/prod-proxy/`, `docker/php/entrypoint-prod.sh`, `Dockerfile`, `.github/workflows/ci.yml` ; `docs/devops/vps-preprod.md`

## Contexte

L'ADR 0009 prévoyait une préproduction sur un **VPS dédié** (nginx qui termine TLS avec certbot, `compose.prod.yaml`, `scripts/deployer.sh`, sauvegardes restic, crontab de l'hôte, vrai fournisseur SMTP). Il n'y a toujours pas de VPS. L'utilisatrice dispose en revanche d'un accès au **Dokploy du CF2M**, serveur de formation **partagé** avec d'autres applications, et d'une adresse : `laetitia.cf2m.tech`.

Dokploy change plusieurs hypothèses de l'ADR 0009 :

- **Traefik** occupe les ports 80 et 443 de l'hôte et termine TLS (Let's Encrypt) ; nginx ne peut plus publier de port ni gérer de certificat. Traefik est un **vrai proxy HTTP** : c'est précisément ce que l'ADR 0009 § 2 évitait (source du problème H1 : IP réelle et schéma).
- Les applications du serveur sont rattachées à un réseau commun (`dokploy-network`) : **des conteneurs voisins, hors de notre contrôle**, peuvent joindre directement les services rattachés à Traefik.
- Dokploy lit un fichier Compose depuis une branche du dépôt et prend ses variables dans l'onglet « Environment » (écrit en clair dans un `.env` sur le serveur) ; il **n'exécute pas de script de déploiement** et n'offre pas de crontab d'hôte, mais des « Schedules » et des « Volume Backups ».
- Aucun fournisseur SMTP n'est choisi.

Le travail a été fait sur la branche `preprod` (commits `202b07d` à `10904f0`) puis soumis à un audit court le 2026-12-16 (une faille haute H1, deux moyennes M1/M2, des basses B2, B4, B5 et un point sur les digests).

**Nouvel ADR plutôt qu'amendement de l'ADR 0009.** La variante VPS reste valable et inchangée ; la variante Dokploy en est une **seconde topologie**, avec son propre modèle de confiance (voisins sur le réseau du proxy), sa propre gestion de TLS, d'emails, de sauvegardes, de déploiement et d'ordonnancement. Plusieurs décisions **contredisent** l'ADR 0009 (Mailpit au lieu d'un SMTP, § 6 et « Alternatives écartées » ; étiquette au lieu du digest, amendement 4 ; Volume Backups au lieu de restic, § 13 point 7 ; proxy HTTP devant nginx, § 2). Les noter en amendements 13 à 20 d'une ADR déjà longue de douze amendements aurait rendu illisible ce qui vaut pour l'une ou l'autre variante. L'ADR 0009 reçoit seulement un amendement 13 de renvoi. Tout ce que l'ADR 0009 décide et que la présente ADR ne modifie pas **reste en vigueur pour Dokploy** (image et `Dockerfile`, durcissements de l'amendement 8, limites de la démo des amendements 5 et 7, CSP de l'amendement 9, `PAYMENT_GATEWAY` des amendements 11 et 12).

## Décision

### 1. Hébergement : Dokploy du CF2M, TLS par Traefik

- Préproduction publique à **https://laetitia.cf2m.tech/**, application Dokploy de type « Compose », fichier **`deploiement/dokploy/compose.yaml`** (autonome, dérivé de `compose.prod.yaml`).
- **Traefik termine TLS** avec Let's Encrypt (onglet « Domains » : service `nginx`, port 80, HTTPS activé). nginx écoute en **HTTP clair** sur le port 80, **sans port publié**, avec les gabarits de `docker/nginx/prod-proxy/` (sélectionnés par `NGINX_ENVSUBST_TEMPLATE_DIR=/etc/nginx/templates-proxy` ; l'image garde aussi les gabarits TLS de la variante VPS). Hôte inconnu : `444`. HSTS toujours envoyé (`NGINX_HSTS`, 300 s puis un an, jamais `preload`).
- **La variante VPS est conservée sans changement** : `compose.prod.yaml`, certbot, `scripts/deployer.sh`, `scripts/sauvegarder.sh` (restic), `scripts/crontab.exemple`. Les deux variantes partagent les mêmes images.
- **Raison :** un serveur disponible tout de suite, sans coût, avec TLS automatique ; la variante VPS reste prête si l'hébergement change.

### 2. Images : GHCR, par étiquette seule

- Images construites et publiées par la CI sur GHCR (`php-<sha>`, `nginx-<sha>`, branche `main`), comme pour la variante VPS. Dokploy les désigne par **`IMAGE` + `IMAGE_TAG`** (SHA complet du commit de `main`) ; `DIGEST_PHP` et `DIGEST_NGINX` (`@sha256:…`) sont **facultatifs** et vides par défaut.
- Dokploy lit `deploiement/dokploy/compose.yaml` sur la branche **`main`**. Mise à jour : vérifier que le job `image` de la CI est vert, changer `IMAGE_TAG`, « Redeploy ».
- **Risque accepté par l'utilisatrice** (point bas de l'audit) : une personne ayant le droit de publier sur le paquet GHCR peut déplacer une étiquette ; un redéploiement ou un redémarrage avec retéléchargement prendrait alors l'image réécrite. La variante VPS garde le déploiement par digest (ADR 0009, amendement 4). **Raison :** relever et recopier deux digests à chaque mise à jour, à la main dans une interface web, est une source d'erreur pour un démonstrateur ; les droits de publication sur GHCR sont limités au job `image` de `main`.

### 3. Emails : Mailpit dans la pile, confirmation manuelle

- Service **`mailpit`** (`axllent/mailpit:v1.35.0@sha256:…`) dans la pile : les emails sont **capturés, jamais envoyés**. Messages en mémoire seulement (tmpfs, 500 au plus), perdus au redémarrage. `MAILER_DSN=smtp://mailpit:1025` fixé par `deploiement/dokploy/compose.yaml`.
- **Garde-fou de l'entrypoint** : `MAILER_CAPTURE=1` (posé uniquement par `deploiement/dokploy/compose.yaml`) autorise **le seul DSN exact `smtp://mailpit:1025`** ; hors de ce mode, un DSN qui vise `mailpit` reste refusé, de même que `mailer:1025` et `localhost`.
- **Conséquence acceptée :** les visiteuses ne reçoivent jamais l'email de confirmation ; or un email non confirmé bloque la commande (ADR 0006). La confirmation se fait **à la main en back-office** (action « marquer l'email vérifié », ADR 0007). Les liens de réinitialisation de mot de passe ne parviennent pas non plus aux visiteuses.
- **Écart à l'ADR 0009** : son § 6 et ses « Alternatives écartées » rejetaient Mailpit en préproduction pour cette raison même ; l'utilisatrice l'accepte pour cette variante, faute de fournisseur SMTP. Le passage à un vrai SMTP plus tard = retirer `MAILER_CAPTURE` et `mailpit`, fournir `MAILER_DSN` (aucun changement de code).
- **Raison :** aucun fournisseur choisi ; pas d'envoi réel d'emails depuis un serveur de formation partagé.

### 4. Correctif H1 : IP réelle et schéma derrière Traefik, voisins non fiables

Constat de l'audit : les autres applications du serveur partagent le réseau de Traefik ; elles pouvaient joindre notre nginx et falsifier l'IP et le schéma, ce qui annulait la limitation des tentatives de connexion et les limiteurs, et permettait de manipuler les liens absolus des emails.

- **`TRUSTED_PROXIES` reste vide** : PHP ne croit **aucun** en-tête `X-Forwarded-*`. nginx est la seule source de vérité (`fastcgi-symfony-proxy.inc`, qui remplace `fastcgi-symfony.inc` dans cette variante) : `HTTPS on`, `REQUEST_SCHEME https`, `SERVER_PORT 443` **forcés**, et `HTTP_X_FORWARDED_FOR/PROTO/HOST/PORT/PREFIX` et `HTTP_FORWARDED` **vidés**. Un voisin qui joint nginx directement ne peut donc fausser ni le schéma, ni l'hôte (liste `SYMFONY_TRUSTED_HOSTS` + `444`), ni les liens.
- **IP du client par le module realip de nginx** : `set_real_ip_from` sur les plages privées (10/8, 172.16/12, 192.168/16), `real_ip_header X-Forwarded-For`, **`real_ip_recursive off`** : seul le **dernier** élément (celui que Traefik ajoute) est retenu, jamais un élément forgé en tête par le client. `REMOTE_ADDR` transmis à PHP est déjà l'IP réelle.
- **« Isolated Deployment » obligatoire** dans Dokploy (le réseau de nginx n'est partagé qu'avec Traefik, sans voisin), **contrôlé après chaque déploiement** (procédure dans `docs/devops/vps-preprod.md`).
- **Risque restant accepté :** l'IP réelle dépend de la bonne configuration de Traefik (qui doit ajouter, et non relayer tel quel, `X-Forwarded-For`) et de l'isolation ; un conteneur qui parviendrait à joindre nginx depuis une plage privée pourrait encore choisir l'IP vue par les limiteurs (pas le schéma, ni l'hôte).
- **Alternative écartée :** renseigner `TRUSTED_PROXIES` avec les plages privées — tout voisin du réseau deviendrait un proxy de confiance pour le schéma, l'hôte et le port.

### 5. Correctifs M1/M2 : interface Mailpit sur un sous-domaine, réseaux internes

- **Interface Mailpit sur `mailpit-laetitia.cf2m.tech`** (`MAILPIT_DOMAINE`), second domaine Dokploy vers `nginx:80` ; nginx la proxifie vers `mailpit:8025` (WebSocket compris) avec **les mêmes en-têtes de sécurité** que la boutique. **Origine distincte** : une faille XSS dans l'une ne touche pas l'autre (cookies, `same-origin`). Alternative écartée : `/mailpit` sous le domaine de la boutique (même origine).
- **Mailpit n'a aucun lien avec Traefik** : réseaux internes **`courrier`** (SMTP 1025 : `php`, `worker`) et **`courrier_ui`** (interface 8025 : `nginx`) seulement, `internal: true`.
- **`MP_UI_AUTH` (`MAILPIT_UI_AUTH`) est un secret de niveau administrateur** : on lit dans Mailpit les liens de réinitialisation de mot de passe de n'importe quel compte, y compris administrateur.
- **Risque accepté :** le SMTP de Mailpit reste joignable depuis nginx (Mailpit écoute sur toutes ses interfaces, et nginx partage `courrier_ui`) ; nginx n'exécute aucun code applicatif et n'est joignable de l'extérieur que par HTTP.

### 6. Déploiement : service `migrations`, Schedules Dokploy

- Dokploy n'exécute pas de script de déploiement : un service ponctuel **`migrations`** (même image php, `doctrine:migrations:migrate -n --allow-no-migration`, `restart: "no"`) tourne à chaque déploiement ; `php` et `worker` en dépendent en **`service_completed_successfully`** (et de `database` en `service_healthy`). Une migration en échec empêche donc le démarrage de la nouvelle version.
- **Correctif B2 :** `migrations` n'est que sur le réseau **`donnees`** (sans sortie) et reçoit l'**environnement réduit** `x-env-base` (ni Stripe, ni hébergeur, ni bandeau), juste ce qu'exige l'entrypoint.
- Règle de l'ADR 0009 § 4 maintenue : **migrations compatibles avec la version précédente** ; retour arrière = ancien `IMAGE_TAG`, sans annuler les migrations jouées.
- **Tâches planifiées : « Schedules » de Dokploy** au lieu de la crontab de l'hôte, mêmes commandes et mêmes fréquences que `scripts/crontab.exemple`, lancées dans le service `php` : `app:demo:reinitialiser-stock` (toutes les heures), `app:commandes:expirer` (toutes les heures), `app:demo:expedier-commandes` (15 min), `app:comptes:purger-non-confirmes --jours=7` (quotidien), `app:messenger:purger-echecs --jours=30` (quotidien). La ligne de sauvegarde restic n'a pas d'équivalent (§ 7).
- **Conséquence à connaître** (avec le § 3) : un compte qu'aucune administratrice n'a validé à la main est **supprimé après 7 jours** par la purge des comptes non confirmés (jamais un compte qui a des commandes, ni un administrateur).

### 7. Sauvegardes (B5) : Volume Backups Dokploy seulement

- Les **Volume Backups** de Dokploy (vers un stockage S3 **privé et chiffré**), sur `database_data` et `uploads`, sont les **seules sauvegardes** de cette variante ; ni restic, ni `scripts/sauvegarder.sh`.
- **Une sauvegarde à la main avant chaque mise à jour** (procédure écrite) ; **pas de sauvegarde automatique avant les migrations** (le service `migrations` ne la déclenche pas).
- **Risques acceptés :** une sauvegarde à chaud du volume MariaDB n'est pas un dump cohérent garanti ; l'oubli de la sauvegarde manuelle avant une migration fautive ferait perdre les données depuis la dernière sauvegarde planifiée. Acceptable pour une démo dont les données se reconstruisent (`app:demo:installer`).
- **Raison :** l'utilisatrice juge les Volume Backups suffisants pour une démo hébergée par le CF2M.

### 8. Secrets et configuration (B4)

- Toutes les variables viennent de l'onglet « Environment » (modèle versionné : `deploiement/dokploy/env.exemple`, sans aucun vrai secret) ; `deploiement/dokploy/compose.yaml` ne transmet à chaque conteneur que ce dont il a besoin (MariaDB ne voit pas `APP_SECRET`, l'application ne voit pas le mot de passe root). `APP_ENV=prod`, `APP_DEBUG=0`, `DEMO_BANDEAU=1`, `TRUSTED_PROXIES` vide, `MAILER_DSN`, `MAILER_CAPTURE` et `DEFAULT_URI=https://${DOMAINE}` sont **fixés** par le fichier, non modifiables dans l'interface.
- **Correctif B4 :** `DATABASE_URL` est construite par le Compose avec `MARIADB_PASSWORD` **sans encodage** ; ce mot de passe doit être **hexadécimal** (`openssl rand -hex 24`), et **l'entrypoint refuse de démarrer** si le mot de passe de `DATABASE_URL` contient un caractère à encoder (contrôle valable aussi pour la variante VPS).
- **Risque accepté :** l'onglet Environment est écrit **en clair** dans un fichier sur le serveur partagé, lisible par ses administrateurs (CF2M).

### 9. Image php : droits de l'entrypoint ; mentions légales

- `Dockerfile` : **`COPY --chmod=755`** de `docker/php/entrypoint-prod.sh`. Le fichier est en mode `100644` dans git ; l'image php publiée jusqu'ici avait donc un entrypoint non exécutable et était **probablement inutilisable** (constat à faire sur la prochaine image publiée : le conteneur `php` doit démarrer et afficher les messages de l'entrypoint). La correction dans le `Dockerfile` vaut pour les deux variantes et ne dépend plus du mode dans git.
- **Mentions légales :** hébergeur **CF2M** (`HEBERGEUR_NOM=CF2M`) ; **adresse à saisir** par l'utilisatrice dans `HEBERGEUR_ADRESSE` (elle ne doit pas être inventée). Vide, la page affiche le texte provisoire.

### 10. Invariants préservés

Aucune migration, aucun changement du workflow `order_process` ni de ses événements, de `PaymentGatewayInterface` (passerelle `fake` par défaut, ADR 0013), des montants en centimes, des UUIDv7 ni du snapshot `OrderItem`. Seules changent l'infrastructure (Compose, nginx, entrypoint, `Dockerfile`) et la procédure d'exploitation.

## Conséquences

- Deux variantes de préproduction à tenir à jour : toute évolution de `compose.prod.yaml` (nouveau service, variable, volume) ou de `docker/nginx/prod/` doit être reportée dans `deploiement/dokploy/compose.yaml` ou `docker/nginx/prod-proxy/`, et inversement. La CI valide les deux fichiers Compose (valeurs factices).
- Le parcours d'achat public exige une intervention de l'administratrice (validation de l'email) ; à annoncer sur le site ou dans la documentation de la démo si nécessaire (choix produit, non tranché ici).
- Mailpit contient des données personnelles de démonstration (adresses, liens à usage unique) : accès réservé, messages volatils.
- La sécurité des limiteurs (connexion, inscription, commandes) repose désormais sur l'isolation Dokploy et sur Traefik ; l'« Isolated Deployment » est un point de contrôle de chaque déploiement.
- Plus de vérification de provenance ni de digest à chaque mise à jour dans cette variante.
- `docs/devops/vps-preprod.md` (ou un document Dokploy dédié) doit décrire : création de l'application, deux domaines, Isolated Deployment, Environment, Schedules, Volume Backups et sauvegarde manuelle avant mise à jour, premier administrateur (`app:admin:creer`), données de démo (`app:demo:installer`), validation manuelle des emails, contrôle de l'IP réelle dans les journaux — à confier à `redacteur-docs`.

## Alternatives écartées

- **Amender l'ADR 0009** : voir « Contexte » (deux topologies parallèles, décisions contradictoires).
- **nginx qui termine TLS derrière Traefik en TCP (passthrough)** : certificats à gérer dans le conteneur (certbot sans accès à l'hôte), configuration Traefik hors du Compose ; le gain (supprimer le proxy HTTP) est obtenu plus simplement par le § 4.
- **`TRUSTED_PROXIES` sur les plages privées** : rendrait chaque voisin du réseau de confiance (§ 4).
- **Vrai fournisseur SMTP** : aucun choisi ; reste la cible d'une future vraie ouverture (§ 3).
- **Interface Mailpit sous `/mailpit`** ou exposée directement à Traefik : même origine que la boutique, ou SMTP joignable par les voisins (§ 5).
- **Digest obligatoire à chaque mise à jour** : refusé par l'utilisatrice (§ 2).
- **Sauvegarde automatique avant migration** (service ponctuel de dump avant `migrations`) : un service, un volume et une politique de rétention de plus ; les Volume Backups et la sauvegarde manuelle suffisent pour une démo (§ 7).
- **restic depuis un service de la pile** : dupliquerait les Volume Backups (§ 7).
- **`symfony/scheduler`** au lieu des Schedules : même raison que dans l'ADR 0009, les Schedules existent déjà.

## Choix produit ouverts (non tranchés)

- Information des visiteuses sur la validation manuelle de leur compte (bandeau, texte d'inscription) ou passage ultérieur à un SMTP.
- Adresse de l'hébergeur CF2M pour les mentions légales (à fournir par l'utilisatrice).
- Activation de Stripe en mode test sur cette préproduction (ADR 0013, reste `fake` par défaut).
- **Réseau du worker** : `worker` est aussi sur `web` (`networks: [web, donnees, courrier]`), comme dans `compose.prod.yaml`. Les réseaux `donnees` et `courrier` sont internes : sans `web`, il n'aurait aucune sortie, alors qu'il relit le PaymentIntent puis capture ou rembourse par l'API Stripe (`ConsumeRemoteEventMessage`, `PAYMENT_GATEWAY=stripe`). `php` (déjà sur `web`) garde sa sortie pour `NotCompromisedPassword` (HIBP) ; `migrations` n'a besoin que de la base.
