# Préproduction sur VPS

[Retour à l'accueil](../../README.md)

Guide d'installation, de déploiement et d'exploitation de la préproduction publique (démonstrateur, paiement simulé). Décision : [ADR 0009](../architecture/decisions/0009-preproduction-sur-vps.md). Les fichiers décrits ici sont dans le dépôt ; **le VPS dédié n'existe pas encore** : ce guide se suit le jour où le VPS et le nom de domaine sont disponibles.

> **Qui lance quoi.** Claude ne se connecte jamais au serveur. Toutes les commandes de ce guide sont lancées par l'exploitante, sur le serveur (SSH) ou sur son poste. Les valeurs entre chevrons (`<domaine>`, `<sha>`, `<propriétaire>/<dépôt>`…) sont à remplacer ; ne jamais committer de valeur réelle.

## Deux variantes de préproduction

| Variante | Serveur | Fichiers | Guide |
|----------|---------|----------|-------|
| **A. VPS dédié** (ce document) | VPS commandé, nginx publie 80 et 443, TLS par certbot | `compose.prod.yaml`, `scripts/` (`deployer.sh`, `sauvegarder.sh`), restic | ce document |
| **B. Dokploy (serveur de formation CF2M)** | Serveur partagé, Traefik termine le TLS (Let's Encrypt) | `deploiement/dokploy/compose.yaml`, `docker/nginx/prod-proxy/`, `deploiement/dokploy/env.exemple` | [dokploy-preprod.md](dokploy-preprod.md) |

La variante B n'utilise ni `scripts/deployer.sh` ni restic : ses sauvegardes sont les Volume Backups de Dokploy, et ses tâches planifiées sont les Schedules de Dokploy. Les paragraphes de ce document sur les scripts, le certificat certbot et la crontab ne s'appliquent pas à la variante B. Les deux variantes partagent les images construites par la CI et les règles de l'application (ADR 0009). La variable `SAUVEGARDES` (`restic` par défaut) n'est fixée à `dokploy` que par `deploiement/dokploy/compose.yaml` (voir [dokploy-preprod.md](dokploy-preprod.md) § 4).

## Sommaire

1. Vue d'ensemble
2. Prérequis du serveur
3. Arborescence et fichiers à copier
4. Secrets et configuration
5. Certificat TLS (certbot)
6. Premier déploiement
7. Déploiement d'une nouvelle version et retour arrière
8. Sauvegardes et restauration
9. Tâches planifiées
10. Limites de la démonstration
11. Liste de contrôle avant ouverture
12. Éléments à fournir avant l'ouverture
13. Essai local de la pile de production
14. Exploitation courante
15. Dépannage
16. Risques acceptés et reportés

---

## 1. Vue d'ensemble

Un seul fichier `compose.prod.yaml` (autonome, distinct de `compose.yaml` qui est le dev). Aucun code source sur le serveur : les images sont construites par GitHub Actions (job `image`, sur `main`) et publiées sur GHCR.

| Service | Image | Rôle | Réseaux | Ports publiés |
|---------|-------|------|---------|---------------|
| `nginx` | `<IMAGE>:nginx-<sha>` | TLS, fichiers statiques, FastCGI vers `php` | `web` | **80, 443** (les seuls de la pile) |
| `php` | `<IMAGE>:php-<sha>` | php-fpm (8 processus au plus) | `web`, `donnees` | aucun |
| `worker` | même image que `php` | `messenger:consume async` (envoi des emails) | `web`, `donnees` | aucun |
| `database` | `mariadb:11.4` (digest épinglé) | base de données | `donnees` | aucun |

- Réseau `donnees` : **interne** (`internal: true`), sans sortie vers Internet ; `database` n'y est joignable que depuis `php` et `worker`.
- Réseau `web` : ordinaire (sortie nécessaire pour `php` et `worker`, en particulier vers le SMTP du fournisseur).
- Volumes : `database_data` (MariaDB), `uploads` (images produits, écrit par `php`, lu par `nginx`), `media_cache` (miniatures Liip, idem), `share` (`var/share` : sessions, limiteurs, signal d'arrêt du worker ; partagé par `php` et `worker`).
- Pas de Redis : un seul conteneur `php`, le volume `share` suffit (ADR 0009 § 1).
- Limites mémoire : `php` 768 Mo, `worker` 256 Mo, `database` 640 Mo, `nginx` 128 Mo (total 1,8 Go).
- Durcissement : `read_only` (système de fichiers de l'image en lecture seule, tmpfs ciblés), `cap_drop: ALL`, `no-new-privileges`, journaux `json-file` rotatifs (10 Mo × 5).

```mermaid
flowchart LR
    Client["Navigateur"] -->|"80 / 443"| Nginx["nginx<br/>TLS, statiques"]
    Nginx -->|"FastCGI php:9000"| PHP["php (php-fpm)"]
    PHP -->|"réseau donnees"| DB[("database<br/>MariaDB 11.4")]
    Worker["worker<br/>messenger:consume"] -->|"réseau donnees"| DB
    PHP -->|"file messenger_messages"| DB
    Worker -->|"SMTP (sortie)"| SMTP["Fournisseur SMTP"]
```

---

## 2. Prérequis du serveur

**Matériel** : VPS Debian ou Ubuntu (version LTS récente), 2 vCPU, 2 à 4 Go de mémoire. Un VPS plus petit ne tient pas les plafonds mémoire de `compose.prod.yaml`.

**Logiciels** :

- Docker Engine et le plugin Compose (`docker compose version` doit répondre). Installer selon la documentation officielle de Docker pour la distribution du serveur.
- Paquets système : `certbot` (renouvellement TLS, avec son minuteur systemd), `restic` (sauvegardes hors serveur), `ufw`, `unattended-upgrades`. Facultatif : `gh` (vérification de l'attestation d'image, voir § 6).

```bash
sudo apt update
sudo apt install -y certbot restic ufw unattended-upgrades
```

**Utilisateur de déploiement** : un compte dédié (pas `root`), connexion par clé SSH, membre du groupe `docker`. Attention : appartenir au groupe `docker` équivaut à disposer de `root` sur le serveur.

```bash
sudo usermod -aG docker <utilisateur-de-deploiement>   # puis se reconnecter
```

**SSH** (à faire après avoir vérifié la connexion par clé dans une **seconde** session ouverte) : dans `/etc/ssh/sshd_config.d/10-durcissement.conf` :

```text
PasswordAuthentication no
PermitRootLogin no
```

```bash
sudo sshd -t && sudo systemctl reload ssh
```

**Pare-feu** : seuls 22, 80 et 443 sont ouverts. Docker contourne `ufw` pour les ports publiés : la vraie protection est que seuls `nginx` publie des ports (vérifié au § 11).

```bash
sudo ufw default deny incoming
sudo ufw allow 22/tcp
sudo ufw allow 80/tcp
sudo ufw allow 443/tcp
sudo ufw enable
```

**Mises à jour de sécurité du système** : `sudo dpkg-reconfigure -plow unattended-upgrades` (activation automatique).

**DNS** : un enregistrement `A` du domaine vers l'IPv4 du VPS. Ne pas créer d'enregistrement `AAAA` tant que l'IPv6 n'est pas traitée (§ 16, point IPv6).

**Extérieur au serveur** (à obtenir avant le déploiement) :

- un fournisseur SMTP hébergé dans l'Union européenne (identifiants) et les enregistrements SPF, DKIM et DMARC du domaine ;
- un espace de stockage compatible S3 pour les sauvegardes `restic` ;
- le nom de l'éditeur pour les mentions légales (§ 12).

---

## 3. Arborescence et fichiers à copier

```text
/srv/maison-clavier/
├── compose.prod.yaml            copie de compose.prod.yaml du dépôt
├── deploiement.env              non secret (copie de deploiement.env.exemple)
├── secrets.env                  0600 (copie de secrets.env.exemple)
├── secrets-db.env               0600 (copie de secrets-db.env.exemple)
├── restic.env                   0600, facultatif (copie de restic.env.exemple)
├── scripts/
│   ├── deployer.sh  lib.sh  sauvegarder.sh  restaurer.sh  test-fumee.sh
│   └── crontab.exemple
├── acme/                        défi ACME de certbot (créé par l'exploitante)
├── sauvegardes/                 sauvegardes locales (créé par sauvegarder.sh, 0700)
└── deploiement.env.precedent    créé par deployer.sh (version précédente)
```

Le serveur n'a besoin **ni du code source, ni de Composer, ni de git** (ADR 0009 § 3).

```bash
sudo mkdir -p /srv/maison-clavier/scripts /srv/maison-clavier/acme
sudo chown -R <utilisateur-de-deploiement>: /srv/maison-clavier
```

Depuis le poste de l'exploitante, à partir du dépôt (remplacer `<serveur>` et l'utilisateur) :

```bash
scp compose.prod.yaml <utilisateur-de-deploiement>@<serveur>:/srv/maison-clavier/
scp -r scripts <utilisateur-de-deploiement>@<serveur>:/srv/maison-clavier/
scp deploiement.env.exemple secrets.env.exemple secrets-db.env.exemple restic.env.exemple \
    <utilisateur-de-deploiement>@<serveur>:/srv/maison-clavier/
```

Puis, sur le serveur :

```bash
cd /srv/maison-clavier
chmod 755 scripts/*.sh
cp deploiement.env.exemple deploiement.env
cp secrets.env.exemple secrets.env
cp secrets-db.env.exemple secrets-db.env
cp restic.env.exemple restic.env          # facultatif tant que les sauvegardes hors serveur ne sont pas prêtes
chmod 644 deploiement.env
chmod 600 secrets.env secrets-db.env restic.env
```

---

## 4. Secrets et configuration

Trois fichiers de secrets, chargés par Compose (`env_file`), jamais dans git ni dans l'image. Ils appartiennent à l'utilisateur de déploiement (Compose les lit avec ses droits) et ont les droits **0600**. `scripts/deployer.sh` refuse de démarrer si ce n'est pas le cas.

Générer les valeurs **sur le serveur**, dans un shell où `umask` est restrictif :

```bash
umask 077
openssl rand -hex 32    # APP_SECRET (64 caractères)
openssl rand -hex 24    # MARIADB_PASSWORD et MARIADB_ROOT_PASSWORD (à générer deux fois)
```

### 4.1 `secrets.env` (php et worker)

| Variable | Valeur | Remarque |
|----------|--------|----------|
| `APP_SECRET` | `openssl rand -hex 32` | Propre au serveur. 32 caractères au moins, sinon refus au démarrage |
| `DATABASE_URL` | `mysql://app:<MARIADB_PASSWORD>@database:3306/app?serverVersion=11.4.0-MariaDB&charset=utf8mb4` | Même mot de passe que `MARIADB_PASSWORD` de `secrets-db.env` |
| `MAILER_DSN` | `smtp://<identifiant>:<mot-de-passe>@<hôte-smtp>:587` | Fournisseur SMTP réel (§ 12). Caractères spéciaux du mot de passe encodés (`urlencode`) |
| `DEFAULT_URI` | `https://<domaine>` | Liens absolus des emails, envoyés par le worker (sans requête HTTP) |
| `SYMFONY_TRUSTED_HOSTS` | `'^<domaine avec points échappés>$'` | Entre apostrophes (Compose interprète sinon le `$`). Ex. `'^demo\.exemple\.org$'` |
| `STRIPE_SECRET_KEY` | `rk_test_…` (recommandée) ou `sk_test_…` | **Seulement si `PAYMENT_GATEWAY=stripe`** (§ 6.5). Clé de test : une clé `live` est refusée au démarrage |
| `STRIPE_WEBHOOK_SECRET` | `whsec_…` | **Seulement si `PAYMENT_GATEWAY=stripe`** : secret du point de terminaison webhook en mode test (§ 6.5), différent de celui de la Stripe CLI |

Fixées par `compose.prod.yaml` et **non modifiables** depuis `secrets.env` (les variables de `environment:` l'emportent sur `env_file:`) : `APP_ENV=prod`, `APP_DEBUG=0`, `DEMO_BANDEAU=1`, `TRUSTED_PROXIES` (vide : nginx parle FastCGI directement, aucun proxy HTTP devant Symfony). Le quota de démonstration (`DEMO_QUOTA_EXEMPLAIRES_PAR_JOUR=3`) vient du fichier `.env` figé dans l'image.

**Ce que refuse `docker/php/entrypoint-prod.sh`** (le démarrage de `php` et `worker` échoue, avec un message dans `docker compose logs php`) :

- `APP_SECRET`, `DATABASE_URL`, `MAILER_DSN`, `DEFAULT_URI` ou `SYMFONY_TRUSTED_HOSTS` vide ou absente : `secrets.env` incomplet ;
- `APP_SECRET` de moins de 32 caractères ;
- `DATABASE_URL` contenant `app_dev_password` (mot de passe de développement) ;
- `MAILER_DSN` contenant `mailer:1025` ou `localhost`, `DEFAULT_URI` ou `SYMFONY_TRUSTED_HOSTS` contenant `localhost` : valeurs de développement, qui feraient un site inaccessible ou des liens faux ;
- `APP_ENV` différent de `prod` ou `APP_DEBUG` différent de `0`.
- `PAYMENT_GATEWAY` différent de `fake` et de `stripe`, ou `stripe` sans `STRIPE_SECRET_KEY` de test (`sk_test_…` ou `rk_test_…`) ni `STRIPE_WEBHOOK_SECRET` commençant par `whsec_` (§ 6.5).

Ces refus empêchent une préproduction lancée avec des valeurs de développement (audit B1). Seul l'essai local (§ 13) pose `PROD_LOCAL=1` pour accepter `localhost` et Mailpit ; ne jamais mettre `PROD_LOCAL` dans `secrets.env`.

### 4.2 `secrets-db.env` (service database seulement)

| Variable | Valeur |
|----------|--------|
| `MARIADB_DATABASE` | `app` |
| `MARIADB_USER` | `app` |
| `MARIADB_PASSWORD` | `openssl rand -hex 24`, reporté dans `DATABASE_URL` |
| `MARIADB_ROOT_PASSWORD` | `openssl rand -hex 24`, jamais utilisé par l'application |
| `MARIADB_ROOT_HOST` | `localhost` (le root n'est joignable que depuis le conteneur) |

Ces valeurs ne sont lues **qu'à la création du volume `database_data`**. Les changer ensuite ne modifie pas la base : il faudrait alors `ALTER USER` dans MariaDB et mettre `DATABASE_URL` à jour dans le même temps.

### 4.3 `restic.env` (sauvegardes hors serveur, facultatif)

`RESTIC_REPOSITORY` (dépôt S3 compatible), `RESTIC_PASSWORD` (ou `RESTIC_PASSWORD_FILE`), `AWS_ACCESS_KEY_ID`, `AWS_SECRET_ACCESS_KEY`. **Le mot de passe restic doit aussi être conservé hors du serveur** (gestionnaire de mots de passe) : sans lui, les sauvegardes sont illisibles.

Sans `restic.env`, `scripts/sauvegarder.sh` ne fait que la copie locale et l'annonce ; ne pas ouvrir le site au public dans cet état (§ 11).

### 4.4 `deploiement.env` (non secret)

| Variable | Valeur | Remarque |
|----------|--------|----------|
| `IMAGE` | `ghcr.io/<propriétaire>/<dépôt>` | En minuscules. Un seul paquet GHCR, deux étiquettes `php-<sha>` et `nginx-<sha>` |
| `IMAGE_TAG` | vide au départ | Écrit par `deployer.sh` |
| `DIGEST_PHP`, `DIGEST_NGINX` | vides au départ | Écrits par `deployer.sh` (`@sha256:…`) : l'image lancée est celle du digest relevé |
| `DOMAINE` | `<domaine>` | Sans schéma ni barre oblique |
| `NGINX_HSTS` | `max-age=300` | Voir § 5.2 pour le passage à un an |
| `NGINX_HTTPS_PORT` | vide | Utilisé seulement par l'essai local |
| `LETSENCRYPT_DIR` | `/etc/letsencrypt` | Valeur par défaut |
| `ACME_DIR` | `/srv/maison-clavier/acme` | Valeur par défaut |
| `HEBERGEUR_NOM`, `HEBERGEUR_ADRESSE` | nom et adresse du fournisseur du VPS | Affichés dans les mentions légales (`/mentions-legales`) et la page données personnelles ; non secrets. `compose.prod.yaml` les transmet à `php` et `worker`. Vides : texte provisoire « Hébergeur en cours de sélection ». Valeur entre guillemets si elle contient des espaces ; relancer `scripts/deployer.sh` pour qu'elle soit prise en compte |
| `PAYMENT_GATEWAY` | `fake` (valeur par défaut si la ligne est absente) ou `stripe` | Passerelle de paiement. `stripe` = Stripe Checkout en mode test, procédure au § 6.5. Changement pris en compte par `scripts/deployer.sh` |

---

## 5. Certificat TLS (certbot)

nginx termine TLS ; les certificats sont ceux de Let's Encrypt, montés en lecture seule. **Le certificat doit exister avant le premier démarrage de nginx** : sinon Docker crée un dossier vide à la place du certificat et nginx ne démarre pas.

### 5.1 Premier certificat (méthode standalone)

Le port 80 doit être libre : nginx ne doit pas encore tourner.

```bash
sudo certbot certonly --standalone -d <domaine> -m <adresse-de-contact> --agree-tos --no-eff-email
sudo ls /etc/letsencrypt/live/<domaine>/      # fullchain.pem et privkey.pem doivent exister
```

### 5.2 Passage au mode webroot (renouvellements sans arrêt)

Une fois le premier déploiement réussi (§ 6), nginx sert le défi ACME depuis `/srv/maison-clavier/acme`. On bascule les renouvellements sur cette méthode, avec un crochet qui recharge nginx :

```bash
sudo certbot reconfigure --webroot -w /srv/maison-clavier/acme -d <domaine> \
    --deploy-hook 'cd /srv/maison-clavier && COMPOSE_ENV_FILES=/srv/maison-clavier/deploiement.env docker compose -f compose.prod.yaml exec -T nginx nginx -s reload'
sudo certbot renew --dry-run
sudo systemctl list-timers | grep certbot     # le minuteur de renouvellement doit être présent
```

### 5.3 HSTS par étapes

- **Maintenant** : `NGINX_HSTS=max-age=300` dans `deploiement.env` (HTTPS en validation).
- **Après une à deux semaines sans incident** : `NGINX_HSTS='max-age=31536000; includeSubDomains'`, puis recréer nginx :

```bash
cd /srv/maison-clavier
export COMPOSE_ENV_FILES=/srv/maison-clavier/deploiement.env
docker compose -f compose.prod.yaml up -d --wait nginx
```

`includeSubDomains` impose HTTPS à **tous** les sous-domaines : n'activer qu'après avoir vérifié qu'il n'en existe pas en HTTP seul. **Jamais `preload`** (ADR 0008).

---

## 6. Premier déploiement

### 6.1 Rendre le paquet GHCR public

Le dépôt est public (décision de l'exploitante) : l'image doit l'être aussi, pour que le serveur la télécharge sans jeton. Sur GitHub : profil ou organisation → *Packages* → paquet `<dépôt>` → *Package settings* → *Change visibility* → **Public**. Vérification depuis le serveur, sans connexion :

```bash
docker logout ghcr.io 2>/dev/null; docker pull ghcr.io/<propriétaire>/<dépôt>:php-<sha>
```

Le paquet n'existe qu'après le premier passage sur `main` du job `image` (onglet *Actions* du dépôt). Le `<sha>` est le **SHA complet** (40 caractères) du commit publié : la CI étiquette les images avec `github.sha`, et une forme abrégée ne retrouve pas l'étiquette. Il se lit dans l'exécution du job `image` (onglet *Actions*) ou par `git rev-parse main` sur le poste.

### 6.2 Déployer

```bash
cd /srv/maison-clavier
scripts/deployer.sh <sha>
```

Le script, dans l'ordre, s'arrête au premier échec :

1. prérequis : `deploiement.env`, `secrets.env` et `secrets-db.env` présents en 0600, `DOMAINE` et `IMAGE` définis, validation de la configuration Compose ;
2. récupération des images `nginx`, `php` et `worker` ; relevé des digests réels, écrits dans `deploiement.env` ;
3. démarrage de `database` ; **sauvegarde** `avant-deploiement` (§ 8) ;
4. **migrations** avec la nouvelle image (`doctrine:migrations:migrate`), l'ancienne version restant en service ;
5. bascule : `up -d --remove-orphans --wait` ; le worker reçoit `SIGTERM` et finit son message ;
6. contrôles : `APP_ENV=prod` et debug désactivé (`bin/console about`), migrations à jour, messages en échec affichés, test de fumée (`scripts/test-fumee.sh https://<domaine>`).

Vérification facultative de la provenance (attestation GitHub, nécessite `gh` installé et connecté au compte) :

```bash
DEPLOYER_VERIFIER_ATTESTATION=1 scripts/deployer.sh <sha>
```

### 6.3 Commandes à lancer une fois, sur le serveur

Pour toutes les commandes de console suivantes, définir d'abord, dans la session :

```bash
cd /srv/maison-clavier
export COMPOSE_ENV_FILES=/srv/maison-clavier/deploiement.env
```

Compose lit sinon `.env` (absent) et ne trouve pas `compose.yaml` (absent sur le serveur) : d'où `-f compose.prod.yaml` dans chaque commande.

**Catalogue de démonstration** (catégories « Pianos à queue » et « Pianos droits », 24 pianos avec images, **aucun compte**, idempotent) :

```bash
docker compose -f compose.prod.yaml exec php php bin/console app:demo:installer
```

Sur une préproduction déjà installée, après le déploiement de la version qui ajoute les pianos droits (migration `Version20261211103448`, qui donne à la catégorie existante la forme `queue` et le slug `pianos-a-queue`), lancer la même commande : elle crée la catégorie « Pianos droits » et ses 12 pianos. Les pianos déjà présents ne sont pas modifiés.

**Premier administrateur** (rôle `ROLE_ADMIN`, email marqué vérifié) : le mot de passe est généré et **affiché une seule fois** ; le noter dans un gestionnaire de mots de passe. Remplacer `<email-admin>` par l'adresse de l'exploitante.

```bash
docker compose -f compose.prod.yaml exec php php bin/console app:admin:creer <email-admin> --aleatoire
```

Sans `--aleatoire`, la commande demande le mot de passe deux fois, masqué (terminal interactif requis : ne pas ajouter `-T` à `exec`). Refus si l'adresse existe déjà : la promotion d'un compte existant se fait dans le back-office (`/admin/comptes`). Se connecter ensuite sur `https://<domaine>/connexion`, puis `https://<domaine>/admin`.

### 6.4 Planification

Installer les tâches du § 9 (`crontab -e` de l'utilisateur de déploiement).

### 6.5 Paiement Stripe en mode test (facultatif)

Tant que `PAYMENT_GATEWAY=fake`, rien à faire : le paiement est simulé. Activer Stripe, **en mode test seulement** (ADR 0013), se fait en six étapes. Le compte Stripe est à créer et à gérer par l'exploitante.

1. **Clé de test** : dans le tableau de bord Stripe, en mode test, créer une clé restreinte `rk_test_…` (droits en écriture pour les sessions Checkout, les PaymentIntents et les remboursements, rien d'autre) ou utiliser `sk_test_…`. Une clé `live` est refusée par l'application et par l'entrypoint.
2. **Point de terminaison webhook**, en mode test : URL `https://<domaine>/webhook/stripe`, avec les événements `checkout.session.completed`, `checkout.session.expired`, `refund.failed` et `charge.refund.updated`. Noter le secret de signature `whsec_…` affiché pour ce point de terminaison. Il est **différent** de celui de la Stripe CLI (`docs/devops/docker-setup.md`, § 8).
3. **`secrets.env`** (0600), sur le serveur :

   ```bash
   STRIPE_SECRET_KEY=rk_test_...
   STRIPE_WEBHOOK_SECRET=whsec_...
   ```

   Vérifier les droits : `stat -c '%a %n' secrets.env` affiche `600`.
4. **`deploiement.env`** : `PAYMENT_GATEWAY=stripe`.
5. **Redéployer** avec la version déjà en service (son SHA est dans `IMAGE_TAG`) :

   ```bash
   cd /srv/maison-clavier
   scripts/deployer.sh "$(grep '^IMAGE_TAG=' deploiement.env | cut -d= -f2)"
   ```

   Le script refait la sauvegarde et les migrations (sans effet si elles sont déjà jouées), puis relance `php` et `worker`. L'entrypoint refuse le démarrage si les clés ne sont pas de test ou si le secret n'a pas le format `whsec_…` (§ 4.1).
6. **Contrôle** : `docker compose -f compose.prod.yaml ps worker` est en cours, et `messenger:failed:show` ne montre aucun message.

Le worker consomme le transport `async` : les événements Stripe (`ConsumeRemoteEventMessage`) y passent, comme les emails. Un message en échec part dans la file `failed`, purgée à 30 jours (§ 9).

**Retour à la simulation** : remettre `PAYMENT_GATEWAY=fake` dans `deploiement.env` et relancer `scripts/deployer.sh` avec le même SHA. Une commande payée par Stripe reste remboursable par Stripe (la passerelle qui a encaissé est celle qui rembourse).

**Exploitation** :

- Remboursement automatique impossible (commande annulée ou expirée après un paiement encaissé) : journal `critical`. Le rembourser à la main dans le tableau de bord Stripe, en mode test.
- Événement `refund.failed` ou `charge.refund.updated` au statut `failed` : journal `critical`, la commande reste `refunded`. Traitement manuel dans le tableau de bord.
- Remboursement tenté plus de 24 heures après une première tentative restée incertaine : Stripe répond `charge_already_refunded` si le remboursement a été fait, et la commande reste bloquée. Vérifier dans le tableau de bord avant d'agir (non géré par l'application).
- Stripe injoignable : « paiement indisponible » pour la cliente ; la commande reste payable.
- Le bandeau suit la passerelle active : avec `PAYMENT_GATEWAY=stripe`, il affiche `demo.bandeau_stripe` (`templates/base.html.twig`, global Twig `passerelle_stripe`) ; avec `fake`, `demo.bandeau`. Dans les deux cas, il reste exact : aucun argent réel ne circule.
- Mentions de Stripe dans les pages légales (sous-traitant, transferts hors UE) : gabarits `templates/legal/`, avec le global Twig `usage_stripe` (`App\Legal\UsageDeStripe`). Elles restent affichées tant qu'une commande payée par Stripe existe, même après un retour à `fake` (la requête est gardée 300 s en cache : délai maximal de 5 min). La formulation est à relire par l'éditrice avant l'activation.

**Liste de contrôle Stripe** (à cocher avant de dire que le paiement est en mode test) :

- [ ] Clé `rk_test_…` ou `sk_test_…` dans `secrets.env` (0600) ; aucune clé `live` nulle part sur le serveur.
- [ ] Point de terminaison webhook en mode test, quatre événements, secret `whsec_…` dans `secrets.env`.
- [ ] `PAYMENT_GATEWAY=stripe` dans `deploiement.env`, redéploiement réussi, `php` et `worker` en cours.
- [ ] Parcours avec la carte `4242 4242 4242 4242` : commande payée, email de confirmation reçu, paiement visible dans le tableau de bord Stripe (mode test).
- [ ] Carte `4000 0000 0000 0002` : refusée, la commande reste en attente de paiement.
- [ ] Remboursement depuis le back-office : remboursement visible dans Stripe, commande `refunded`.
- [ ] `messenger:failed:show` vide après ces essais.

---

## 7. Déploiement d'une nouvelle version et retour arrière

**Mise à jour** : quand `main` reçoit de nouveaux commits et que le job `image` est vert, relever le SHA et lancer :

```bash
cd /srv/maison-clavier
scripts/deployer.sh <nouveau-sha>
```

**Règle des migrations** : chaque migration doit rester compatible avec la version précédente du code, car l'ancien conteneur tourne encore pendant les migrations. Ajouts d'abord ; suppressions dans un déploiement ultérieur.

**Retour arrière** : le SHA précédent est affiché à la fin du déploiement et conservé dans `deploiement.env.precedent` :

```bash
scripts/deployer.sh <sha-precedent>
```

Les migrations déjà jouées **ne sont pas annulées** (pas de `down()`). Si une migration a abîmé les données, restaurer la sauvegarde `avant-deploiement` (§ 8.3).

Il n'y a pas de page de maintenance : la coupure dure quelques secondes.

---

## 8. Sauvegardes et restauration

### 8.1 Ce qui est sauvegardé

`scripts/sauvegarder.sh` produit, dans `sauvegardes/` (0700) :

- `base-<date>.sql.gz` : dump MariaDB cohérent (`--single-transaction`, routines, triggers, événements) ;
- `uploads-<date>.tar.gz` : images produits (le volume `uploads`).

La table `messenger_messages` (file des emails en attente, qui contient des liens de vérification et de réinitialisation à usage unique) n'est **pas** sauvegardée : seule sa structure l'est, pour que la restauration recrée une table vide. Conséquence acceptée : les emails en attente au moment d'une restauration sont perdus.

Rétention locale : 7 jours. Envoi chiffré par `restic` vers le dépôt S3 (`restic.env`) : 7 quotidiennes et 4 hebdomadaires. Les images de démonstration se régénèrent ; les images ajoutées au back-office, non.

### 8.2 Initialisation et premier essai

```bash
cd /srv/maison-clavier
umask 077
set -a; . ./restic.env; set +a
restic init                               # une seule fois
scripts/sauvegarder.sh                    # dump, archive, envoi restic
restic snapshots --tag maison-clavier
restic check
```

Sans `restic.env`, le script affiche un avertissement et ne garde que la copie locale.

### 8.3 Restaurer

Restaurer **remplace la base actuelle** (une sauvegarde `avant-restauration` est faite d'abord, sauf `--sans-sauvegarde`). Demande une confirmation, sauf `--oui`.

Depuis une sauvegarde locale :

```bash
scripts/restaurer.sh sauvegardes/base-<AAAAMMJJ-HHMMSS>.sql.gz sauvegardes/uploads-<AAAAMMJJ-HHMMSS>.tar.gz
```

Depuis restic (sauvegarde hors serveur) :

```bash
set -a; . ./restic.env; set +a
restic snapshots --tag maison-clavier
restic restore latest --tag maison-clavier --target /tmp/restauration
find /tmp/restauration -name 'base-*.sql.gz' -o -name 'uploads-*.tar.gz'
scripts/restaurer.sh /tmp/restauration/<chemin>/base-<date>.sql.gz /tmp/restauration/<chemin>/uploads-<date>.tar.gz
```

**Un essai de restauration doit être fait au moins une fois avant l'ouverture au public** (§ 11). Le faire d'abord sur la pile d'essai locale (§ 13) plutôt que sur le serveur de production de la démonstration.

---

## 9. Tâches planifiées

Fichier modèle : `scripts/crontab.exemple`. Installation par l'utilisateur de déploiement :

```bash
crontab -e      # coller le contenu du modèle, en vérifiant DOSSIER=/srv/maison-clavier
crontab -l
```

| Heure (Paris) | Tâche | Commande |
|---------------|-------|----------|
| 3 h 00 | Sauvegarde (dump, images, copie locale, envoi restic) | `scripts/sauvegarder.sh` |
| toutes les heures, à la 5ᵉ minute | Remise à niveau du stock des pianos de démonstration | `app:demo:reinitialiser-stock` |
| 4 h 30 | Purge des comptes non confirmés depuis plus de 7 jours | `app:comptes:purger-non-confirmes --jours=7` |
| toutes les heures, à la 10ᵉ minute | Annulation des commandes en attente de paiement depuis plus de 24 heures (email à la cliente, motif « expiration ») | `app:commandes:expirer` |
| toutes les 15 minutes | Expédition des commandes de démonstration payées depuis plus de 15 minutes (email à la cliente) | `app:demo:expedier-commandes` |
| 4 h 45 | Suppression des messages d'email en échec depuis plus de 30 jours (destinataire et corps) | `app:messenger:purger-echecs --jours=30` |

Les sorties vont au journal du système : `journalctl -t maison-clavier-sauvegarde` (et `-stock`, `-purge`, `-expiration`, `-expedition`, `-echecs`).

Le délai d'expiration des commandes est fixé par `COMMANDES_EXPIRATION_HEURES` (24 par défaut, `config/services.yaml`) ; à définir dans `secrets.env` seulement pour un autre délai. Le canal de journal `security` (connexions, verrouillages) sort sur la sortie standard du conteneur `php` (`docker compose -f compose.prod.yaml logs php`), avec les adresses email masquées.

Le stock est remis à niveau **toutes les heures** (décision de l'exploitante après l'audit A8, avec le quota de 3 exemplaires par compte et par 24 heures). Le modèle initial de l'ADR prévoyait une remise nocturne à 4 h : le code et le modèle de crontab font foi.

Vérifications ponctuelles :

```bash
docker compose -f compose.prod.yaml exec php php bin/console app:comptes:purger-non-confirmes --jours=7 --dry-run
docker compose -f compose.prod.yaml exec php php bin/console app:commandes:expirer --dry-run
docker compose -f compose.prod.yaml exec php php bin/console app:demo:expedier-commandes --dry-run
docker compose -f compose.prod.yaml exec php php bin/console app:messenger:purger-echecs --dry-run
docker compose -f compose.prod.yaml exec php php bin/console app:demo:reinitialiser-stock
```

---

## 10. Limites de la démonstration

Le paiement est **simulé** (`PAYMENT_GATEWAY=fake`, valeur par défaut) ou passe par Stripe en **mode test** (§ 6.5), mais décrémente le **stock réel** : sans limite, quelques visiteurs suffisent à vider le catalogue. Les limites suivantes s'appliquent (ADR 0009 § 8, valeurs validées le 2026-12-04) :

| Limite | Valeur | Où | Portée |
|--------|--------|----|--------|
| Validations de commande | 10 par heure et par compte | `commande_validation` (`POST /commande/valider`) | Réponse 429 |
| Actions du paiement simulé | 20 par heure et par compte | `paiement_simule` (succès, échec, abandon) | Réponse 429 |
| Démarrage du paiement Stripe | 20 par heure et par compte | `paiement_demarrage` (bouton « Payer ») | Réponse 429 |
| Retour de Stripe | 10 par minute et par compte | `paiement_retour` (réconciliation de la page de retour) ; au-delà, l'état est affiché sans appel à Stripe | Pas de 429 |
| Webhook Stripe | 120 par minute et par IP | `webhook_stripe` (route `/webhook/stripe`) | Réponse 429 ; Stripe réessaie |
| Quantité par ligne de panier | 2 exemplaires au plus par piano | `CartService::QUANTITE_MAX_PAR_LIGNE` | Plafond au panier |
| Quota d'achat | 3 exemplaires payés par compte sur 24 heures glissantes | `DEMO_QUOTA_EXEMPLAIRES_PAR_JOUR=3`, vérifié à la commande et au paiement | Compte les commandes payées, expédiées et remboursées ; un remboursement ne rend pas le quota. Administrateurs compris |
| Remise à niveau du stock | Toutes les heures (§ 9) | `app:demo:reinitialiser-stock` | Pianos de démonstration seulement |
| Purge des comptes | Comptes non confirmés depuis 7 jours, hors comptes avec commande et hors administrateurs | `app:comptes:purger-non-confirmes` | Données personnelles |
| Expédition et remboursement | Expédition simulée (transporteur fictif, numéro de suivi), expédition automatique des commandes de démonstration (§ 9) ; remboursement simulé, sans mouvement d'argent | `app:demo:expedier-commandes`, `PAYMENT_GATEWAY=fake` | Aucune livraison réelle |
| Commandes non payées | Annulées après 24 heures (§ 9) | `app:commandes:expirer`, `COMMANDES_EXPIRATION_HEURES` | Aucune réservation de stock à libérer |
| Bandeau | « Site de démonstration : aucun paiement réel, aucune livraison. » en haut de chaque page | `DEMO_BANDEAU=1`, fixé par `compose.prod.yaml` | Toutes les pages |
| Non-indexation | `X-Robots-Tag: noindex, nofollow` (nginx et Symfony), balise `meta robots`, `robots.txt` avec `Disallow: /` | nginx et `NonIndexationDemoSubscriber` | Toutes les réponses |

Les pianos sont des pianos de démonstration : les comptes et les commandes ne sont jamais créés par l'installation (`app:demo:installer` ne crée aucun compte).

---

## 11. Liste de contrôle avant ouverture

Toutes les cases doivent être cochées avant de communiquer l'adresse. Les commandes sont à lancer sur le serveur, dans `/srv/maison-clavier`, avec `COMPOSE_ENV_FILES` défini (§ 6.3).

**Application (H2 de l'audit de l'étape 12)**

- [ ] `APP_ENV=prod` et debug désactivé : `docker compose -f compose.prod.yaml exec php php bin/console about` affiche `Environment prod` et `Debug false`.
- [ ] Aucun paquet de développement ni pcov dans l'image : `docker compose -f compose.prod.yaml exec php sh -c 'php -m | grep -ci pcov'` renvoie `0`.
- [ ] `APP_SECRET` propre à ce serveur (généré ici, 64 caractères) ; `secrets.env` et `secrets-db.env` en 0600 : `stat -c '%a %n' secrets.env secrets-db.env restic.env`.
- [ ] Aucune valeur de développement : le démarrage n'a pas été refusé (`docker compose -f compose.prod.yaml ps` : `php` et `worker` en cours).
- [ ] Aucune fixture ni compte de démonstration à mots de passe connus : aucun compte `@example.com` (`SELECT COUNT(*)` ci-dessous doit renvoyer `0`) :

```bash
docker compose -f compose.prod.yaml exec database sh -c 'MYSQL_PWD="$MARIADB_ROOT_PASSWORD" mariadb -uroot "$MARIADB_DATABASE" -e "SELECT COUNT(*) FROM app_user WHERE email LIKE \"%@example.com\""'
```

- [ ] Un administrateur créé par `app:admin:creer --aleatoire` et connecté avec succès.

**Paiement (à cocher seulement si Stripe est activé, § 6.5)**

- [ ] `PAYMENT_GATEWAY` vaut la valeur voulue dans `deploiement.env` (`grep '^PAYMENT_GATEWAY=' deploiement.env`) ; si c'est `stripe`, la liste de contrôle du § 6.5 est cochée.
- [ ] Clés de test seulement : le démarrage n'a pas été refusé et aucune clé `live` n'apparaît dans `secrets.env`.

**Réseau et exposition**

- [ ] Seuls 80 et 443 sont publiés : `docker compose -f compose.prod.yaml ps` n'affiche de ports que pour `nginx`. `sudo ss -tlnp` depuis le serveur ne montre que 22, 80 et 443 à l'extérieur.
- [ ] Un balayage depuis l'extérieur (sonde en ligne de ports) ne trouve que 22, 80 et 443 (la base et php ne répondent pas).
- [ ] Pare-feu actif : `sudo ufw status` (22, 80, 443 seulement).
- [ ] Hôte inconnu coupé : `curl -sk --resolve autre.exemple:443:<IP-du-serveur> https://autre.exemple/` ne renvoie rien.

**Sécurité HTTP**

- [ ] Test de fumée réussi : `scripts/test-fumee.sh https://<domaine>` (HTTP vers HTTPS en 301, en-têtes, CSP, pages sensibles absentes, rapports CSP limités).
- [ ] CSP bloquante : `curl -sI https://<domaine>/ | grep -i content-security-policy` renvoie une politique avec `nonce-` ; aucune erreur de CSP dans la console du navigateur sur les pages du catalogue, du panier et du paiement.
- [ ] HSTS présent (`max-age=300` puis un an après 1 à 2 semaines, jamais `preload`).
- [ ] `Permissions-Policy`, `Cross-Origin-Opener-Policy` et `X-Robots-Tag` présents sur la page d'accueil.
- [ ] Outils de développement et fichiers sensibles absents : `/_profiler`, `/_wdt/abc`, `/.env`, `/composer.json`… renvoient 404 (liste complète dans `scripts/test-fumee.sh`).
- [ ] Journaux sans jeton : après un « mot de passe oublié » de test, `docker compose -f compose.prod.yaml logs nginx` ne montre pas le jeton (segment remplacé par `***`).

**Données et emails**

- [ ] Fournisseur SMTP réel configuré, enregistrements SPF, DKIM et DMARC publiés et vérifiés.
- [ ] Emails reçus à l'essai : inscription (confirmation), « mot de passe oublié », confirmation de commande (le worker les envoie : `docker compose -f compose.prod.yaml ps worker` en cours, `messenger:failed:show` vide).
- [ ] Mentions légales et information sur les données personnelles publiées (§ 12).
- [ ] Sauvegarde hors serveur active (`restic snapshots --tag maison-clavier` affiche au moins un instantané) et **essai de restauration réussi** (§ 8.3).
- [ ] Crontab installée (`crontab -l` montre les six tâches du § 9) ; `journalctl -t maison-clavier-sauvegarde` montre une exécution.
- [ ] Sonde externe de disponibilité configurée sur `https://<domaine>/`, avec alerte d'expiration du certificat.
- [ ] `df -h` : espace disque suffisant ; `unattended-upgrades` actif.

---

## 12. Éléments à fournir avant l'ouverture

| Élément | Statut |
|---------|--------|
| **Mentions légales** (`/mentions-legales`) et **données personnelles** (`/donnees-personnelles`) | Pages créées (éditrice Laetitia Braun, contact `laetitia.pianiste@gmail.com`, paramètres `app.editrice.*` de `config/services.yaml`). **À faire avant l'ouverture : renseigner `HEBERGEUR_NOM` et `HEBERGEUR_ADRESSE` dans `deploiement.env` (§ 4.4), puis compléter la page données personnelles avec le fournisseur SMTP et le prestataire de sauvegarde réels** |
| Information sur les données personnelles (emails collectés, durée de conservation, purge à 7 jours) | Page créée (voir ci-dessus) ; à tenir à jour si les durées ou les prestataires changent |
| Fournisseur SMTP (offre gratuite UE, par ex. Brevo ou Scaleway) | À choisir et souscrire par l'exploitante |
| Domaine et enregistrements DNS (A, éventuellement AAAA, SPF, DKIM, DMARC) | À obtenir |
| Adresse de contact Let's Encrypt (§ 5.1) | À fournir |
| Espace S3 et clés pour `restic` | À créer |
| VPS (2 vCPU, 2 à 4 Go) | À commander |

---

## 13. Essai local de la pile de production

Essai sans VPS ni domaine : même image, même `compose.prod.yaml` (surcharge `compose.prod-local.yaml`), projet Compose `maison-clavier-prod-local`, donc sans toucher à la stack de dev ni à ses volumes.

```bash
# Construction des deux images locales (depuis la racine du dépôt)
docker build --target prod       -t maison-clavier:php-local   .
docker build --target nginx-prod -t maison-clavier:nginx-local .

scripts/prod-local.sh preparer   # certificat auto-signé (30 jours), secrets aléatoires, deploiement.env dans var/prod-local/
scripts/prod-local.sh demarrer   # docker compose up -d --wait
scripts/prod-local.sh fumee      # test de fumée (certificat accepté, HSTS non exigé)
scripts/prod-local.sh statut
scripts/prod-local.sh arreter    # SUPPRIME les conteneurs et les volumes de l'essai (jamais ceux du dev)
```

| Accès | Adresse |
|-------|---------|
| Site (HTTPS, certificat auto-signé) | `https://maison-clavier.localhost:8443` |
| Site (HTTP, redirection 301 attendue) | `http://maison-clavier.localhost:8088` |
| Mailpit (tous les emails de l'essai) | `http://127.0.0.1:8026` |

Si `maison-clavier.localhost` ne se résout pas sur le poste, ajouter `127.0.0.1 maison-clavier.localhost` dans `/etc/hosts`. L'essai utilise `PROD_LOCAL=1` (seul cas où `localhost` et Mailpit sont acceptés, § 4.1) : ne jamais reprendre ces valeurs sur le serveur.

---

## 14. Exploitation courante

- **Mise à jour des images** : Dependabot ouvre une pull request quand un digest change (Debian, Alpine, MariaDB, Mailpit). Après fusion sur `main`, le job `image` reconstruit les images ; puis `scripts/deployer.sh <sha>`. Au moins une reconstruction par mois, même sans changement.
- **Mise à jour du système** : `unattended-upgrades` (correctifs de sécurité). Redémarrer le serveur si le noyau change (`sudo reboot`) ; les conteneurs `restart: unless-stopped` repartent seuls. Vérifier ensuite `docker compose -f compose.prod.yaml ps`.
- **Surveillance** : sonde externe sur `https://<domaine>/` ; une fois par semaine : `df -h`, `docker compose -f compose.prod.yaml ps`, `messenger:failed:show`.
- **Journaux** : `docker compose -f compose.prod.yaml logs --tail=100 nginx php worker` (rotation automatique). Les jetons sont masqués (§ 11).
- **Emails en échec** : `docker compose -f compose.prod.yaml exec php php bin/console messenger:failed:show`, puis après correction `messenger:failed:retry <id>` ; abandon définitif : `messenger:failed:remove <id>` (supprime le message, donc le lien de réinitialisation qu'il contenait).
- **Paiements Stripe (si activés, § 6.5)** : les journaux `critical` concernant un remboursement sont à traiter le jour même dans le tableau de bord Stripe (mode test) ; après un changement de `PAYMENT_GATEWAY`, redéployer avec `scripts/deployer.sh`.
- **Arrêt propre** : `docker compose -f compose.prod.yaml stop` (conteneurs conservés). Ne jamais lancer `down -v` sur le serveur : cela supprime `database_data`.

---

## 15. Dépannage

| Symptôme | Cause probable | Action |
|----------|----------------|--------|
| **502 Bad Gateway** après un redémarrage de `php` | nginx garde l'ancienne adresse de `php:9000` | `docker compose -f compose.prod.yaml restart nginx` |
| `nginx` ne démarre pas, certificat introuvable | `live/<domaine>` absent (Docker a créé un dossier vide) | Vérifier `/etc/letsencrypt/live/<domaine>/fullchain.pem` (§ 5.1), supprimer le dossier vide créé à tort, relancer |
| `php` ou `worker` refusent de démarrer | Garde-fou de l'entrypoint (§ 4.1) | `docker compose -f compose.prod.yaml logs php` : corriger `secrets.env`, puis `docker compose -f compose.prod.yaml up -d --wait php worker` |
| `worker` redémarre en boucle | Table `messenger_messages` absente (migrations non jouées), ou base injoignable | Lancer les migrations : `docker compose -f compose.prod.yaml run --rm --no-deps php php bin/console doctrine:migrations:migrate -n` ; sinon voir les journaux du `worker` |
| « Read-only file system » dans les journaux | Écriture hors des volumes et tmpfs (système de fichiers en lecture seule) | Identifier le chemin ; ajouter un tmpfs ciblé dans `compose.prod.yaml` (service `php` et ancre `x-php`, donc aussi `worker`), puis recréer les conteneurs |
| « is not writable » sur une miniature ou une image | Droits du volume ou du dossier | Le conteneur `php` écrit en tant qu'`app` (UID 1000) ; vérifier le propriétaire de `public/uploads` et `public/media/cache` dans le conteneur |
| Les images téléchargées sont en 0666 | Masque de création absent | Le point d'entrée pose `umask 0022` : vérifier qu'il n'a pas été contourné |
| Le déploiement s'arrête après les migrations | Test de fumée ou contrôle `about` en échec | Le message indique l'étape ; retour arrière possible (§ 7) |
| Toutes les adresses IP apparaissent comme la même (limiteurs qui se bloquent entre eux) | Client IPv6 passant par la passerelle Docker | Voir § 16 (IPv6) |
| `docker pull` échoue sur le serveur | Paquet GHCR encore privé | Rendre le paquet public (§ 6.1) |
| `php` ou `worker` refusent de démarrer avec `PAYMENT_GATEWAY=stripe` | Clé Stripe absente, non test, ou secret `whsec_` manquant dans `secrets.env` | Corriger `secrets.env` (§ 6.5), puis `up -d --wait php worker` |
| Les pages du site donnent 400 | Hôte absent de `SYMFONY_TRUSTED_HOSTS` | Corriger `secrets.env` (domaine échappé), puis `up -d --wait php worker` |

Après toute modification de `secrets.env`, recréer les conteneurs qui le lisent : `docker compose -f compose.prod.yaml up -d --wait php worker` (un simple `restart` ne relit pas `env_file`).

---

## 16. Risques acceptés et reportés

Reprise de l'audit de la stack de production (étape A8 du plan, ADR 0009). Chaque point est accepté ou reporté par l'exploitante ; le rapport d'audit détaille les pistes.

| Réf. | Risque | Décision |
|------|--------|----------|
| B3 | Le port FastCGI 9000 de `php` est joignable depuis tout conteneur du réseau `web` (`nginx`, `worker`). Aucun port n'est publié, donc non joignable depuis Internet | Accepté : les seuls conteneurs du réseau sont ceux de la pile |
| B13 | Un répertoire de cache de production reste inscriptible à l'exécution | Accepté, à reprendre dans le rapport A8 |
| — | `read_only` peu éprouvé sous charge réelle | À surveiller au premier mois ; tmpfs ciblés si besoin (§ 15) |
| — | IPv6 : si le VPS a une adresse IPv6 et que Docker n'a pas IPv6 activé, les clients IPv6 passent par la passerelle Docker et partagent un seul compteur de limiteurs | Ne pas publier d'`AAAA` tant que ce point n'est pas réglé ; ou activer IPv6 sur le réseau `web`. Vérifier l'IP journalisée pour un client IPv4 et un client IPv6 |
| — | Démonstration publique : paiement simulé actif, stock réel décrémenté | Limites du § 10 (décision de l'exploitante) |
| — | Stripe en mode test : un remboursement automatique ou un remboursement d'échec (`critical`) est fait à la main dans le tableau de bord (ADR 0013, amendements 22 et 23) | Accepté ; traitement manuel (§ 6.5) |
| — | Remboursement tenté après 24 heures, sur une première tentative incertaine : Stripe refuse (`charge_already_refunded`), commande bloquée (ADR 0013, amendement 21) | Accepté ; vérification manuelle dans le tableau de bord |
| — | Mention de Stripe (sous-traitant, transferts hors UE) dans les pages légales : en place, affichée tant qu'une commande Stripe existe (délai maximal 5 min après un retour à `fake`) | Formulation à relire par l'éditrice avant l'activation (§ 6.5) |
| — | Remise en stock au remboursement sans borne haute (théorique) | Sans conséquence pratique pour une démo |
| — | Sauvegardes locales perdues avec le serveur si restic n'est pas configuré | À éviter : `restic.env` requis avant l'ouverture (§ 11) |
| B2 (étape 16) | Un échec de mise en file d'un email est journalisé sans annuler la transition : commande validée sans email | Accepté (ADR 0012 § 4) |
| B4 (étape 16) | Collision d'un numéro de suivi (60 bits) : l'expédition échoue proprement sur l'index unique, l'administratrice recommence | Accepté |
| — | Un nouvel essai après échec SMTP peut renvoyer un email déjà accepté par le serveur | Accepté (ADR 0012 § 4) |
| — | Emails en attente perdus lors d'une restauration (`messenger_messages` non sauvegardée) | Accepté (§ 8.1) |
| — | Appartenance au groupe `docker` équivalente à `root` sur le serveur | Connu : réserver le compte de déploiement à l'exploitante |
