# 0009 — Préproduction sur VPS

[Retour à l'accueil](../../../README.md)

- **Date :** 2026-12-04
- **Statut :** acceptée le 2026-12-04 par l'utilisatrice, avec toutes les recommandations du § 12 (réponses au § 13) ; amendée le 2026-12-07 après implémentation (§ 14) et le 2026-12-14 (amendements 11 et 12 : `PAYMENT_GATEWAY` lu depuis `deploiement.env`, contrôles de l'entrypoint, ADR 0013) ; le 2026-12-16 (amendement 13 : variante Dokploy du CF2M, décrite par l'ADR 0014)
- **Auteur :** agent `architecte`
- **Liens :** ADR 0006 (workflow, décrément atomique), 0007 (back-office), 0008 (CSP, HSTS, `Permissions-Policy`, COOP) ; `PLAN.md` étape 13 ; audits de sécurité des étapes 7, 10, 11 et 12 (reports H1, H2, M4, B2, B3, B6, M2 de la CI) ; `docs/devops/docker-setup.md`, `docs/devops/github-actions.md`

## Contexte

L'étape 13 prépare une **préproduction publique** : un démonstrateur (paiement simulé, `PAYMENT_GATEWAY=fake`) ouvert à tous sur Internet. Il n'y a **pas encore de VPS ni de nom de domaine** (choix de l'utilisatrice) : on prépare tout ce qui ne dépend pas du serveur, pour qu'il suffise ensuite de l'appliquer. **Claude ne se connecte jamais au serveur** ; l'utilisatrice lance les commandes.

État constaté dans le dépôt le 2026-12-04 (branche `feature/12/qualité-sécurité`) :

- `compose.yaml` ne décrit que le **dev** : montages du code (`./:/var/www/html`), phpMyAdmin, Mailpit (`axllent/mailpit:latest`), `nginx:1.27-alpine` (non épinglée, branche périmée), MariaDB avec le script d'init des bases de test.
- `docker/php/Dockerfile` : une seule étape (dev), contexte `./docker/php` (le code n'est pas copié dans l'image), pcov installé, **pas de `pcntl`**, pas de `php.ini-production`.
- nginx : `server_name localhost 127.0.0.1`, hôte par défaut en `444`, en-têtes dans `security-headers.conf`, journal d'accès par défaut (`$request` contient la chaîne de requête).
- L'image officielle `php:*-fpm` active un journal d'accès FPM (`access.log = /proc/self/fd/2` dans `docker.conf`) dont le format contient la chaîne de requête.
- Messenger : `SendEmailMessage` routé en `async` (transport `doctrine://default`, table `messenger_messages` migrée), mais en `sync` en dev et test ; **aucun worker** n'existe.
- `OrderConfirmationMailer` place **l'entité `Order`** dans le contexte du `TemplatedEmail` : un message asynchrone sérialise ce contexte (entité Doctrine, objets paresseux), ce qui casse ou alourdit l'envoi par le worker.
- Monolog `when@prod` : `fingers_crossed` vers `php://stderr` en JSON ; en cas d'erreur, le tampon vide aussi les messages `request` (« Matched route… ») qui contiennent l'URI et les paramètres de route. Deux routes portent un jeton : `/mot-de-passe-oublie/reinitialiser/{token}` (chemin) et `/inscription/verifier?expires=…&signature=…&token=…` (chaîne de requête).
- Symfony 7.4 range le cache applicatif (`cache.app`, donc les limiteurs et le signal `messenger:stop-workers`) dans `%kernel.share_dir%/pools/app` (`APP_SHARE_DIR=var/share`) et, quand un gestionnaire de fichiers est choisi, les sessions dans `%kernel.share_dir%/sessions`. `symfony/lock` n'est pas installé.
- `framework.trusted_proxies` lit `TRUSTED_PROXIES` (vide).
- `config/services.yaml` charge **tout** `src/` ; `src/DataFixtures` (étend `Doctrine\Bundle\FixturesBundle\Fixture`), `src/Factory` et `src/Story` (Foundry) dépendent de paquets `--dev`. `ProductImageGenerator`, `PianoCamera`, `PianoCanvas` et `IdentifiantDeDemo` sont dans `App\DataFixtures` mais **ne dépendent que de GD et de Vich** (`ReplacingFile`), présents en production. Le catalogue de démo (12 pianos) est une constante privée d'`AppStory` (Foundry). `GardeEnvironnement` refuse les fixtures hors `dev`/`test`.
- L'importmap (`@hotwired/stimulus`, `@hotwired/turbo`) est téléchargée depuis jsDelivr par `importmap:install` dans `assets/vendor/`, **ignoré par git** ; AssetMapper 7.4 ne gère pas d'attribut d'intégrité pour ces paquets (seulement pour le polyfill, désactivé).
- `.env` (versionné) définit des valeurs **non vides** de `DATABASE_URL` et `MAILER_DSN`, et `APP_SECRET=` vide. Dans `EnvVarProcessor`, une valeur non vide issue de `.env` est trouvée **avant** le coffre de secrets (seule une valeur vide laisse la main au coffre).
- Le pied de page et les emails mentionnent déjà « boutique de démonstration » ; la page de paiement affiche « Simulation, aucun paiement réel ».
- `NotCompromisedPassword` est absent de tous les DTO (audit de l'étape 12).

## Décision

### 1. Topologie : un fichier `compose.prod.yaml` autonome

**Options.** (a) Surcharge `compose.yaml` + `compose.override.prod.yaml` ; (b) fichier `compose.prod.yaml` **autonome** ; (c) orchestrateur (Swarm, k3s).

**Décision : (b).** Le fichier de dev est fait de montages du code, de phpMyAdmin, de Mailpit et de ports de confort : une surcharge devrait en retirer la moitié (`!reset`), source d'erreurs silencieuses (un port ou un montage oublié en production). Un fichier autonome se lit seul et se vérifie par `docker compose -f compose.prod.yaml config`.

Nom de projet Compose : `maison-clavier`. Services :

| Service | Image | Rôle | Réseaux | Ports publiés |
|---|---|---|---|---|
| `nginx` | `…-nginx:<sha>` (§ 3) | TLS, fichiers statiques, FastCGI vers `php` | `web` | **80, 443** (les seuls) |
| `php` | `…-php:<sha>` (§ 3) | php-fpm | `web`, `donnees` | aucun |
| `worker` | même image que `php` | `messenger:consume async --time-limit=3600 --memory-limit=128M`, `restart: unless-stopped`, `stop_grace_period: 30s` | `web`, `donnees` | aucun |
| `database` | `mariadb:11.4@sha256:…` | base | `donnees` | **aucun** |

- **Réseaux** : `donnees` en `internal: true` (aucune sortie vers Internet, inaccessible à nginx) ; `web` réseau ordinaire, car `php` et `worker` ont besoin de sortir (SMTP du fournisseur d'emails, API de `NotCompromisedPassword`).
- **Volumes nommés** : `database_data` ; `uploads` (`public/uploads/products`, écrit par `php`, lu par `nginx`) ; `media_cache` (`public/media/cache`, écrit par Liip dans `php`, lu par `nginx`) ; `share` (`var/share` : sessions, limiteurs, signal d'arrêt des workers ; monté dans `php` **et** `worker`). Le code et `var/cache/prod` restent dans l'image.
- **Sessions** : `when@prod` fixe explicitement `handler_id: session.handler.native_file` et `save_path: '%kernel.share_dir%/sessions'` (survivent aux déploiements, ne dépendent plus du `/tmp` du conteneur).
- **Pas de Redis.** Sur un seul serveur avec un seul conteneur `php`, le cache fichiers de `var/share` (volume) est déjà **partagé** par tous les processus FPM et par le worker, et **persistant** d'un déploiement à l'autre : c'est exactement ce que demandait « limiteurs partagés » (H1). Redis ne se justifie qu'avec plusieurs conteneurs `php` ou plusieurs serveurs ; à reconsidérer alors (avec `symfony/lock`). Sans verrou, un limiteur peut laisser passer une ou deux requêtes de plus en cas de rafale strictement simultanée : accepté pour une démo.
- **Journaux** : pilote `json-file` avec `max-size: 10m`, `max-file: 5` sur chaque service, déclaré dans `compose.prod.yaml` (versionné, pas de réglage du démon à oublier).
- **Contrôles de santé** : `database` (`healthcheck.sh`, comme en dev) ; `php` (pool FPM `ping.path = /fpm-ping`, interrogé par `nginx` ; voir § 9) ; `nginx` dépend de `php` en `service_healthy`, `php` et `worker` de `database` en `service_healthy`.
- **Arborescence sur le serveur** : `/srv/maison-clavier/` contient `compose.prod.yaml`, les scripts de `docker/prod/`, un fichier `.env` (non secret : `IMAGE_TAG`, `DOMAINE`, `NGINX_HSTS`) et `secrets.env` (§ 5). Aucun code source n'est nécessaire sur le serveur. *(Voir amendements 1 et 2 : scripts dans `scripts/`, fichiers `deploiement.env`, `secrets.env`, `secrets-db.env`, `restic.env`.)*

### 2. TLS : nginx + certbot (méthode webroot)

**Options.** (a) nginx + certbot ; (b) Caddy (TLS automatique) ; (c) proxy ou répartiteur TLS du fournisseur.

**Décision : (a).**

- La configuration nginx existe et est auditée (hôte par défaut `444`, en-têtes, `client_max_body_size`, aucun PHP hors `index.php`) : on la complète au lieu d'en écrire une autre.
- **nginx termine TLS et parle FastCGI à php-fpm : il n'y a aucun proxy HTTP entre le client et Symfony.** `REMOTE_ADDR` reçu par PHP est l'IP du client et `HTTPS=on` est transmis par `fastcgi_params`. **`TRUSTED_PROXIES` reste donc vide**, ce qui règle H1 sans faire confiance à aucun en-tête `X-Forwarded-*` (ceux envoyés par un client sont ignorés). Si un jour un CDN ou un répartiteur est ajouté devant, `TRUSTED_PROXIES` devra être renseigné avec ses seules adresses.
- **Certbot installé sur l'hôte** (paquet du système, minuteur de renouvellement fourni), méthode **webroot** : répertoire `/srv/maison-clavier/acme` monté en lecture seule dans nginx (`location ^~ /.well-known/acme-challenge/`), `/etc/letsencrypt` monté en lecture seule. Crochet de déploiement certbot : `docker compose -f … exec nginx nginx -s reload`. Premier certificat : `certbot certonly --standalone` avant le premier démarrage (port 80 encore libre), puis `certbot reconfigure --webroot -w /srv/maison-clavier/acme` pour que les renouvellements se fassent sans arrêter nginx.
- Réglages TLS : profil « intermediate » de Mozilla (TLS 1.2 et 1.3), HTTP/2, redirection 301 de tout HTTP vers HTTPS sauf le défi ACME, **pas d'agrafage OCSP** (Let's Encrypt a abandonné OCSP en 2025).
- **HSTS par étapes** (cohérent avec l'ADR 0008 § 8) : variable `NGINX_HSTS` substituée dans le gabarit nginx — vide en local (nginx n'envoie pas un en-tête de valeur vide), `max-age=300` pendant la validation de HTTPS, puis `max-age=31536000; includeSubDomains` après une à deux semaines sans incident ; **jamais `preload`**.
- **Répartition des en-têtes** (complète l'ADR 0008 § 1) :

| En-tête | Posé par | Où |
|---|---|---|
| `Content-Security-Policy` complète (nonce), bloquante | Symfony (nelmio) | toutes les réponses Symfony ; `upgrade-insecure-requests` en `when@prod` seulement |
| `Content-Security-Policy: frame-ancestors 'none'`, `X-Frame-Options`, `nosniff`, `Referrer-Policy` | nginx (`security-headers.inc`) | bloc `server` HTTPS et chaque `location` qui a ses propres `add_header` |
| `Strict-Transport-Security`, `Permissions-Policy` (`camera=(), microphone=(), geolocation=(), payment=(), usb=()` ; **`autoplay` non restreint**, le son des pianos en dépend), `Cross-Origin-Opener-Policy: same-origin` | nginx | bloc `server` HTTPS uniquement |
| `X-Robots-Tag: noindex, nofollow` | nginx | préproduction seulement (§ 8) |

- `upgrade-insecure-requests` n'est mis qu'en `when@prod`, pour ne pas réécrire en `https` les ressources du dev servi en HTTP.
- Passage de la CSP de `report` à `enforce` dans **tous les environnements** (le dev voit ainsi les blocages avant la préproduction) ; décision sur `style-src-attr` selon les rapports, comme prévu par l'ADR 0008 § 6.

### 3. Image et construction

**Dockerfile multi-étapes unique, à la racine** (`Dockerfile`, contexte `.`, avec un `.dockerignore` strict : `.git`, `var/`, `vendor/`, `.env.local`, `.env.*.local`, `public/uploads/*`, `public/media/`, `public/assets/`, `documentation-dev/`, `CONVERSATION.md`, `.claude/`, `tests/`, caches d'outils). Étapes :

1. **`php-base`** : `php:8.5-fpm@sha256:…` + extensions `intl pdo_mysql zip gd` (OPcache intégré à PHP 8.5) + **`pcntl`** (le worker Messenger s'arrête alors proprement sur `SIGTERM` au lieu d'être tué en plein envoi).
2. **`dev`** : `php-base` + pcov + git/unzip + Composer + utilisateur aligné sur `HOST_UID`/`HOST_GID` (comportement actuel inchangé). `compose.yaml` passe à `build: { context: ., target: dev }`.
3. **`build`** : Composer (`composer:2@sha256:…`), `composer install --no-dev --no-scripts --prefer-dist`, copie du code, `composer dump-autoload --no-dev --optimize --classmap-authoritative`, `composer dump-env prod` (n'embarque que les valeurs **non sensibles** de `.env`), `assets:install public`, `asset-map:compile`, `cache:warmup` en `APP_ENV=prod APP_DEBUG=0`, `lint:container`.
4. **`prod`** (image `php`) : `php-base` + `php.ini-production` copié en `php.ini` + `docker/php/conf.d/prod.ini` (`expose_php=Off`, `display_errors=Off`, `log_errors=On`, `memory_limit=256M`, `upload_max_filesize=5M`, `post_max_size=8M`, `date.timezone=Europe/Paris`, `opcache.validate_timestamps=0`, `opcache.memory_consumption=256`, `opcache.max_accelerated_files=20000`, `realpath_cache_size=4096K`) + pool `docker/php/fpm/zz-prod.conf` (`access.log = /dev/null`, `ping.path = /fpm-ping`, `pm` dimensionné pour un petit VPS). **Ni pcov, ni Composer, ni git.** Le code (`COPY --from=build`) appartient à **root** et n'est pas modifiable par l'utilisateur d'exécution ; seuls `var/` et les points de montage des volumes appartiennent à `app` (UID fixe 1000). `ENV APP_ENV=prod APP_DEBUG=0`. Point d'entrée `docker/php/entrypoint-prod.sh` : `umask 0022` puis `exec "$@"` (B6 : Vich et Liip créent alors des fichiers en 0644 et des dossiers en 0755, car ils appliquent `0666/0777 & ~umask`).
5. **`nginx-prod`** : `nginx:<branche stable courante>-alpine@sha256:…` + `COPY --from=build /app/public /var/www/html/public` (fichiers publics compilés seulement, aucun source PHP) + gabarits `docker/nginx/prod/*.template` (substitution des variables par l'image officielle au démarrage). Les fichiers inclus portent l'extension `.inc` pour ne pas être chargés deux fois par `conf.d/*.conf`.

Les deux images sortent **de la même construction**, donc `public/assets/` est identique dans `php` (qui génère les URL versionnées) et dans `nginx` (qui sert les fichiers).

**Importmap (M2 de la CI).** `assets/vendor/` est **versionné** (retiré du `.gitignore`) : la construction ne télécharge plus rien, le contenu exact des paquets JavaScript est figé dans git et toute mise à jour (`importmap:update`) apparaît dans un diff relisible. `importmap:audit` reste en CI. Associé à `asset-map:compile` exécuté une seule fois par construction, cela règle l'intégrité des assets sans attribut SRI (non pris en charge par AssetMapper 7.4 pour ces paquets).

**Images épinglées par digest** : `php`, `composer`, `nginx`, `mariadb` (déjà fait en CI). Dependabot reçoit l'écosystème `docker` (répertoire racine pour le `Dockerfile`) et `docker-compose` si disponible, sinon relevé manuel documenté. Plus de `latest` nulle part (Mailpit n'existe pas en préproduction ; en dev, l'épingler aussi).

**Où construire.**

- *Option A — sur le VPS* (`git pull` puis `docker compose build`) : rien à configurer côté GitHub, mais le serveur doit avoir le dépôt et les outils de construction, chaque construction retélécharge les dépendances (non reproductible d'une fois sur l'autre), consomme la mémoire d'un petit VPS, et l'image déployée n'est pas celle qu'a testée la CI.
- *Option B — dans GitHub Actions, publication sur GHCR* : un job `image` (après le job `ci`) construit les deux cibles ; sur une pull request il construit et lance le test de fumée (§ 10) **sans publier** ; sur `main` il publie `ghcr.io/<propriétaire>/maison-clavier-php:<sha du commit>` et `…-nginx:<sha>`, avec une attestation de provenance (`actions/attest-build-provenance`, épinglée par SHA). Permissions `packages: write`, `attestations: write`, `id-token: write` **sur ce job seulement**, uniquement sur `main`. Le serveur ne fait que `docker compose pull`.

**Recommandation : B.** L'image déployée est exactement celle qui a passé la CI et le test de fumée ; le serveur n'a besoin ni du code, ni de Composer, ni d'accès en écriture à quoi que ce soit ; le retour arrière est un simple changement d'étiquette. Aucun secret de production n'entre dans GitHub (l'image ne contient aucun secret : § 5). Si le dépôt est privé, le serveur s'authentifie à GHCR avec un jeton personnel classique limité à `read:packages` (seul secret GitHub stocké sur le serveur). La vérification de l'attestation (`gh attestation verify`) est documentée comme facultative. L'option A reste décrite dans `vps-preprod.md` comme solution de secours (même `Dockerfile`). *(Voir amendement 4 : un seul paquet à deux étiquettes, déploiement par digest, job `image-pr`.)*

### 4. Déploiement et migrations

**Options.** (a) Procédure manuelle par SSH avec un script versionné ; (b) déploiement automatique depuis la CI (clé SSH dans un environnement GitHub protégé).

**Décision : (a) au départ.** Un démonstrateur se déploie rarement ; l'automatique mettrait une clé SSH donnant accès au serveur (donc à Docker, donc root) dans GitHub, et Claude ne doit jamais se connecter au serveur. À reconsidérer quand la procédure manuelle aura tourné sans accroc plusieurs fois.

Script `docker/prod/deployer.sh <sha>` lancé par l'utilisatrice sur le serveur, dans l'ordre *(voir amendements 1, 2 et 4 : `scripts/deployer.sh`, `deploiement.env`, digests)* :

1. Vérifier les prérequis (`secrets.env` présent et en 0600, `DOMAINE` défini) ; écrire `IMAGE_TAG=<sha>` dans `.env` en gardant l'ancien dans `.env.precedent`.
2. `docker compose pull` (rien n'est encore arrêté).
3. **Sauvegarde** de la base (`docker/prod/sauvegarder.sh`, § 9) ; échec = arrêt.
4. **Migrations** avec la nouvelle image, avant la bascule : `docker compose run --rm php bin/console doctrine:migrations:migrate -n --allow-no-migration`.
5. **Bascule** : `docker compose up -d --remove-orphans` (recrée `php`, `worker`, `nginx` ; le worker reçoit `SIGTERM` et finit son message).
6. **Contrôle** : `curl -fsS https://<domaine>/` et `bin/console doctrine:migrations:up-to-date` ; affichage de `messenger:failed:show`.

**Règle des migrations** : toujours **compatibles avec la version précédente du code** (ajouts d'abord, suppressions dans un déploiement ultérieur), puisque l'ancien code tourne pendant les étapes 4 et 5. **Retour arrière** : `deployer.sh <sha précédent>` (les migrations déjà passées restent, d'où la règle) ; si une migration a abîmé les données, restauration de la sauvegarde de l'étape 3 (`docker/prod/restaurer.sh`). On ne compte pas sur les méthodes `down()`. **Pas de page de maintenance** : la coupure dure quelques secondes, acceptable pour une démo.

### 5. Secrets et configuration

**Options.** (a) Coffre de secrets Symfony (`secrets:set --env=prod`, clé de déchiffrement sur le serveur seulement) ; (b) fichier `.env.prod.local` dans l'image ou le code ; (c) **variables d'environnement Docker** lues depuis un fichier propre au serveur.

**Décision : (c).** Fichier `/srv/maison-clavier/secrets.env` (propriétaire root ou l'utilisateur de déploiement, droits **0600**, jamais dans git ni dans l'image), chargé par `env_file:` pour `php` et `worker` : `APP_SECRET` (généré **sur le serveur** par `openssl rand -hex 32`), `DATABASE_URL`, `MAILER_DSN`, `DEFAULT_URI=https://<domaine>`, `SYMFONY_TRUSTED_HOSTS='^<domaine échappé>$'`, `PAYMENT_GATEWAY=fake`. Les mots de passe MariaDB (`MARIADB_PASSWORD`, `MARIADB_ROOT_PASSWORD`) sont dans le même fichier, chargé aussi par `database`. Les variables réelles l'emportent toujours sur les valeurs de `.env` figées par `composer dump-env prod`. *(Voir amendement 2 : secrets de MariaDB dans un fichier séparé.)*

- Le coffre Symfony est écarté **pour l'instant** : les valeurs non vides de `DATABASE_URL` et `MAILER_DSN` dans `.env` (versionné, décision du 2026-11-30 « pas de `.env.dev` ») masqueraient celles du coffre ; il faudrait restructurer les fichiers `.env`, gérer une paire de clés en plus, et le mot de passe de la base devrait de toute façon être fourni aussi à MariaDB hors du coffre. Sur un seul serveur, un fichier 0600 lisible par root seul apporte la même protection (quiconque lit l'environnement d'un conteneur a déjà les droits Docker, donc root). M4 est couvert par : secret jamais dans git ni dans l'image, généré sur le serveur, propre à la préproduction.
- `debug:dotenv` et la liste de contrôle (§ 10) vérifient qu'aucune valeur de dev ne subsiste.

### 6. Emails en préproduction

**Options.** (a) SMTP d'un fournisseur réel ; (b) Mailpit protégé par authentification ; (c) `null://`.

- (b) et (c) : aucun email n'atteint les visiteurs, donc **aucun ne peut confirmer son adresse, donc aucun ne peut commander** (email confirmé obligatoire, ADR 0006), ni réinitialiser son mot de passe. Le parcours principal de la démo serait cassé pour tout le monde sauf l'administratrice. Rendre Mailpit public exposerait les liens de réinitialisation de tous les comptes : exclu.
- (a) : offres gratuites de quelques centaines d'emails par jour chez plusieurs fournisseurs (par ex. Brevo ou Scaleway Transactional Email, hébergés dans l'Union européenne — conditions et tarifs à vérifier au moment du choix). Exige le nom de domaine (enregistrements SPF, DKIM, DMARC) : à configurer en même temps que le DNS.

**Recommandation : (a), fournisseur hébergé dans l'UE**, `MAILER_DSN` dans `secrets.env`. En attendant le domaine, la stack de production lancée en local (§ 10) utilise Mailpit.

**Envoi asynchrone (B2)** : le worker consomme `async` ; en `prod`, `SendEmailMessage` reste routé en `async` (déjà configuré). Comme le transport `doctrine` utilise la connexion `default`, le message de confirmation de commande est **inséré dans la transaction du `pay`** : il n'est envoyé que si la transaction est validée, et l'envoi SMTP sort de la transaction — ce qui solde le report « email envoyé dans la transaction du `pay` » de l'audit de l'étape 10. Conditions à remplir par `dev-symfony` :

- **aucune entité dans le contexte d'un `TemplatedEmail`** : rendre le corps avant l'envoi (`BodyRendererInterface::render()`), puis ne garder que des scalaires (ou vider le contexte), pour `OrderConfirmationMailer` en priorité, et vérifier les trois autres services d'envoi ;
- les URL des emails restent absolues via `DEFAULT_URI` (le worker n'a pas de requête HTTP) ;
- les messages en échec vont dans `failed` (déjà configuré) ; le corps d'un email de réinitialisation y contient le lien : purge documentée (`messenger:failed:remove`).

### 7. Données de démonstration et premier administrateur

La garde `GardeEnvironnement` reste : **aucune fixture hors dev et test** (comptes aux mots de passe connus).

- **Déplacement** (`dev-symfony`) : `ProductImageGenerator`, `PianoCamera`, `PianoCanvas` et `IdentifiantDeDemo` passent de `App\DataFixtures` à **`App\Demo`** (ils ne dépendent que de GD et de Vich) ; le catalogue des 12 pianos sort d'`AppStory` dans **`App\Demo\CatalogueDeDemo`** (données pures : nom, type, longueur, finition, prix en **centimes `int`**, stock, actif), utilisé par `AppStory` et par les commandes ci-dessous. `config/services.yaml` reçoit en `when@prod` une exclusion de `src/DataFixtures/`, `src/Factory/` et `src/Story/` (classes dont le parent n'existe pas sans `--dev`), et un test d'architecture interdit toute référence à `Zenstruck\Foundry` ou `Doctrine\Bundle\FixturesBundle` hors de ces trois dossiers.
- **`app:demo:installer`** : crée la catégorie « Pianos à queue » si absente et les pianos de `CatalogueDeDemo` avec leurs images générées, **sans aucun compte ni commande** ; identifiants déterministes (`IdentifiantDeDemo`), donc **idempotente** (un piano déjà présent est ignoré) ; autorisée dans tous les environnements. Passe par les entités (constructeurs, UUIDv7) et Vich (`ReplacingFile`).
- **`app:demo:reinitialiser-stock`** (§ 8) : remet le stock des seuls pianos de démo (identifiants déterministes) à la valeur de `CatalogueDeDemo`, par `UPDATE` DBAL (cohérent avec `Product::$stock` en `updatable: false`, ADR 0007) ; les pianos créés dans le back-office ne sont pas touchés.
- **`app:admin:creer <email>`** : mot de passe **saisi masqué deux fois** par défaut (rien dans l'historique du shell), ou `--mot-de-passe-aleatoire` *(voir amendement 3 : `--aleatoire`)* (au moins 24 caractères, affiché **une seule fois**) ; compte `ROLE_ADMIN` avec email marqué vérifié (ADR 0007 : rôle admin réservé aux comptes vérifiés ; c'est l'exploitante qui le crée) ; mêmes contraintes de mot de passe que l'inscription ; refus si l'email existe (la promotion d'un compte existant passe par le back-office) ; journal avec l'UUID, jamais l'email.
- **`NotCompromisedPassword(skipOnError: true)`** rétabli sur les DTO d'inscription et de nouveau mot de passe, et dans `app:admin:creer` ; désactivé en test (`framework.validation.not_compromised_password.enabled: false` en `when@test`).

### 8. Démo publique

Le paiement simulé décrémente le **stock réel** (ADR 0006) : sans limite, quelques visiteurs suffisent à rendre tout le catalogue « épuisé ».

- **Limiteurs par compte** (clé = UUID de l'utilisateur, `sliding_window`, réponse 429 comme les limiteurs existants) : `commande_validation` sur `POST /commande/valider` (proposition : 10 par heure) et `paiement_simule` sur les trois `POST` du paiement (proposition : 20 par heure). Ils comblent aussi le report « pas de limiteur sur la création de commandes ».
- **Plafond de quantité par ligne** dans `CartService` (proposition : 2 par piano), en plus du plafond au stock ; constante unique, testée.
- **Remise à niveau quotidienne du stock** *(voir amendement 5 : toutes les heures, avec un quota par compte)* (proposition : 4 h, heure de Paris) par `app:demo:reinitialiser-stock`, lancée par le **cron de l'hôte** (`docker compose exec -T php bin/console …`), comme les sauvegardes. On ne remet pas la base à zéro : cela supprimerait les comptes des visiteurs en cours de visite.
- **Bandeau** « Site de démonstration : aucun achat réel, aucun paiement réel » visible en haut de chaque page (en plus du pied de page), dans tous les environnements (le site est toujours un bac à sable).
- **Non-indexation** : `X-Robots-Tag: noindex, nofollow` et `robots.txt` (`Disallow: /`) servis par nginx dans la seule configuration de préproduction (une future production pourra être indexée sans toucher à l'application).
- **Données personnelles** : les visiteurs saisissent une vraie adresse email. Un site public en France doit afficher des mentions légales et une information sur les données personnelles : page à prévoir, contenu à fournir par l'utilisatrice (§ 12). Purge des comptes non confirmés : « Plus tard » sauf décision contraire. *(Voir amendements 7 et 10 : purge en place, page des mentions légales restant à faire.)*
- L'expiration des commandes `pending_payment` reste « Plus tard » (ADR 0006) : sans réservation de stock, elles ne bloquent rien ; le cron rendrait son ajout peu coûteux.

### 9. Exploitation

- **Sauvegardes** : `docker/prod/sauvegarder.sh` (`mariadb-dump --single-transaction --routines` dans le conteneur, compressé) chaque nuit par cron et avant chaque déploiement ; rétention locale 7 jours ; copie **hors serveur** chiffrée (recommandation : `restic` vers un stockage objet compatible S3, 7 quotidiennes et 4 hebdomadaires), avec le volume `uploads` (les images de démo se régénèrent, pas celles ajoutées au back-office). `docker/prod/restaurer.sh` et un essai de restauration documenté. Le mot de passe de `restic` est conservé hors du serveur par l'utilisatrice.
- **Journaux** : sortie standard des conteneurs, rotation par Compose (§ 1). **Jetons hors des journaux (B3)** : nginx avec un `log_format` qui journalise `$uri` (sans chaîne de requête) et remplace le segment après `/reinitialiser/` par `***` (`map`) ; journal d'accès FPM désactivé (`access.log = /dev/null`) ; processeur Monolog `App\Log\MasqueJetonsProcessor` en `when@prod` qui retire la chaîne de requête des URI et masque les paramètres de route `token` et `signature` dans les messages et contextes (canal `request` compris, sans le désactiver : il porte aussi les exceptions).
- **Surveillance minimale** : contrôles de santé Docker (§ 1) ; sonde externe gratuite (service de surveillance de disponibilité) sur `https://<domaine>/` avec alerte d'expiration du certificat ; `df -h` et `messenger:failed:show` dans la liste de contrôle hebdomadaire. La sonde `/fpm-ping` n'est servie par nginx qu'à `127.0.0.1` (bloc dédié, `allow 127.0.0.1; deny all;`).
- **Mises à jour** : `unattended-upgrades` pour les correctifs de sécurité du système ; images reconstruites dès qu'une PR Dependabot met à jour un digest (correctifs Debian et Alpine), puis déploiement manuel ; au moins une reconstruction par mois.
- **Pare-feu** : `ufw` n'autorise que 22, 80, 443. Attention : **Docker contourne `ufw` pour les ports publiés** ; la vraie protection est de ne publier que 80/443 (aucun `ports:` sur `php`, `worker`, `database`), vérifiée par `ss -tlnp` depuis l'hôte et un balayage externe.
- **SSH** : connexion par clé seulement (`PasswordAuthentication no`), `PermitRootLogin no`, utilisateur de déploiement dédié (membre du groupe `docker`, ce qui équivaut à root : à savoir). `fail2ban` est facultatif : avec des clés seules, il ne réduit surtout que le bruit des journaux.
- **IPv6** : si le VPS a une adresse IPv6 et que Docker n'a pas IPv6 activé, les clients IPv6 passent par `docker-proxy` et apparaissent tous avec l'IP de la passerelle Docker (un seul compteur pour tous les limiteurs). Vérifier l'IP journalisée pour un client IPv4 et un client IPv6 ; sinon activer IPv6 sur le réseau `web` ou ne pas publier d'enregistrement AAAA.

### 10. Plan de réalisation

**A. Faisable et testable en local, sans VPS.**

| # | Agent | Contenu | Tests et vérifications |
|---|---|---|---|
| A1 | `dev-symfony` | Déplacement vers `App\Demo`, `CatalogueDeDemo`, exclusions `when@prod` de `services.yaml` ; commandes `app:demo:installer`, `app:demo:reinitialiser-stock`, `app:admin:creer` | `CommandTester` : installation idempotente (deux passages → 12 pianos, 1 catégorie, **0 compte**, prix en centimes `int`, UUIDv7 déterministes) ; remise du stock limitée aux pianos de démo ; création d'admin (hachage, `ROLE_ADMIN`, vérifié, refus email existant, refus mot de passe faible, mot de passe aléatoire affiché une fois, journal sans email) ; test d'architecture « pas de Foundry ni de fixtures hors `DataFixtures`/`Factory`/`Story` » |
| A2 | `dev-symfony` | Emails asynchrones : rendu avant envoi, contexte sans entité ; sessions dans `share_dir` ; `NotCompromisedPassword(skipOnError: true)` | Test : `SendEmailMessage` de chaque service se sérialise et se désérialise sans EntityManager ; en `prod` simulé, le message est en file et non envoyé avant validation de la transaction du `pay` ; contrainte présente sur les DTO |
| A3 | `dev-symfony` | Limiteurs `commande_validation` et `paiement_simule`, plafond de quantité, bandeau | Tests fonctionnels : 429 à la N+1ᵉ validation et au N+1ᵉ paiement ; quantité plafonnée dans `CartLiveComponent` ; bandeau présent |
| A4 | `dev-symfony` | CSP en `enforce` (décision `style-src-attr` selon les rapports), `upgrade-insecure-requests` en `when@prod` ; `MasqueJetonsProcessor` | Tests existants de la CSP adaptés (`Content-Security-Policy` au lieu de `…-Report-Only`) ; test unitaire du processeur (chemin `/reinitialiser/abc`, `token=`, `signature=` masqués) |
| A5 | `devops` | `Dockerfile` multi-étapes à la racine, `.dockerignore`, `compose.yaml` en `target: dev`, `prod.ini`, pool FPM, point d'entrée `umask`, `pcntl`, digests ; `assets/vendor/` versionné ; Dependabot `docker` | Suite complète inchangée en dev ; `docker build --target prod` puis dans l'image : `php -m` sans pcov, `class_exists('PHPUnit\Framework\TestCase')` faux, `bin/console about` (`prod`, debug désactivé), `lint:container` ; `touch src/x` refusé |
| A6 | `devops` | Gabarits nginx de prod (TLS, redirection, ACME, en-têtes, `NGINX_HSTS`, `robots.txt`, `X-Robots-Tag`, `log_format` sans jetons, `/csp-rapport` à 16k, cache long des `/assets/`, `/fpm-ping` local) ; `compose.prod.yaml` ; **`compose.prod-local.yaml`** (port `127.0.0.1:8443`, certificat auto-signé créé par `openssl`, Mailpit, `NGINX_HSTS` vide, nom de projet distinct pour ne pas toucher au volume de dev) | Script `docker/prod/test-fumee.sh` : 301 HTTP→HTTPS ; en-têtes HSTS (si défini), `Permissions-Policy`, COOP, CSP bloquante, `X-Robots-Tag` ; `/_profiler`, `/_wdt`, `/admin/_ea_ui_kit…` en 404 ; pas de `X-Debug-Token` ; hôte inconnu coupé ; upload d'image puis `stat` (0644 / 0755) ; email de confirmation reçu dans Mailpit via le worker ; journal d'accès sans chaîne de requête ni jeton ; `ss` : seuls 80/443 publiés |
| A7 | `devops` | Scripts `docker/prod/deployer.sh`, `sauvegarder.sh`, `restaurer.sh` ; job CI `image` (PR : construction + test de fumée ; `main` : publication GHCR par SHA + attestation) | Déploiement « à blanc » sur la stack locale (deux SHA successifs, retour arrière, restauration d'une sauvegarde) ; CI verte |
| A8 | `auditeur-securite` | Audit de la stack de production locale et des scripts | Rapport ; corrections par `devops` / `dev-symfony` |
| A9 | `redacteur-docs` | `docs/devops/vps-preprod.md` (contenu ci-dessous), mise à jour de `docker-setup.md`, `github-actions.md`, `overview.md` | — |
| A10 | `verificateur` | Tests, lints, PHPStan, CS | Verdict |

**B. Attend le serveur et le domaine (commandes lancées par l'utilisatrice, en suivant `vps-preprod.md`).** Commande du VPS ; DNS (A, éventuellement AAAA) ; durcissement (utilisateur, clés SSH, `ufw`, `unattended-upgrades`) ; installation de Docker ; `/srv/maison-clavier` ; `secrets.env` ; premier certificat ; connexion à GHCR ; premier `deployer.sh` ; `app:admin:creer` ; `app:demo:installer` ; cron (sauvegarde, remise du stock) ; sonde externe ; SPF/DKIM/DMARC et `MAILER_DSN` ; test de fumée contre le vrai domaine ; une à deux semaines plus tard : HSTS à un an, revue des rapports CSP.

**Contenu attendu de `docs/devops/vps-preprod.md`** : prérequis (taille indicative du VPS : 2 vCPU, 2 à 4 Go de mémoire) ; architecture (schéma des services, réseaux, volumes) ; installation pas à pas (partie B) avec les commandes exactes ; fichier `secrets.env` commenté (variables, génération, droits) ; déploiement, retour arrière, restauration ; tâches planifiées (crontab) ; mise à jour des images et du système ; passage de HSTS à un an ; dépannage (certificat, worker, emails en échec, IP réelle) ; **liste de contrôle** avant ouverture : `APP_ENV=prod`, `APP_DEBUG=0`, pas de paquets `--dev`, pas de pcov, `APP_SECRET` propre au serveur, `secrets.env` en 0600, aucune fixture ni compte `@example.com`, un administrateur créé par la commande, seuls 80/443 ouverts, base non publiée, CSP bloquante, HSTS, `noindex`, emails reçus (inscription, réinitialisation, confirmation), worker actif, sauvegarde hors serveur testée par une restauration, sonde externe active, journaux sans jeton.

### 11. Invariants préservés

Montants en centimes `int` (catalogue de démo compris) ; UUIDv7 (identifiants déterministes réservés aux données de démo, comme aujourd'hui) ; snapshot `OrderItem` intact ; changements d'état uniquement par le workflow `order_process` et `OrderTransitioner` ; `PaymentGatewayInterface` inchangée, `PAYMENT_GATEWAY=fake` assumé en préproduction. **Aucune migration** n'est prévue par cette ADR *(voir amendement 6 : migration `Version20261207091341`)* ; aucun changement du workflow ni de ses événements (l'abonné de `completed.pay` reste synchrone ; seul l'envoi effectif de l'email devient asynchrone).

## Conséquences

- La préproduction se monte en appliquant une procédure écrite ; tout ce qui est testable l'est d'abord en local sur une copie fidèle (même image, même `compose.prod.yaml`).
- Un seul `Dockerfile` pour le dev et la production : le dev change de contexte de construction (`.`), d'où la nécessité du `.dockerignore` et d'un passage complet de la suite après la modification.
- `assets/vendor/` entre dans git (quelques centaines de Kio) ; les mises à jour JavaScript deviennent visibles en revue.
- Un job CI de plus, avec des droits d'écriture sur GHCR limités à `main`.
- Le worker devient un composant à surveiller (messages en échec) ; les emails arrivent avec quelques secondes de délai.
- Les commandes `app:demo:*` et `app:admin:creer` existent dans toutes les installations ; elles ne créent aucun mot de passe connu.
- Les limites de la démo (limiteurs, plafond) s'appliquent aussi en dev et en test ; les tests qui enchaînent les commandes devront vider les limiteurs (comme `AideAuthentification`).
- Les limites d'envoi de fichiers (5M / 8M / 8m) sont désormais aussi dans la configuration de production (report de l'audit de l'étape 11 soldé).

## Alternatives écartées

- **Surcharge du `compose.yaml` de dev** : trop de choses à retirer, risque d'oublier un montage ou un port (§ 1).
- **Redis** pour limiteurs, sessions et cache : inutile avec un seul conteneur `php` (volume `var/share` partagé et persistant) ; un service et une surface de plus (§ 1).
- **Orchestrateur (Swarm, Kubernetes)** : disproportionné pour un VPS unique.
- **Caddy** : TLS automatique séduisant, mais il faudrait soit réécrire la configuration nginx auditée, soit chaîner Caddy → nginx, ce qui introduit un vrai proxy HTTP et oblige à configurer `TRUSTED_PROXIES` et les `X-Forwarded-*` (la source même du problème H1).
- **Proxy TLS du fournisseur** : dépend d'un fournisseur non choisi, et même conséquence sur `TRUSTED_PROXIES`.
- **Certbot en conteneur** : renouvellement à planifier soi-même ; le paquet de l'hôte fournit déjà le minuteur.
- **Construction sur le VPS** comme voie principale : non reproductible, gourmande, image différente de celle testée (§ 3) ; gardée en secours.
- **Signature cosign** des images : l'attestation de provenance GitHub suffit pour un démonstrateur et ne demande aucune clé.
- **Attributs SRI de l'importmap** : non pris en charge par AssetMapper 7.4 pour ces paquets ; le versionnement de `assets/vendor/` donne une garantie équivalente.
- **Déploiement automatique depuis la CI** : clé SSH root-équivalente dans GitHub, pour des déploiements rares (§ 4).
- **Coffre de secrets Symfony** : masqué par les valeurs non vides de `.env`, une clé de plus à gérer, pas de gain réel sur un seul serveur (§ 5).
- **`symfony/scheduler`** pour la remise du stock : une dépendance, un transport et une classe de planification pour une tâche quotidienne, alors que le cron de l'hôte existe déjà pour les sauvegardes ; à reconsidérer s'il y a plusieurs tâches applicatives périodiques.
- **Remise à zéro complète de la base** chaque nuit : supprimerait les comptes des visiteurs.
- **Mailpit ou `null://` en préproduction** : personne ne pourrait confirmer son email, donc commander (§ 6).
- **Désactiver le canal Monolog `request`** : il porte aussi les exceptions non capturées ; on masque les jetons à la place (§ 9).
- **Restreindre `/admin` par adresse IP** dans nginx : l'adresse de l'utilisatrice n'est pas fixe ; l'accès reste protégé par mot de passe, connexion complète et limitation des tentatives (désormais fondée sur la vraie IP).
- **Page de maintenance pendant le déploiement** : coupure de quelques secondes, sans enjeu pour une démo.

## 12. Questions à l'utilisatrice

1. **Où fabriquer l'image du site ?** Par GitHub à chaque mise à jour de `main`, puis simple téléchargement sur le serveur — **recommandé** ; ou directement sur le serveur. Pour le premier choix : le dépôt GitHub est-il (ou sera-t-il) public ou privé ?
2. **Envoi des emails en préproduction ?** Un vrai fournisseur d'emails (offre gratuite, hébergé en Europe, par ex. Brevo ou Scaleway) — **recommandé**, sinon les visiteurs ne pourront ni confirmer leur compte ni commander ; ou une boîte de test privée (seule vous verriez les emails).
3. **Limites de la démo** : 10 validations de commande et 20 paiements simulés par heure et par compte, 2 exemplaires au plus par piano, stock remis à niveau chaque nuit à 4 h — **recommandé** ; ces valeurs vous conviennent-elles ?
4. **Référencement** : demander aux moteurs de recherche de ne pas indexer la préproduction — **recommandé** ; ou la laisser indexable (vitrine).
5. **Bandeau « site de démonstration »** visible en haut de chaque page — **recommandé** ; ou mention en pied de page seulement (actuel).
6. **Mentions légales et données personnelles** : un site public en France doit indiquer son éditeur et son hébergeur, et informer sur les données collectées (emails). Quel nom d'éditeur afficher, et souhaitez-vous que les comptes non confirmés soient supprimés automatiquement après quelques jours (**recommandé : oui, 7 jours, mais « Plus tard » possible**) ?
7. **Sauvegardes hors du serveur** : copie chiffrée chaque nuit vers un espace de stockage en ligne (quelques centimes par mois) — **recommandé** ; ou sauvegardes sur le serveur seulement (perdues si le serveur l'est).
8. **Déploiement** : à la main, en lançant un script sur le serveur — **recommandé au départ** ; ou automatique depuis GitHub (plus tard, si besoin).

## 13. Réponses de l'utilisatrice (2026-12-04)

1. **Image** : construite par GitHub Actions et publiée sur GHCR à chaque mise à jour de `main` ; le serveur la télécharge. Le dépôt est **public** : aucun jeton n'est nécessaire pour télécharger l'image.
2. **Emails** : vrai fournisseur SMTP (offre gratuite hébergée dans l'UE, à choisir et à souscrire par l'utilisatrice).
3. **Limites de la démo** : 10 validations de commande et 20 paiements simulés par heure et par compte, au plus 2 exemplaires par piano dans une commande, stock des pianos de démo remis à niveau chaque nuit à 4 h (cron de l'hôte). *(Modifié le 2026-12-07 : voir amendement 5.)*
4. **Indexation** : préproduction non indexée (`noindex` par nginx).
5. **Bandeau** : « site de démonstration » visible en haut de chaque page.
6. **Mentions légales** : nom de l'utilisatrice comme éditrice (à lui demander au moment de la rédaction, ne jamais l'inventer) et hébergeur une fois choisi ; suppression automatique des comptes non confirmés après 7 jours.
7. **Sauvegardes** : chiffrées (restic), chaque nuit, vers un stockage externe compatible S3, rétention 7 jours et 4 semaines.
8. **Déploiement** : à la main par `docker/prod/deployer.sh` *(voir amendement 1 : `scripts/deployer.sh`)* ; automatisation éventuelle plus tard.

## 14. Amendements du 2026-12-07 (implémentation)

L'ADR a été implémentée (étapes A1 à A8 du § 10, non encore committées le 2026-12-07). Les écarts entre le texte d'origine (§ 1 à 13, conservés tels quels) et le code sont consignés ici, chacun avec sa raison ; ils ont été vérifiés dans `compose.prod.yaml`, `compose.prod-local.yaml`, `Dockerfile`, `docker/`, `scripts/`, `.github/workflows/ci.yml`, `config/`, `migrations/` et `src/`. En cas de contradiction, **cette section l'emporte**.

### Amendement 1 — Scripts dans `scripts/` (et non `docker/prod/`)

Les scripts d'exploitation sont dans `scripts/` : `deployer.sh`, `sauvegarder.sh`, `restaurer.sh`, `test-fumee.sh`, `prod-local.sh` (pile de production en local, `compose.prod-local.yaml`), `lib.sh` (fonctions communes, chargement de `deploiement.env`) et `crontab.exemple`.

- **Raison :** ce ne sont pas des fichiers de construction d'image (contrairement à `docker/php/` et `docker/nginx/`, copiés dans les images), mais des outils lancés sur l'hôte ; `docker/` reste réservé à ce qui entre dans une image.
- Ordre réel de `deployer.sh` : prérequis → récupération des images et relevé des digests (amendement 4) → démarrage de la base → sauvegarde → migrations avec la nouvelle image → écriture de la version dans `deploiement.env` (l'ancienne dans `deploiement.env.precedent`) → bascule (`up -d --remove-orphans --wait`) → contrôles (`about` en `prod` sans debug, `doctrine:migrations:up-to-date`, `messenger:failed:show`) → `test-fumee.sh` ; en cas d'échec, la commande de retour arrière est affichée.

### Amendement 2 — Fichiers de configuration sur le serveur

Dans `/srv/maison-clavier/`, à côté de `compose.prod.yaml` (modèles `*.exemple` versionnés à la racine du dépôt) :

| Fichier | Droits | Lu par | Contenu |
|---|---|---|---|
| `deploiement.env` | ordinaires (non secret) | Compose (`COMPOSE_ENV_FILES`, posé par `scripts/lib.sh` et par la crontab) | `IMAGE`, `IMAGE_TAG`, `DIGEST_PHP`, `DIGEST_NGINX`, `DOMAINE`, `NGINX_HSTS`, `NGINX_HTTPS_PORT`, `LETSENCRYPT_DIR`, `ACME_DIR` |
| `secrets.env` | 0600 | `php` et `worker` (`env_file`) | `APP_SECRET`, `DATABASE_URL`, `MAILER_DSN`, `DEFAULT_URI`, `SYMFONY_TRUSTED_HOSTS` |
| `secrets-db.env` | 0600 | `database` seul | `MARIADB_DATABASE`, `MARIADB_USER`, `MARIADB_PASSWORD`, `MARIADB_ROOT_PASSWORD`, `MARIADB_ROOT_HOST=localhost` |
| `restic.env` | 0600 | `scripts/sauvegarder.sh` | dépôt, mot de passe et identifiants S3 de restic |

- **Raisons :** *moindre privilège* — `php` et `worker` ne connaissent pas le mot de passe root de MariaDB, et root n'est joignable que depuis le conteneur lui-même (`MARIADB_ROOT_HOST=localhost` ; les sauvegardes passent par `docker compose exec database`) ; *pas de fichier `.env`* sur le serveur, pour qu'un fichier de ce nom ne puisse jamais masquer ni être confondu avec le `.env` de Symfony : Compose lit `deploiement.env` par `COMPOSE_ENV_FILES` ; `restic.env` est séparé car seul le script de sauvegarde en a besoin.
- `APP_ENV`, `APP_DEBUG`, `PAYMENT_GATEWAY`, `DEMO_BANDEAU` et `TRUSTED_PROXIES` ne sont pas dans `secrets.env` mais fixés dans `compose.prod.yaml` (amendement 8).
- `deployer.sh` vérifie la présence et les droits 0600 de `secrets.env` et `secrets-db.env`.

### Amendement 3 — Option de `app:admin:creer`

La commande est `app:admin:creer <email> [--aleatoire]` (et non `--mot-de-passe-aleatoire`). Le reste du § 7 est inchangé (saisie masquée deux fois par défaut, mot de passe aléatoire affiché une seule fois, email vérifié, refus d'un email existant).

- **Raison :** nom plus court à taper sur le serveur, sans ambiguïté (la commande n'a pas d'autre option).

### Amendement 4 — Images : un paquet GHCR, déploiement par digest, job `image-pr`

- **Un seul paquet GHCR** (`ghcr.io/<propriétaire>/<dépôt>`) portant **deux étiquettes par commit** : `php-<sha>` et `nginx-<sha>`, au lieu de deux paquets `…-php` et `…-nginx`. Job `image` sur `push` vers `main` seulement, après `ci`, droits `packages: write` et `attestations: write` sur ce job seul, attestation de provenance pour les deux images. **Raison :** un seul paquet à rendre public et à administrer, un seul nom (`IMAGE`) dans `deploiement.env`.
- **Déploiement par digest** : après `docker compose pull`, `deployer.sh` relève le digest réellement récupéré de chaque image et l'écrit (`DIGEST_PHP`, `DIGEST_NGINX`, de la forme `@sha256:…`) dans `deploiement.env` ; Compose lance `image:étiquette@digest`. **Raison :** une étiquette déplacée sur le registre après le déploiement (compte compromis, erreur) ne change rien à ce qui tourne ni à un redémarrage ultérieur (audit A8, B2).
- **Vérification de provenance facultative** : `DEPLOYER_VERIFIER_ATTESTATION=1 scripts/deployer.sh <sha>` lance `gh attestation verify` sur les deux digests et échoue si `gh` est absent ou la preuve invalide. **Raison :** utile sans être imposée (le serveur n'a pas forcément `gh` connecté).
- **Job `image-pr`** sur chaque pull request : construit les deux cibles (`prod`, `nginx-prod`) **sans publier** (aucun accès au registre, aucun droit d'écriture) et contrôle l'image `php` (pcov absent, `bin/phpunit` et paquets de dev absents, code non inscriptible, `bin/console about` en `prod` sans debug, point d'entrée qui refuse une configuration vide ou de dev). **Écart :** le § 3 prévoyait le test de fumée complet sur la pull request ; il est lancé par `deployer.sh` (et sur la pile locale par `scripts/prod-local.sh`), pas dans la CI, qui ne dispose ni de certificat ni de domaine. **Raison :** détecter un `Dockerfile` cassé avant la fusion à moindre coût.
- **BuildKit épinglé par digest** (`moby/buildkit:v0.35.1@sha256:…` via `driver-opts` de `setup-buildx-action`) dans les deux jobs. **Raison :** sans cela, `setup-buildx` télécharge `moby/buildkit:latest`, seule dépendance non épinglée de la chaîne de construction (audit A8, B11).

### Amendement 5 — Quota d'exemplaires par compte et remise du stock horaire

**Décision de l'utilisatrice après l'audit A8** (constat M2 : malgré les limiteurs et le plafond par ligne, un seul compte pouvait vider le catalogue en enchaînant les commandes). Remplace la remise « chaque nuit à 4 h » du § 8 et du § 13, point 3.

- **Quota : 3 exemplaires payés par compte sur 24 heures glissantes** (`App\Service\QuotaDemoService`, paramètre `app.demo.quota_exemplaires_par_jour` lu dans `DEMO_QUOTA_EXEMPLAIRES_PAR_JOUR` : `3` dans `.env`, `0` dans `.env.test` ; `0` désactive le quota).
- **Décompte** : somme des quantités des lignes des commandes du compte dont `paid_at` (amendement 6) est dans la fenêtre. Une commande remboursée **compte toujours** (sinon le contournement serait trivial). Les **commandes de démo** (créées en contexte `sans_effets`) n'ont pas de `paid_at` et sont donc exclues. Les **administrateurs** sont soumis au quota comme les autres.
- **Deux contrôles** : à la validation du panier (`CheckoutService`, exemplaires déjà payés + panier) puis **revérification au `pay`**, dans la transaction de `pay`, par un écouteur de `workflow.order_process.completed.pay` de priorité 20 (avant le décrément du stock) : verrou `SELECT … FOR UPDATE` sur la ligne `app_user` (sérialise deux paiements concurrents de commandes différentes du même compte), somme lue en lecture verrouillante, commande en cours exclue du décompte puis ajoutée. En cas de dépassement, `QuotaDemoDepasseException` annule la transaction : **le paiement n'a pas lieu et la commande reste en `pending_payment`** (message flash), ce qui couvre plusieurs commandes en attente créées avant le premier paiement.
- **Remise du stock toutes les heures** (cron de l'hôte à la 5e minute : `5 * * * *`, `scripts/crontab.exemple`) au lieu de 4 h. **Raison :** avec le quota, un visiteur retrouve un catalogue disponible dans l'heure au lieu du lendemain.
- **Invariants :** le workflow et ses transitions ne changent pas (le contrôle est un écouteur de plus sur `completed.pay`, dans la transaction d'`OrderTransitioner`) ; montants inchangés ; les quantités sont des `int`.

### Amendement 6 — Migration `Version20261207091341` : `customer_order.paid_at`

Contredit « **Aucune migration** n'est prévue » du § 11 : la migration ajoute `customer_order.paid_at` (`DATETIME` nullable).

- La date est **posée une seule fois**, par `Order::setMarking()` lors du passage à `paid` (valeur de `updatedAt`), jamais réécrite par une transition ultérieure (`ship`, `refund`), **sauf en contexte `OrderContext::SANS_EFFETS`** (commandes de démo, qui restent sans date). Aucun setter : la colonne n'est modifiée que par le marquage du workflow.
- **Raison :** le quota (amendement 5) a besoin de savoir *quand* un exemplaire a été payé ; `updatedAt` change à chaque transition et ne convient pas.
- **Rétrocompatible** (règle du § 4) : simple ajout d'une colonne nullable, ignorée par la version précédente du code ; les commandes payées avant la migration ont `paid_at` nul et ne comptent pas dans le quota (acceptable : fenêtre de 24 h). Colonne documentée dans `docs/architecture/database-schema.md` (pas d'index sur `paid_at` : la requête passe par l'index de `user_id`).

### Amendement 7 — Autres limites de la démo en place

Conformes au § 8 et aux réponses du § 13, précisées par l'implémentation :

- **Limiteurs par compte** (clé : UUID du compte, `sliding_window`) : `commande_validation` 10 par heure sur la validation de commande, `paiement_simule` 20 par heure sur les trois actions du paiement simulé (`App\EventSubscriber\LimitesDeDemoSubscriber`) ; réponse **429** avec `Retry-After` et page dédiée (`templates/bundles/TwigBundle/Exception/error429.html.twig`).
- **Plafond de 2 exemplaires par ligne** : `CartService::QUANTITE_MAX_PAR_LIGNE = 2`, en plus du plafond au stock.
- **Bandeau et non-indexation** commandés par `DEMO_BANDEAU` (paramètre `app.demo.bandeau`) : `1` dans `.env`, donc **actifs partout, dev et test compris** ; fixé à `1` dans `compose.prod.yaml`. `X-Robots-Tag: noindex, nofollow` est posé à la fois par nginx en préproduction (`en-tetes.inc.template`, plus `robots.txt`) et par Symfony (`NonIndexationDemoSubscriber`). **Écart :** le § 8 ne prévoyait l'en-tête que dans nginx. **Raison :** tant que le site est un bac à sable, aucun environnement ne doit être indexé, quel que soit le serveur web devant.
- **Purge des comptes non confirmés** : `app:comptes:purger-non-confirmes --jours=7` (défaut 7, minimum 1), cron quotidien à 4 h 30 ; ne supprime **jamais un compte qui a des commandes ni un administrateur**. Le § 8 la laissait « Plus tard » ; l'utilisatrice l'a demandée au § 13, point 6.

### Amendement 8 — Durcissements issus de l'audit A8

- **`APP_ENV=prod` et `APP_DEBUG=0` fixés dans `compose.prod.yaml`** (`environment`, qui l'emporte sur `env_file`), avec `PAYMENT_GATEWAY=fake` *(voir amendement 11 : `${PAYMENT_GATEWAY:-fake}`)*, `DEMO_BANDEAU=1`, `TRUSTED_PROXIES` vide : un `secrets.env` mal rempli ne peut pas faire passer la préproduction en dev ou en debug.
- **Point d'entrée `docker/php/entrypoint-prod.sh`** : outre `umask 0022`, il **refuse de démarrer** si `APP_ENV` ≠ `prod`, `APP_DEBUG` ≠ `0`, si `APP_SECRET`, `DATABASE_URL`, `MAILER_DSN`, `DEFAULT_URI` ou `SYMFONY_TRUSTED_HOSTS` est vide, si `APP_SECRET` fait moins de 32 caractères, ou si une valeur de dev subsiste (`app_dev_password`, `mailer:1025`, `localhost`). Seule exception : `PROD_LOCAL=1`, posée uniquement par `compose.prod-local.yaml`, qui autorise `localhost` et Mailpit (le mot de passe de dev de la base reste refusé).
- **`php` et `worker`** : `read_only: true` avec tmpfs `/tmp` et un **tmpfs dédié au cache de métadonnées de VichUploader** (`var/cache/prod/vich_uploader`, non réchauffé par `cache:warmup`) ; `cap_drop: [ALL]`, `no-new-privileges`, `pids_limit: 256`. nginx et MariaDB : `cap_drop: [ALL]` puis seules les capacités nécessaires.
- **Limites mémoire** : `php` 768 Mo, `worker` 256 Mo, `database` 640 Mo, `nginx` 128 Mo, soit **1,8 Go au total** ; FPM `pm.max_children = 8` (`docker/php/fpm/zz-prod.conf`).
- **Worker en `-v`** (et non `-vv`) : un message en échec journalise son erreur sans ses détails.
- **Sauvegardes** : la table `messenger_messages` est exclue des données sauvegardées (seule sa structure est dumpée) : elle contient des liens de vérification et de réinitialisation à usage unique, sans raison d'aller chez restic.
- **nginx** : `error_log` au niveau `error` ; `fastcgi_param HTTP_PROXY ""` (en-tête de requête `Proxy:` neutralisé, vulnérabilité « httpoxy ») ; seuls `live/<domaine>` et `archive/<domaine>` de `/etc/letsencrypt` sont montés (ni le compte ACME ni les autres certificats de l'hôte) ; en-têtes de sécurité dans `docker/nginx/prod/en-tetes.inc.template` (nom qui remplace `security-headers.inc` du § 2).
- **Risques acceptés par l'utilisatrice** :
  - **B3** : FPM écoute sur toutes les interfaces de `php` ; le port FastCGI 9000 est donc joignable depuis les autres conteneurs de ses réseaux (`web` : `nginx`, légitime, et `worker` ; `donnees` : MariaDB), jamais depuis Internet (aucun port publié). Raison : les seuls conteneurs de ces réseaux sont ceux de la pile ;
  - **B13** : une partie du cache de production reste inscriptible par l'utilisateur d'exécution (tmpfs du cache de VichUploader, et `var/` appartient à `app` dans l'image) ; atténué par le système de fichiers en lecture seule (seuls les volumes et les tmpfs sont inscriptibles). Raison : le cache de métadonnées de Vich n'est pas réchauffé par `cache:warmup`.

### Amendement 9 — CSP bloquante, journaux, client HTTP

- **CSP en `enforce`** dans tous les environnements (`nelmio_security.yaml`), `upgrade-insecure-requests` en `when@prod` ; un **nonce de style** (`csp_nonce('style')` dans `base.html.twig`) est ajouté car Turbo injecte la feuille de style de sa barre de progression ; `style-src-attr` reste absent.
- **`App\Log\MasqueJetonsProcessor`** en place (enregistré par `#[AsMonologProcessor]`, donc actif dans tous les environnements et non seulement en `when@prod` comme le prévoyait le § 9 : sans inconvénient ; test unitaire `tests/Unit/Log/MasqueJetonsProcessorTest.php`).
- **Client HTTP** : `timeout` et `max_duration` de 5 s (`framework.http_client.default_options`), pour que l'appel à haveibeenpwned de `NotCompromisedPassword(skipOnError: true)` ne bloque jamais l'inscription.

### Amendement 10 — Reste à faire avant l'ouverture

- **Page de mentions légales et d'information sur les données personnelles** : nom de l'éditrice **à demander à l'utilisatrice** (aucun nom ne doit être inventé) et hébergeur une fois le VPS choisi (§ 13, point 6).
- **Premier passage des jobs CI sur GitHub** (`ci`, `image` sur `main`, `image-pr` sur pull request) et vérification que le paquet GHCR est public (le serveur le télécharge sans jeton).
- **VPS et nom de domaine** : toute la partie B du § 10.

### Amendement 11 — `PAYMENT_GATEWAY` lu depuis `deploiement.env` (2026-12-14, ADR 0013)

- L'amendement 8 fixait `PAYMENT_GATEWAY=fake` dans `compose.prod.yaml`. Avec l'ADR 0013 (Stripe en mode test, acceptée le 2026-12-14), la valeur devient `PAYMENT_GATEWAY: ${PAYMENT_GATEWAY:-fake}` : lue dans `deploiement.env` (non secret), **`fake` par défaut**. La préproduction reste donc en paiement simulé tant que l'utilisatrice n'a pas décidé d'activer Stripe (choix produit ouvert).
- Passer à `stripe` exige `STRIPE_SECRET_KEY` (`rk_test_…` ou `sk_test_…`) et `STRIPE_WEBHOOK_SECRET` dans `secrets.env` : l'entrypoint de production refuse de démarrer si l'une est vide ou si la clé est une clé `live` (ADR 0013 § 9). `APP_ENV`, `APP_DEBUG`, `DEMO_BANDEAU` et `TRUSTED_PROXIES` restent fixés dans `compose.prod.yaml`.
- Mise en œuvre au lot 4 de l'ADR 0013 (avec `secrets.env.exemple` et `vps-preprod.md`).

### Amendement 12 — Passerelle de paiement mise en œuvre (2026-12-14, ADR 0013 lot 4)

- Amendement 11 réalisé : `PAYMENT_GATEWAY: ${PAYMENT_GATEWAY:-fake}` pour php et le worker, `deploiement.env.exemple` et `secrets.env.exemple` à jour.
- L'entrypoint de production (amendement 8) refuse aussi toute passerelle autre que `fake`/`stripe` ; avec `stripe`, il exige une clé de test (`sk_test_`/`rk_test_`) et un secret `whsec_`, sans afficher les valeurs (ADR 0013, amendement 27).
- Le worker consomme aussi les événements Stripe (`ConsumeRemoteEventMessage`, transport `async`).
- La CI valide les fichiers Compose, dont la production en `fake` et en `stripe` (valeurs factices).

### Amendement 13 — Variante Dokploy du CF2M (2026-12-16, ADR 0014)

- La préproduction est hébergée sur le **Dokploy du CF2M** (https://laetitia.cf2m.tech/, `deploiement/dokploy/compose.yaml`, TLS par Traefik) : décisions, risques acceptés et correctifs de l'audit court du 2026-12-16 dans l'**ADR 0014**. Pour cette variante, l'ADR 0014 l'emporte sur la présente ADR là où elles divergent : Mailpit au lieu d'un SMTP (§ 6 et « Alternatives écartées »), images par étiquette seule (amendement 4), Volume Backups Dokploy au lieu de restic (§ 13, point 7), service `migrations` et Schedules Dokploy au lieu de `scripts/deployer.sh` et de la crontab (amendement 1).
- **La variante VPS de la présente ADR est conservée sans changement** (`compose.prod.yaml`, certbot, `scripts/deployer.sh`, restic, déploiement par digest).
- Deux changements communs aux deux variantes : `COPY --chmod=755` de l'entrypoint dans le `Dockerfile` (le fichier est en `100644` dans git : l'image php publiée jusque-là était probablement inutilisable, à constater sur la prochaine image) ; l'entrypoint refuse un mot de passe de `DATABASE_URL` contenant un caractère à encoder (mot de passe hexadécimal).
