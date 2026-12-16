# Préproduction sur Dokploy (serveur de formation CF2M)

[Retour à l'accueil](../../README.md)

Guide de mise en service et d'exploitation de la préproduction sur le serveur **Dokploy** du CF2M (serveur de formation partagé, Traefik devant). Adresse visée : `https://laetitia.cf2m.tech/` ; Mailpit : `https://mailpit-laetitia.cf2m.tech/`.

Ce guide décrit la **variante B** de la préproduction, décidée dans [ADR 0014](../architecture/decisions/0014-preproduction-sur-dokploy-cf2m.md). La variante A (VPS dédié, scripts `scripts/deployer.sh`, `compose.prod.yaml`) est décrite dans [vps-preprod.md](vps-preprod.md). Les deux partagent les images construites par la CI et le paramétrage de l'application (ADR 0009).

Fichiers concernés, tous dans le dépôt :

| Fichier | Rôle |
|---------|------|
| `deploiement/dokploy/compose.yaml` | Stack Compose lue par Dokploy (branche `main`) |
| `deploiement/dokploy/env.exemple` | Liste des variables à saisir dans l'onglet « Environment » (modèle, sans secret) |
| `docker/nginx/prod-proxy/` | Gabarits nginx derrière un proxy (HTTP clair, pas de TLS) |
| `docker/nginx/prod-proxy/fastcgi-symfony-proxy.inc` | Transmission à php-fpm : schéma, port et IP forcés par nginx |
| `docker/php/entrypoint-prod.sh` | Garde-fou : refus de démarrer avec une configuration incomplète ou de développement |
| `scripts/tester-entrypoint-prod.sh` | Tests du garde-fou sur `MAILER_DSN` et `MAILER_CAPTURE` (lancé par la CI) |

> **Qui lance quoi.** Claude ne se connecte jamais au serveur. Les commandes de ce guide sont lancées par l'exploitante, dans l'interface Dokploy (onglet Terminal) ou par SSH. Les valeurs entre chevrons (`<email>`, `<sha>`…) sont à remplacer. Ne jamais committer de valeur réelle (mot de passe, clé, `APP_SECRET`).

## Sommaire

1. Architecture
2. Prérequis
3. Procédure pas à pas
4. Mailpit : emails capturés, jamais envoyés
5. Mesure d'audience (Matomo)
6. Risques acceptés
7. Dépannage
8. Points à définir

---

## 1. Architecture

```mermaid
flowchart LR
    Nav["Navigateur"] -->|HTTPS 443| Traefik["Traefik (Dokploy)<br/>TLS Let's Encrypt"]
    Traefik -->|HTTP 80| Nginx["nginx<br/>(seul service joignable par Traefik)"]
    Nginx -->|FastCGI php:9000| PHP["php (php-fpm)"]
    Worker["worker<br/>messenger:consume async"] --> DB
    PHP --> DB[("database<br/>MariaDB 11.4")]
    PHP -->|SMTP mailpit:1025| Mailpit["mailpit<br/>(capture, jamais d'envoi)"]
    Worker -->|SMTP mailpit:1025| Mailpit
    Nginx -->|HTTP mailpit:8025| Mailpit
    Migrations["migrations<br/>(ponctuel, avant php et worker)"] --> DB
```

| Service | Image | Rôle | Réseaux | Exposition |
|---------|-------|------|---------|------------|
| `nginx` | `<IMAGE>:nginx-<IMAGE_TAG>` | HTTP clair derrière Traefik, fichiers statiques, FastCGI vers `php` | `web`, `courrier_ui`, plus le réseau que Dokploy ajoute pour Traefik | `expose: 80` (aucun port publié) |
| `php` | `<IMAGE>:php-<IMAGE_TAG>` | php-fpm (sonde `fpm-ping` par `cgi-fcgi`) | `web`, `donnees`, `courrier` | aucune |
| `worker` | même image que `php` | Envoi des emails et événements Stripe (transport `async`) | `web`, `donnees`, `courrier` | aucune |
| `migrations` | même image que `php` | `doctrine:migrations:migrate`, une fois par déploiement, puis s'arrête (`restart: no`) | `donnees` | aucune |
| `database` | `mariadb:11.4` (digest épinglé) | Base de données, volume `database_data` | `donnees` | aucune |
| `mailpit` | `axllent/mailpit:v1.35.0` (digest épinglé) | Capture des emails et interface web (authentifiée) | `courrier`, `courrier_ui` | `expose: 8025` |

Ordre de démarrage : `database` en bonne santé, puis `migrations` terminé avec succès, puis `php` et `worker`, puis `nginx` (une fois `php` en bonne santé).

### Réseaux

| Réseau | Type | Membres | Rôle |
|--------|------|---------|------|
| `web` | ordinaire | `nginx`, `php`, `worker` | FastCGI nginx vers php ; sortie vers Internet de `php` (HIBP) et de `worker` (API Stripe) |
| `donnees` | **interne** (aucune sortie) | `php`, `worker`, `migrations`, `database` | Accès à la base |
| `courrier` | **interne** | `php`, `worker`, `mailpit` | SMTP vers Mailpit |
| `courrier_ui` | **interne** | `nginx`, `mailpit` | Interface de Mailpit, sur son sous-domaine |

Le réseau de Traefik (ajouté par Dokploy à `nginx`) n'est pas déclaré dans le fichier. `nginx` est le **seul** service que Traefik doit joindre : les deux domaines (boutique et Mailpit) pointent vers `nginx`, port 80.

### Pourquoi PHP ne fait confiance à aucun en-tête `X-Forwarded-*`

- `TRUSTED_PROXIES` est vide : Symfony ignore `X-Forwarded-*`.
- nginx (`fastcgi-symfony-proxy.inc`) **fixe** le schéma (`HTTPS on`, `REQUEST_SCHEME https`), le port (443) et vide tous les en-têtes de transfert reçus. Un en-tête forgé ne peut donc pas changer les liens des emails ni le schéma.
- L'IP du client vient du module `realip` de nginx (`default.conf.template`) : pour un pair des plages privées, nginx prend le **dernier** élément de `X-Forwarded-For` (ajouté par Traefik), `real_ip_recursive off`. Un élément forgé placé en tête est ignoré. Cela suppose que Traefik **ajoute** son entrée sans relayer tel quel l'en-tête reçu : le contrôle de l'étape 7 (IP dans les journaux de nginx) le vérifie.
- Conséquence : l'IP reste forgeable par un conteneur voisin qui joindrait `nginx` directement. C'est la raison de l'isolation du déploiement (§ 3, étape 3) et c'est un risque accepté (§ 6).

---

## 2. Prérequis

- [ ] La modification est **fusionnée dans `main`**.
- [ ] Les **Actions sont activées sur le dépôt qui déploie** (ici le fork `mikhawa/SymClaude-Laetitia`) : onglet Actions, bouton « I understand my workflows, go ahead and enable them ». Sur un fork, elles sont désactivées par défaut.
- [ ] Le job **« image »** (`Image de production (GHCR)`) de la CI est **vert** sur ce commit de `main` (onglet Actions du dépôt). Il ne tourne que sur `main`, après la CI.
- [ ] Le **SHA complet** (40 caractères) du commit est noté. Le SHA est celui du dernier commit de `main` dont le job image est vert :
  ```bash
  git fetch origin main && git rev-parse origin/main
  ```
- [ ] Le paquet GHCR `ghcr.io/mikhawa/symclaude-laetitia` est **public** (GitHub → Packages → Package settings → Change visibility → Public), et les images `php-<sha>` et `nginx-<sha>` sont **téléchargeables sans jeton** (voir [vps-preprod.md](vps-preprod.md) § 6.1) :
  ```bash
  docker manifest inspect ghcr.io/mikhawa/symclaude-laetitia:php-<sha>
  docker manifest inspect ghcr.io/mikhawa/symclaude-laetitia:nginx-<sha>
  ```
  Les étiquettes `sha256-…` affichées par l'interface GHCR ne sont **pas** des images : ne jamais les utiliser.
- [ ] Deux enregistrements DNS pointent vers l'adresse IP du serveur Dokploy (à obtenir auprès du CF2M) : `laetitia.cf2m.tech` et `mailpit-laetitia.cf2m.tech`. Contrôle : `dig +short laetitia.cf2m.tech` et `dig +short mailpit-laetitia.cf2m.tech`.
- [ ] Les secrets sont générés **à l'avance** (§ 3, étape 2), sur un poste de confiance, et ne sont notés nulle part dans le dépôt.

---

## 3. Procédure pas à pas

Dans cet ordre.

### Étape 1 : projet et service Compose

Dans Dokploy, créer un projet, puis un service de type **Compose** :

- dépôt Git : `https://github.com/mikhawa/SymClaude-Laetitia.git` (fork public, pas de clé à fournir) ; les Actions doivent être activées sur ce fork (§ 2) ;
- branche : `main` ;
- chemin du fichier Compose : `./deploiement/dokploy/compose.yaml`.

### Étape 2 : onglet Environment

Saisir une ligne `CLE=valeur` par variable, sans guillemets ni espace (modèle complet : `deploiement/dokploy/env.exemple`).

Générer les secrets (un par variable, sur un poste de confiance) :

```bash
openssl rand -hex 32   # APP_SECRET
openssl rand -hex 24   # MARIADB_PASSWORD (DOIT être hexadécimal : DATABASE_URL n'encode rien)
openssl rand -hex 24   # MARIADB_ROOT_PASSWORD
openssl rand -hex 16   # mot de passe de l'interface Mailpit (voir MAILPIT_UI_AUTH)
```

| Variable | Valeur |
|----------|--------|
| `IMAGE` | `ghcr.io/mikhawa/symclaude-laetitia` (minuscules ; paquet à rendre public, § 2) |
| `IMAGE_TAG` | le **SHA git complet** (40 caractères) de `main` (§ 2). Jamais une étiquette `sha256-…` affichée par GHCR |
| `DIGEST_PHP`, `DIGEST_NGINX` | vides (facultatifs : épinglage par digest, `@sha256:…`) |
| `DOMAINE` | `laetitia.cf2m.tech` (sans schéma ni barre oblique) |
| `SYMFONY_TRUSTED_HOSTS` | `^laetitia\.cf2m\.tech\z` (regex ancrée, point échappé, fin par `\z`) |
| `NGINX_HSTS` | `max-age=300` (commencer court ; voir la note HSTS ci-dessous) |
| `APP_SECRET` | `openssl rand -hex 32` (32 caractères au moins, sinon refus au démarrage) |
| `MARIADB_PASSWORD` | `openssl rand -hex 24` |
| `MARIADB_ROOT_PASSWORD` | `openssl rand -hex 24` |
| `MAILPIT_DOMAINE` | `mailpit-laetitia.cf2m.tech` |
| `MAILPIT_UI_AUTH` | `utilisateur:mot_de_passe` (mot de passe : `openssl rand -hex 16`). **Secret de niveau administrateur** : l'interface donne les liens de réinitialisation de tous les comptes |
| `HEBERGEUR_NOM` | `CF2M` |
| `HEBERGEUR_ADRESSE` | adresse du CF2M, **à définir** (vide = la page « Mentions légales » affiche « Hébergeur en cours de sélection ») |
| `PAYMENT_GATEWAY` | `fake` (paiement simulé ; Stripe n'est pas activé sur cette préproduction) |

Ne **pas** saisir les variables fixées par `deploiement/dokploy/compose.yaml` : `APP_ENV=prod`, `APP_DEBUG=0`, `DEFAULT_URI`, `DEMO_BANDEAU=1`, `TRUSTED_PROXIES` vide, `MAILER_DSN=smtp://mailpit:1025`, `MAILER_CAPTURE=1`, `SAUVEGARDES=dokploy`. Elles ne sont pas modifiables ici (détail de `MAILER_CAPTURE` et `SAUVEGARDES` : § 4).

Remarques :

- `MARIADB_PASSWORD` et `MARIADB_ROOT_PASSWORD` ne sont lus **qu'à la création du volume** `database_data`. Les changer après le premier déploiement ne change pas le mot de passe de la base : il faut alors modifier le compte dans MariaDB (`ALTER USER`), sinon l'application ne se connecte plus.
- Les valeurs sont écrites **en clair** dans un fichier `.env` sur le serveur partagé (risque accepté, § 6).
- `NGINX_HSTS` : rester à `max-age=300` au début. Après une à deux semaines sans incident, passer à `max-age=31536000; includeSubDomains` (entre guillemets doubles). **Jamais `preload`.**

### Étape 3 : « Isolated Deployment » avant le premier déploiement

Activer **Isolated Deployment** dans les réglages de l'application, **avant** le premier déploiement. L'objectif : les autres applications du serveur ne partagent pas le réseau de `nginx` (voir § 1, dernier point, et § 6). Ce contrôle se refait **après chaque déploiement** (étape 7 et § 3, étape 10).

### Étape 4 : deux domaines (onglet Domains)

| Hôte | Service | Port | HTTPS |
|------|---------|------|-------|
| `laetitia.cf2m.tech` | `nginx` | `80` | coché (certificat Let's Encrypt par Traefik) |
| `mailpit-laetitia.cf2m.tech` | `nginx` | `80` | coché |

Les deux domaines pointent vers `nginx` : c'est lui qui distingue la boutique et Mailpit par l'en-tête `Host`. Les noms doivent être **identiques** à `DOMAINE` et `MAILPIT_DOMAINE`.

### Étape 5 : premier déploiement

Lancer **Deploy**. Ordre attendu : `database` en bonne santé, `migrations` (qui doit se terminer avec succès : les journaux se terminent sans erreur), puis `php` et `worker`, puis `nginx`. Si `migrations` échoue, `php` et `worker` ne démarrent pas (§ 7).

### Étape 6 : démo et premier administrateur

Ouvrir le **terminal du service `php`** dans Dokploy (ou, sur le serveur, `docker exec -it <conteneur php> sh`, nom trouvé par `docker ps`) et lancer :

```bash
php bin/console app:demo:installer
php bin/console app:admin:creer <email> --aleatoire
```

- `app:demo:installer` installe le catalogue de démonstration (2 catégories, 24 pianos avec images), sans aucun compte. Idempotente.
- `app:admin:creer --aleatoire` crée un administrateur à email vérifié et affiche le mot de passe **une seule fois** : le noter dans un gestionnaire de mots de passe.

Ces commandes s'exécutent dans le conteneur `php`, avec les variables de l'onglet Environment.

### Étape 7 : contrôles

Depuis un poste, sans identifiant :

```bash
# Redirection http -> https (attendu : 301 ou 308 avec Location: https://laetitia.cf2m.tech/)
curl -sI http://laetitia.cf2m.tech/ | head -n 5

# Site (attendu : 200), en-têtes de sécurité (HSTS, CSP par nonce, X-Robots-Tag)
curl -sI https://laetitia.cf2m.tech/ | grep -iE '^(HTTP|strict-transport|content-security|x-robots)'

# Mailpit (attendu : 401, authentification demandée)
curl -sI https://mailpit-laetitia.cf2m.tech/ | head -n 1
```

Si `http://laetitia.cf2m.tech/` répond 200 au lieu d'une redirection : la redirection n'est pas posée par Traefik ; nginx n'écoute qu'en clair et ne redirige pas. À régler côté Dokploy avant d'ouvrir le site.

Contrôle de l'IP réelle, dans les journaux de `nginx` : la première colonne doit être l'adresse du visiteur, jamais une adresse de Traefik ou du réseau Docker (noms réels : `docker ps --format '{{.Names}}'`) :

```bash
docker logs --tail 20 <conteneur-nginx>
```

Contrôle des réseaux, sur le serveur :

```bash
# Réseaux de chaque conteneur de la pile
docker inspect -f '{{.Name}} : {{range $n, $_ := .NetworkSettings.Networks}}{{$n}} {{end}}' \
  <conteneur-nginx> <conteneur-php> <conteneur-worker> <conteneur-database> <conteneur-mailpit>

# Seul nginx de l'application doit figurer sur le réseau de Traefik (sans les autres applications)
docker network inspect dokploy-network --format '{{range .Containers}}{{.Name}}{{"\n"}}{{end}}'

# Réseaux internes : Internal doit valoir true
docker network ls --format '{{.Name}}' | grep -E 'donnees|courrier'
docker network inspect <nom-du-reseau> --format '{{.Internal}}'
```

Attendu : `nginx` sur `web` et `courrier_ui` (plus le réseau de Traefik) ; `php` sur `web`, `donnees`, `courrier` ; `worker` sur `web`, `donnees`, `courrier` ; `database` sur `donnees` seul ; `mailpit` sur `courrier` et `courrier_ui`. Sur le réseau de Traefik, **seul** le conteneur `nginx` de cette application. Si « Isolated Deployment » a créé un réseau propre à l'application, contrôler ce réseau à la place de `dokploy-network`.

### Étape 8 : les cinq Schedules

Équivalents de `scripts/crontab.exemple`. Service : `php`. Commande (chemin relatif au dossier de l'application, `/var/www/html`) :

| Schedule | Commande | Cron | Équivalent crontab |
|----------|----------|------|--------------------|
| Stock de démonstration | `php bin/console app:demo:reinitialiser-stock` | `5 * * * *` | toutes les heures, à la 5e minute |
| Expiration des commandes | `php bin/console app:commandes:expirer` | `10 * * * *` | toutes les heures (24 h par défaut, ADR 0012) |
| Expédition de démonstration | `php bin/console app:demo:expedier-commandes` | `*/15 * * * *` | toutes les 15 minutes |
| Comptes non confirmés | `php bin/console app:comptes:purger-non-confirmes --jours=7` | `30 4 * * *` | 4 h 30 |
| Messages en échec | `php bin/console app:messenger:purger-echecs --jours=30` | `45 4 * * *` | 4 h 45 |

La sauvegarde de `crontab.exemple` (3 h) n'a pas d'équivalent ici : ce sont les **Volume Backups** (étape 9).

Fuseau : les heures sont celles de Paris. Vérifier le fuseau proposé par Dokploy ou celui du serveur (`timedatectl`) et décaler les cron si besoin.

### Étape 9 : sauvegardes (Volume Backups)

Ce sont les **seules** sauvegardes de cette préproduction (choix de l'exploitante). Ce sont des copies de volume à chaud, pas un dump cohérent garanti : risque accepté (ADR 0014). Volumes à sauvegarder (`<application>` = nom de l'application Dokploy) :

- `<application>_database_data` : la base (comptes, commandes) ;
- `<application>_uploads` : les images des pianos.

Destination : un **bucket S3 privé et chiffré** (chiffrement côté serveur, accès restreint à un compte dédié). Les clés d'accès ne sont jamais notées dans le dépôt.

Réglages **obligatoires** dans Dokploy, pour chacun des deux volumes : **une sauvegarde par nuit, 7 sauvegardes conservées**. La page « Données personnelles » annonce exactement ces réglages (§ 4). S'ils changent, ou si un prestataire de stockage est nommé, mettre à jour les gabarits `templates/legal/donnees_personnelles.{fr,en,ja}.html.twig` **avant** le changement : sinon la page devient inexacte. Le prestataire de stockage S3 n'est **pas encore choisi** (la page le dit).

Non sauvegardés, sans gravité : `media_cache` (miniatures régénérées) et `share` (sessions, limiteurs : une restauration déconnecte les visiteurs).

Procédure de restauration : **non encore éprouvée** ; à rédiger après un essai de restauration sur une copie.

### Étape 10 : mise à jour et retour arrière

**Mise à jour.** Ordre à respecter : une sauvegarde avant le déploiement, puisque le déploiement joue les migrations.

1. Le nouveau SHA est celui du **dernier commit de `main` dont le job « image » est vert** (onglet Actions du dépôt) ; le noter en entier (40 caractères). Ne pas utiliser une étiquette `sha256-…`.
2. Lancer une **sauvegarde manuelle** des volumes `database_data` et `uploads` (Volume Backups).
3. Dans l'onglet Environment, remplacer `IMAGE_TAG` par le nouveau SHA.
4. **Redeploy**.
5. Contrôles de l'étape 7 et journaux du service `migrations`.

**Retour arrière.** Remettre l'ancien `IMAGE_TAG` (SHA précédent), puis **Redeploy**. Les migrations déjà jouées **ne sont pas annulées** : le retour fonctionne seulement si l'ancienne version accepte le schéma nouveau (migrations compatibles avec la version précédente). Si ce n'est pas le cas, restaurer la sauvegarde de l'étape 9 (procédure à éprouver, § 8).

---

## 4. Mailpit : emails capturés, jamais envoyés

- Le service `mailpit` reçoit tous les emails (`MAILER_DSN=smtp://mailpit:1025`, `MAILER_CAPTURE=1`). Aucun email n'est envoyé à l'extérieur. Le garde-fou de l'entrypoint n'accepte que ce DSN exact dans ce mode.
- Les messages sont gardés **en mémoire** (500 au plus) : ils disparaissent au redémarrage du conteneur.
- Les liens de réinitialisation de mot de passe n'arrivent pas non plus aux visiteuses : elles ne peuvent les obtenir que par l'administratrice.
- **Un compte que l'administratrice n'a pas validé à la main est supprimé après 7 jours** (`app:comptes:purger-non-confirmes --jours=7`, Schedule de l'étape 8). Les comptes ayant une commande et les administrateurs ne sont jamais purgés.
- L'interface est sur `https://mailpit-laetitia.cf2m.tech/`, protégée par `MAILPIT_UI_AUTH`. Elle affiche les liens de réinitialisation de mot de passe de **tous** les comptes : le secret est de niveau administrateur.

**Conséquence pour l'inscription et l'achat.** Une visitrice ne reçoit pas son email de confirmation, et un email non confirmé bloque la commande (ADR 0006). La confirmation se fait donc **à la main** par l'administratrice : back-office, compte concerné, action « marquer l'email vérifié ». Les contrôles des emails (fr, en, ja) se font dans Mailpit.

### Deux variables fixées par le fichier, et la page « Données personnelles »

Ces deux variables sont écrites **en dur** dans `deploiement/dokploy/compose.yaml` (ancre `x-env-base`) : rien à saisir dans l'onglet Environment. Elles décrivent la préproduction à la page « Données personnelles » (`config/services.yaml` : `app.legal.emails_captures` et `app.legal.sauvegardes`, exposés à Twig par `config/packages/twig.yaml`).

| Variable | Dokploy (fichier) | Défaut de `.env` (dev et variante VPS) | Rôle |
|----------|-------------------|----------------------------------------|------|
| `MAILER_CAPTURE` | `1` | `0` | Emails capturés par Mailpit, jamais envoyés. Ouvre aussi l'exception du garde-fou de l'entrypoint, qui n'accepte alors que `MAILER_DSN=smtp://mailpit:1025`. |
| `SAUVEGARDES` | `dokploy` | `restic` | Mode de sauvegarde décrit à la page : `dokploy` (Volume Backups) ou `restic` (variante VPS). |

La variante VPS ne fixe ni l'une ni l'autre : elle garde les défauts de `.env`. Les textes décrivent donc la préproduction Dokploy seulement quand `MAILER_CAPTURE=1` et `SAUVEGARDES=dokploy`.

Ce que la page « Données personnelles » dit alors, en résumé :

- **Emails** : ni transmis ni délivrés. Ils sont retenus dans Mailpit, accessibles seulement à l'administratrice, en mémoire, 500 au plus. Les liens de confirmation et de réinitialisation ne sont donc reçus par personne d'autre que l'administratrice.
- **Confirmation des adresses** : faite à la main par l'administratrice ; les comptes non confirmés sont supprimés au bout de 7 jours.
- **Sauvegardes** : base et images chiffrées, envoyées chaque nuit hors du serveur, 7 conservées. Prestataire de stockage **non encore choisi**.
- **Hébergeur** (mentions légales et données personnelles) : nom et adresse lus dans `HEBERGEUR_NOM` et `HEBERGEUR_ADRESSE` (Environment). Adresse vide = « en cours de sélection ».

**Obligation qui en découle.** Les Volume Backups doivent être réglés sur **une sauvegarde par nuit, 7 conservées** (étape 9). Sinon la page est inexacte. Changer ces réglages, ou nommer un prestataire, exige de mettre à jour `templates/legal/donnees_personnelles.{fr,en,ja}.html.twig`.

**Contrôle après chaque déploiement.** Ouvrir `https://laetitia.cf2m.tech/donnees-personnelles` et vérifier : le paragraphe « aucun fournisseur d'envoi d'emails » (et non « un fournisseur d'envoi »), le paragraphe « Sauvegardes » sur les sauvegardes chiffrées chaque nuit et 7 conservées, et le nom et l'adresse de l'hébergeur dans « Destinataires et sous-traitants ».

---

## 5. Mesure d'audience (Matomo)

La préproduction mesure sa fréquentation avec **Matomo**, hébergé par le CF2M (site n° 4). Le suivi est **soumis à consentement** : tant que la visiteuse n'a pas accepté, le navigateur ne contacte pas Matomo et ne dépose aucun cookie de mesure. Décision et choix techniques : ADR 0015 (`docs/architecture/decisions/0015-mesure-audience-matomo-avec-consentement.md`). Ce paragraphe ne répète que l'exploitation.

### Réglages (onglet Environment)

| Situation dans l'onglet Environment | Suivi |
|-------------------------------------|-------|
| Variables **absentes** | **actif**, avec les défauts du compose : `MATOMO_URL=https://matomo.cf2m.tech/`, `MATOMO_SITE_ID=4` |
| Les deux variables **écrites vides** (`MATOMO_URL=` et `MATOMO_SITE_ID=`) | **désactivé**, sans aucun message |
| Valeur **mal formée**, ou une seule des deux renseignée | **désactivé**, avec une erreur journalisée une seule fois |

- `MATOMO_URL` : adresse `https://` absolue finissant par `/`. `MATOMO_SITE_ID` : entier positif.
- Après modification de l'onglet : **Redeploy**.

### Comportement attendu

- **Avant l'accord** : le bandeau s'affiche ; aucune requête vers Matomo, aucun cookie Matomo.
- **Accord** : « Accepter » charge `matomo.js` et compte les pages vues. Les pages sont comptées une seule fois, y compris après navigation sans rechargement.
- **Refus et retrait** : « Refuser », ou le lien « Gérer les cookies » du pied de page (menu « Gérer la mesure d'audience » dans `/admin`, qui rouvre le bandeau), se font **sans rechargement** et s'appliquent aux autres onglets ouverts, même si Matomo était déjà chargé (consentement retiré par l'API de Matomo, cookies effacés).
- **Données non transmises** : les liens `mailto:` et `tel:` ne sont jamais transmis à Matomo. Dans `/admin`, il n'y a **pas de suivi des liens**.
- **Cookies Matomo** : `_pk_id` et `_pk_ref` durent 6 mois ; `_pk_ses` dure 30 minutes.

### Contrôles après déploiement

Dans un navigateur en navigation privée, avec les outils de développement (onglet Réseau) ouverts :

1. **Bandeau visible, rien envoyé avant l'accord** : le bandeau « mesure d'audience » apparaît en bas de page. L'onglet Réseau ne contient **aucune** requête vers `matomo.cf2m.tech` (ni `matomo.js`, ni `matomo.php`), et aucun cookie `_pk_*` n'est posé.
2. **Accord** : cliquer sur « Accepter ». Les requêtes vers `matomo.cf2m.tech` apparaissent (`matomo.js`, puis `matomo.php`). La visite est visible dans Matomo (site n° 4) après quelques minutes.
3. **Refus et retrait** : depuis un navigateur neuf, cliquer sur « Refuser » : aucune requête vers Matomo. Après un accord, le lien « Gérer les cookies » du pied de page rouvre le bandeau ; un refus alors choisi arrête les requêtes vers Matomo sans rechargement, dans tous les onglets ouverts ; les cookies `_pk_*` sont effacés.
4. **Politique de contenu** : l'origine de Matomo doit figurer dans la CSP, dans `script-src`, `connect-src` et `img-src` :
   ```bash
   curl -sI https://laetitia.cf2m.tech/ | grep -i content-security-policy
   ```
   La ligne doit contenir `https://matomo.cf2m.tech`. Sans suivi actif, cette origine est absente.

### Tests JavaScript

Les modules de la mesure ont des tests hors navigateur : `sh tests/Js/lancer.sh`, depuis la racine du dépôt (Docker requis ; Node tourne dans un conteneur jetable). **Ils ne sont pas encore lancés par la CI.**

### Réglages à obtenir du CF2M

Ces points relèvent de l'administrateur de Matomo (CF2M) ; à confirmer par écrit avant la mise en ligne :

- **anonymisation des adresses IP** sur au moins 2 octets ;
- **durée de conservation** des journaux de visite : **à définir** avec le CF2M ;
- **extensions** HeatmapSessionRecording, FormAnalytics et MediaAnalytics : à **désactiver côté site** (aucun enregistrement de session, de formulaire ni de média) ; **à confirmer par le CF2M** : les noms exacts des commandes FormAnalytics et MediaAnalytics, et la liste complète des extensions actives sur le site n° 4 ;
- **origine du site n° 4** fixée à `https://laetitia.cf2m.tech` ;
- **contrat de sous-traitance** entre l'éditrice et le CF2M : **à établir**.

> **Rappel.** La page « Données personnelles » (`templates/legal/donnees_personnelles.{fr,en,ja}.html.twig`) décrit ces réglages : durée de conservation, anonymisation, hébergeur de Matomo, durée des cookies. Tout changement de l'un d'eux exige de mettre à jour les trois gabarits **avant** le changement, comme pour les sauvegardes (§ 4).

---

## 6. Risques acceptés

| Risque | Détail |
|--------|--------|
| IP réelle confiée à Traefik et à l'isolation | Un conteneur voisin qui joindrait `nginx` directement peut forger le dernier élément de `X-Forwarded-For` et fausser l'IP (limiteurs de tentatives). Le schéma et l'hôte ne peuvent pas être falsifiés. Atténué par « Isolated Deployment » (§ 3, étape 3). |
| Environment en clair sur le serveur | Les secrets sont écrits dans un fichier `.env` sur le serveur Dokploy partagé. |
| Déploiement par étiquette | `IMAGE_TAG` désigne une étiquette `php-<sha>`/`nginx-<sha>`. Quiconque peut publier sur GHCR peut la réécrire. Les digests (`DIGEST_PHP`, `DIGEST_NGINX`) sont facultatifs et non exigés. |
| SMTP de Mailpit joignable depuis nginx | `nginx` partage `courrier_ui` avec `mailpit` : le port 1025 y est joignable. Sans envoi réel, aucun effet sur les tiers. |
| Pas de sauvegarde automatique avant migration | Les migrations sont jouées au déploiement ; la sauvegarde avant mise à jour est manuelle (§ 3, étape 10). |
| Mot de passe Mailpit | Un secret administrateur à partager avec une seule personne. |

---

## 7. Dépannage

### Le service refuse de démarrer (`entrypoint-prod : … Démarrage refusé.`)

Le message nomme la variable en cause. Le texte cite « secrets.env » : dans Dokploy, il faut lire **l'onglet Environment**.

| Message | Cause et correction |
|---------|---------------------|
| `X est vide ou absente` | Variable manquante ou vide : la renseigner dans Environment, puis Redeploy. |
| `APP_SECRET est trop court` | Régénérer avec `openssl rand -hex 32`. |
| `contient une valeur de développement` | Une valeur de `.env` de développement est passée (`app_dev_password`, `localhost`, `mailer:1025`) : la remplacer. |
| `le mot de passe de DATABASE_URL contient des caractères à encoder` | `MARIADB_PASSWORD` n'est pas hexadécimal : régénérer avec `openssl rand -hex 24`. Ne pas le changer après le premier déploiement (§ 3, étape 2). |
| `PAYMENT_GATEWAY=stripe exige …` | Non applicable ici (`fake`). |
| `APP_ENV vaut …` ou `APP_DEBUG vaut …` | Variables figées par le compose : ne pas les surcharger. |

Avant le démarrage, Compose refuse aussi le fichier si une variable obligatoire manque (par exemple `IMAGE manquante (onglet Environment)`, `MARIADB_PASSWORD manquant …`). Le message apparaît dans les journaux de déploiement.

### Migrations en échec

`php` et `worker` ne démarrent pas (condition `service_completed_successfully`). Lire les journaux du service `migrations`. MariaDB n'annule pas un `ALTER` partiel : si le schéma est à moitié modifié, corriger la migration puis Redeploy, ou restaurer la sauvegarde (§ 3, étape 9) avant de relancer.

### Certificat non délivré

Causes fréquentes : DNS pas encore propagé ou pointant ailleurs (`dig +short <domaine>`) ; port 80 non joignable depuis Internet (le défi HTTP de Let's Encrypt passe par lui) ; limite de Let's Encrypt après de nombreux échecs. Ne pas relancer en boucle : attendre, puis corriger le DNS et relancer une fois. Les journaux de Traefik donnent l'erreur exacte.

### Réponse 400 sur le site

L'en-tête `Host` ne correspond pas à `SYMFONY_TRUSTED_HOSTS` : vérifier qu'il vaut `^laetitia\.cf2m\.tech\z` et que `DOMAINE` est identique au domaine de l'onglet Domains.

### Connexion coupée sans réponse

Requête avec un `Host` inconnu : `nginx` répond par `return 444` (connexion fermée sans réponse). Normal pour un test sur l'adresse IP.

### 502 ou 503 de Traefik

`nginx` ou `php` ne répond pas. Vérifier l'état des conteneurs (`docker ps`, colonne STATUS : `healthy` attendu pour `php`) et les journaux de `php`. `nginx` attend `php` en bonne santé.

### Échec du pull : « failed to resolve reference … php-sha256-… : not found »

`IMAGE_TAG` contient une étiquette `sha256-…` (attestation ou signature affichée par GHCR), pas une image. Remplacer la valeur par le **SHA git complet** de `main` dont le job « image » est vert, puis Redeploy.

### Échec du pull : « unauthorized » ou « denied »

Le paquet GHCR est **privé**. Le passer en **Public** (GitHub → Packages → `symclaude-laetitia` → Package settings → Change visibility), ou déclarer un registre GHCR dans Dokploy avec un jeton `read:packages`, puis Redeploy.

### Images des pianos absentes

Le volume `uploads` doit appartenir à l'utilisateur 1000 (`app`). Un volume créé par une autre image peut avoir un autre propriétaire : le signaler, ne pas recréer le volume sans sauvegarde.

### Emails absents dans Mailpit

Consulter les journaux de `worker` (consommation de la file `async`). Les échecs d'envoi sont dans la table `messenger_messages` (`php bin/console messenger:failed:show`), purgés après 30 jours.

---

## 8. Points à définir

- **Adresse de l'hébergeur** (`HEBERGEUR_ADRESSE`) : à fournir par le CF2M.
- **Volume Backups** : une sauvegarde par nuit, 7 conservées (à régler dans Dokploy, étape 9) ; **prestataire de stockage S3** : non encore choisi ; **procédure de restauration** : à éprouver.
- **Fuseau des Schedules** : à vérifier dans Dokploy.
- **Réseau réel après « Isolated Deployment »** : à confirmer par le contrôle de l'étape 7.
- **Mesure d'audience (§ 5)** : durée de conservation des journaux Matomo, contrat de sous-traitance avec le CF2M, et réponses du CF2M listées au § 5 (anonymisation des IP, extensions actives sur le site n° 4).
