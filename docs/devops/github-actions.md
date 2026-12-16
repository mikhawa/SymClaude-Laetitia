# GitHub Actions (CI de préproduction)

Fichier : `.github/workflows/ci.yml`. La CI joue le rôle d'environnement de préproduction : lint, analyse statique, audits, migrations sur base éphémère et tests. Elle n'utilise **aucun secret** (toutes les valeurs sont des valeurs de test non sensibles) et le jeton du workflow est en lecture seule (`permissions: contents: read`).

## Déclenchement

- `push` sur toutes les branches ;
- `pull_request` vers `main` ;
- `workflow_dispatch` (bouton « Run workflow » de l'onglet Actions).

Un nouveau push sur la même référence annule l'exécution en cours (`concurrency`), **sauf sur `main`** (`cancel-in-progress: ${{ github.ref != 'refs/heads/main' }}`) : une exécution de la branche principale n'est jamais annulée. Délai maximal : 25 minutes (`timeout-minutes`).

## Ce que fait le job `ci`

| Ordre | Étape | Commande |
|---|---|---|
| 1 | PHP 8.5 + extensions (intl, pdo_mysql, zip, gd, opcache, pcov) | `shivammathur/setup-php` |
| 2 | Validation Composer, audit, installation | `composer validate --strict`, `composer audit --locked`, `composer install` |
| 3 | Lints | `lint:container`, `lint:twig templates/`, `lint:yaml config/ translations/`, `lint:translations`, puis `debug:translation en` et `debug:translation ja --only-missing` pour les domaines `messages` et `emails` (échec si une clé manque) |
| 4 | Analyse statique | `cache:warmup --env=dev` puis `composer phpstan` |
| 5 | Style | `composer cs` (simple vérification, rien n'est modifié) |
| 6 | Valider les fichiers Compose | `docker compose config -q` et `docker compose --profile stripe config -q` (dev) ; `compose.prod.yaml` avec `PAYMENT_GATEWAY` à `fake`, puis à `stripe`, sur des copies des modèles `secrets.env.exemple` et `secrets-db.env.exemple` placées dans l'espace du runner (aucun secret) ; `deploiement/dokploy/compose.yaml` (préproduction Dokploy, dossier du projet `deploiement/dokploy/`) avec les mêmes deux valeurs de `PAYMENT_GATEWAY`, les variables obligatoires étant fournies par l'environnement du job (valeurs factices) ; puis `sh scripts/tester-entrypoint-prod.sh` (cas acceptés et refusés du garde-fou de `docker/php/entrypoint-prod.sh` sur `MAILER_DSN` et `MAILER_CAPTURE`) |
| 7 | Audit des paquets JavaScript | `importmap:audit --format=json`, avec jeton et nouvelles tentatives (voir ci-dessous) |
| 8 | Migrations sur base vierge | `doctrine:database:create`, `doctrine:migrations:migrate -n`, `doctrine:schema:validate` (env `test`) |
| 9 | Tests avec couverture | `bin/phpunit --coverage-text --coverage-clover var/coverage/clover.xml` |

**Tests JavaScript non lancés par la CI.** `tests/Js/lancer.sh` (modules purs de la mesure d'audience : `nettoyage`, `consentement`, `matomo`, `demarrage`, contrôle de syntaxe puis `tests/Js/mesure.test.mjs` sous Node 22, dans un conteneur `node:22-alpine` jetable) n'est appelé par aucune étape de `ci.yml`. Il se lance à la main, Docker requis : `sh tests/Js/lancer.sh`, depuis la racine du dépôt. Pas de Node dans le conteneur `php`.

Les étapes bon marché passent d'abord pour échouer vite.

Durée attendue : environ 10 à 15 minutes (la suite PHPUnit seule dure de 4 à 6 minutes en local). À confirmer au premier passage.

## Choix techniques

- **`setup-php` plutôt que l'image du `Dockerfile`** : mêmes extensions, démarrage plus rapide, pas de construction d'image à chaque exécution. PHP et le Dockerfile doivent rester alignés (8.5, mêmes extensions) : à vérifier si l'un des deux change.
- **MariaDB 11.4** en service avec `healthcheck`. `DATABASE_URL` pointe vers la base `app` ; en env `test`, Doctrine ajoute `_test` : les tests utilisent `app_test`. La CI se connecte avec le compte `root` du service éphémère (détruit à la fin du job), ce qui évite de rejouer `docker/mariadb/init/01-test-database.sh` (les scripts d'init ne sont pas montables dans un service avant le checkout). Foundry (`ResetDatabase`) peut ainsi supprimer et recréer `app_test`, par les migrations.
- **`MAILER_DSN=null://null`** : aucun serveur Mailpit en CI ; les assertions d'emails des tests passent par les événements du mailer.
- **`PAYMENT_GATEWAY=fake`** (routes de paiement simulé actives) ; `APP_SECRET` de test défini dans le workflow.
- **`defaults.run.shell: bash`** : GitHub lance alors `bash --noprofile --norc -eo pipefail {0}`. Le bash par défaut (`-e` sans `pipefail`) laissait `php bin/phpunit … | tee …` réussir même si PHPUnit échouait. Vérification locale : `bash --noprofile --norc -eo pipefail -c 'false | tee /dev/null'; echo $?` renvoie `1` (sans `pipefail`, `0`). Toutes les étapes `run:` sont compatibles (aucune ne dépend d'un code de retour ignoré).
- **`composer audit --locked` avant `composer install`** : aucune dépendance vulnérable n'est téléchargée ni ne voit ses scripts exécutés ; l'audit seul lit `composer.lock`. L'ancien `composer audit` placé après l'installation faisait doublon et a été supprimé. `importmap:audit` reste après l'installation (il a besoin de la console Symfony).
- **`runs-on: ubuntu-24.04`** (et non `ubuntu-latest`) : image du runner figée, pas de changement de système à notre insu. `tools: composer:v2` : suit la dernière 2.x ; `composer.lock` fixe les dépendances, la version de Composer n'influe pas sur le résultat, et épingler une version précise sans pouvoir la vérifier côté GitHub n'apporterait rien.
- **Image MariaDB épinglée par digest** : `mariadb:11.4@sha256:221c31c8…a476` (relevé le 2026-12-04). Mise à jour : `docker pull mariadb:11.4` puis `docker inspect --format '{{index .RepoDigests 0}}' mariadb:11.4`, et remplacer le digest dans `ci.yml` (et le commentaire daté).
- **Valeurs jetables** : les valeurs de la CI (mot de passe root du service MariaDB, `APP_SECRET` de test) sont jetables : ne jamais les reprendre en préproduction ou en production.
- Extension `pcov` : fournie par `coverage: pcov` (plus répétée dans `extensions:`).
- Limiteurs de débit : cache sur disque, vidé par les tests, rien à configurer.

## Audit des paquets de l'importmap

`importmap:audit` interroge `https://api.github.com/advisories`. Sans jeton, l'API limite à **60 requêtes par heure et par adresse IP** ; les runners GitHub partagent leurs adresses, d'où des échecs intermittents (403 ou 429) sans rapport avec le code. Un échec ponctuel de ce type a été constaté le 2026-12-07 (push `88bd7a3`).

Pour éviter cela, l'étape ne fait pas de réglage global :

- le jeton du workflow (`github.token`, permissions `contents: read`) est passé en variable `GITHUB_TOKEN` **à cette seule étape** ;
- le décorateur `App\HttpClient\JetonApiGithubHttpClient` (sur le client HTTP d'AssetMapper) ajoute `Authorization: Bearer` **uniquement** aux requêtes vers `https://api.github.com/` ;
- hors CI (dev, test, production), la variable n'existe pas : le client est inchangé et aucun jeton n'est envoyé.

Le script de l'étape fait jusqu'à **3 essais espacés de 30 secondes** si l'API ne répond pas. Une sortie JSON valide (clé `summary`) est le verdict de l'audit : une vulnérabilité trouvée fait **échouer immédiatement**, sans nouvel essai.

Si l'étape échoue avec « indisponible » après 3 essais, relancer l'exécution (voir « Relancer »). Si elle échoue sur une vulnérabilité, mettre à jour le paquet concerné ; ne pas désactiver l'étape.

## Jobs d'image (ADR 0009)

- **`image-pr`** (pull request seulement) : construit les cibles `prod` et `nginx-prod` du `Dockerfile` **sans rien publier** (`push: false`, `load: true`), puis contrôle l'image php : pas de pcov, pas de `bin/phpunit` ni de paquets de dev, code non inscriptible par l'utilisateur d'exécution, `bin/console about` en `prod` avec debug désactivé, et refus de démarrer sans secrets ou avec le mot de passe de base de dev (garde-fou de `docker/php/entrypoint-prod.sh`).
- **`image`** (push sur `main`, après `ci`) : construit et publie `php-<sha>` et `nginx-<sha>` sur GHCR, avec attestation de provenance (vérifiable sur le serveur : `DEPLOYER_VERIFIER_ATTESTATION=1 scripts/deployer.sh <sha>`).
  - Un seul paquet GHCR (`ghcr.io/<propriétaire>/<dépôt>`, en minuscules) porte les deux étiquettes. Le serveur déploie par digest (`scripts/deployer.sh`).
  - Droits d'écriture (`packages: write`, `attestations: write`, `id-token: write`) accordés **à ce job seulement**, et seulement sur `main`.
  - Le paquet doit être **public** pour que le serveur le télécharge sans jeton (paramètres du paquet sur GitHub, voir [vps-preprod.md](vps-preprod.md) § 6.1) : c'est aussi ce que fait Dokploy, qui télécharge sans jeton (variante B, [dokploy-preprod.md](dokploy-preprod.md)). Aucun secret de production n'entre dans GitHub.
  - Les actions de `docker/*` et `actions/attest-build-provenance` sont épinglées par SHA comme les autres (tableau ci-dessous, à mettre à jour avec Dependabot).
- Déploiement : aucune étape de la CI ne se connecte au serveur (ADR 0009 § 4) ; le déploiement est lancé à la main par l'exploitante.
- Les cibles `prod` et `nginx-prod` servent aux deux variantes : `scripts/deployer.sh` (VPS) et Dokploy (`deploiement/dokploy/compose.yaml`, qui choisit `IMAGE_TAG`). Dokploy ne reconstruit rien : il télécharge les images publiées par le job `image`.
- **BuildKit épinglé** : `setup-buildx` reçoit `driver-opts: image=moby/buildkit:v0.35.1@sha256:…` (sinon il utilise `latest`). Mise à jour : `docker buildx imagetools inspect moby/buildkit:<version>` puis remplacer la version et le digest dans les deux jobs.

## Lire la couverture

- Résumé : onglet de l'exécution, section « Summary », bloc « Couverture de code (pcov) ».
- Rapport complet : artefact `couverture-clover` (`clover.xml` et `coverage.txt`), conservé 7 jours.
- Le seuil n'est pas bloquant : la couverture est informative.
- Le résumé et l'artefact s'exécutent avec `if: ${{ !cancelled() }}` (même après un échec de test). Le résumé n'affiche le rapport que si `var/coverage/clover.xml` existe et si `coverage.txt` contient « Code Coverage Report » ; sinon il indique que le rapport est absent.

## Relancer

- Interface : exécution → « Re-run all jobs » ; ou onglet Actions → CI → « Run workflow ».
- Sans nouveau commit : un push vide (`git commit --allow-empty`) relance aussi la CI.

## Si une étape échoue

- **PHPStan** : reproduire avec `docker compose exec php php bin/console cache:warmup --env=dev && docker compose exec php composer phpstan`. Corriger le typage ; ne pas abaisser le niveau ni alimenter une baseline sans décision.
- **PHP-CS-Fixer** : `docker compose exec php composer cs-fix`, relire le diff, committer.
- **Audit** : `composer audit --locked` signale une faille de dépendance (mettre à jour le paquet) ; `importmap:audit` de même pour les paquets JS.
- **Migrations** : reproduire sur une base jetable (`doctrine:database:create`, `migrate`, `schema:validate`) ; un écart au `schema:validate` signifie qu'une migration manque.
- **Tests** : la sortie PHPUnit est dans le journal de l'étape.

## Mettre à jour les actions épinglées

Le workflow utilise quatre actions, **épinglées par SHA de commit** (relevé le 2026-12-04 avec `git ls-remote`) :

| Action | Version | SHA du commit |
|--------|---------|---------------|
| `actions/checkout` | v7.0.1 | `3d3c42e5aac5ba805825da76410c181273ba90b1` |
| `shivammathur/setup-php` | 2.40.0 | `eb7c497e18156a6bbabfef1d3a82760b9eda3962` |
| `actions/cache` | v6.1.0 | `55cc8345863c7cc4c66a329aec7e433d2d1c52a9` |
| `actions/upload-artifact` | v7.0.2 | `cf430e030ddbb5b0abf93d22962f4752f3646cd9` |

Pour mettre à jour une action :

1. Trouver la nouvelle version et le SHA **du commit** (pas celui de l'objet étiquette, différent pour une étiquette annotée) : `git ls-remote --tags https://github.com/<propriétaire>/<action>.git 'refs/tags/<version>' 'refs/tags/<version>^{}'` — si deux lignes s'affichent, prendre celle qui finit par `^{}`.
2. Remplacer la référence dans `ci.yml` par `@<sha> # <version>` et lire les notes de version (changements incompatibles d'une version majeure à l'autre).
3. En pratique, c'est Dependabot qui propose ces mises à jour (voir ci-dessous) ; vérifier que le SHA proposé correspond bien à la version annoncée.

## Dependabot

Fichier : `.github/dependabot.yml`, exécution hebdomadaire, messages de commit préfixés en français.

- `github-actions` (répertoire `/`) : toutes les actions regroupées dans une seule pull request (`chore(ci)`).
- `composer` (`chore(deps)`) : groupes `symfony` (`symfony/*`) et `outils-dev` (`phpstan/*`, `friendsofphp/*`, `zenstruck/*`, `doctrine/doctrine-fixtures-bundle`, `phpunit/*`). Les **montées majeures de `symfony/*` sont ignorées** (`extra.symfony.require: 7.4.*`, LTS).
- **Symfony 7.4 LTS et garde-fou de CI** : le projet reste sur la branche 7.4 (`extra.symfony.require: 7.4.*`), mais Dependabot lance Composer **sans Flex**, le greffon qui applique cette contrainte aux paquets non requis directement. La PR #30 (2026-12) avait ainsi fait passer des composants transitifs en 8.x (`cache`, `config`, `dependency-injection`, `http-foundation`, `routing`, etc.) à côté de `framework-bundle` 7.4. Quatre protections : (0) la section `conflict` de `composer.json` interdit `>=8.0` pour **chaque** paquet `symfony/*` du périmètre (57 entrées le 2026-12-13, plus `symfony/symfony`) : Composer applique `conflict` même sans Flex, donc Dependabot ne peut plus résoudre de composant 8.x (preuve : `composer update "symfony/*" --with-dependencies --no-plugins --dry-run` propose du 8.x avec l'ancien `composer.json`, uniquement du 7.4.x avec le nouveau ; le joker `symfony/*` n'est pas admis comme clé de `conflict`, d'où la liste explicite, générée depuis le lock) ; (1) les montées majeures de `symfony/*` sont ignorées dans `dependabot.yml` ; (2) l'étape de CI « Vérifier que Symfony reste en 7.4 LTS » lance `php scripts/verifier-symfony-lts.php`, qui échoue si un paquet `symfony/*` du `composer.lock` n'est pas en `7.4.*` **ou n'a pas son entrée `conflict` `>=8.0`** (un nouveau composant transitif doit donc être ajouté à `conflict`, avec la même liste d'exceptions) ; les paquets à numérotation propre sont exemptés dans le script (liste commentée : `*-contracts`, `polyfill-*`, `ux-*`, `flex`, `maker-bundle`, `monolog-bundle`, `stimulus-bundle`, `webpack-encore-bundle`) ; (3) si le garde-fou échoue, réaligner **localement, Flex actif** : `docker compose exec php composer update <paquets listés par le script> --with-dependencies`, puis relancer le script, `composer audit --locked` et la suite de tests, et committer `composer.lock`. Pour passer un jour à Symfony 8 LTS : changer `extra.symfony.require`, les contraintes `7.4.*` de `composer.json`, **retirer les entrées `conflict` `>=8.0` (sauf `symfony/symfony`)**, `BRANCHE_ATTENDUE` du script et la règle `ignore`, à la main.
- `cooldown.default-days: 3` : une version n'est proposée qu'après trois jours de publication (syntaxe prise en charge par Dependabot ; à retirer si la validation du fichier la refuse).
- Libellés `dépendances`, `github-actions`, `php`, `docker` : à créer dans le dépôt s'ils n'existent pas (Issues > Labels).
- `docker` (répertoire `/`) : met à jour les images épinglées par digest du `Dockerfile` (`php:8.5-fpm`, `composer:2`, `nginx:1.30-alpine`) et de `compose.yaml` ; Dependabot propose le tag **et** le digest. Préfixe `chore(docker)`.
- **Versions de nginx, de MariaDB et de PHP** (écosystèmes `docker` et `docker-compose`) : les montées mineures et majeures sont **ignorées**. nginx reste sur la branche **stable** (numéro pair, ADR 0009 : 1.30 ; les numéros impairs, comme 1.31, sont la branche mainline) et MariaDB sur la **11.4 LTS**. Dependabot propose toujours les nouveaux digests du même tag (correctifs). Le passage à la stable suivante de nginx (en général au printemps) ou à la LTS suivante de MariaDB se fait **à la main** : modifier le tag et le digest, pour nginx dans le `Dockerfile` (image `nginx-prod`) et `compose.yaml`, pour MariaDB dans `compose.yaml`, `compose.prod.yaml` et `ci.yml`, puis mettre à jour `docs/devops/docker-setup.md`. PR fermées pour cette raison le 2026-12-12 : #9 et #11 (nginx 1.31), #12 (MariaDB 13.1). **PHP** reste sur la **8.5** (montées mineures et majeures de l'image `php` ignorées dans le `Dockerfile`) : la 8.6 a été essayée le 2026-12-13 (PR #10) puis écartée, car l'image `php:8.6-fpm` n'a pas `pecl` (pcov, nécessaire à la couverture en dev, ne s'installe pas) et est en ZTS. Le passage à une autre version de PHP se fait **à la main**, en alignant trois endroits : le `Dockerfile` (tag et digest), la CI (`setup-php` dans `ci.yml`) et `composer.json` (`php`), à faire quand pcov et `setup-php` le permettront.
- `docker-compose` (répertoire `/`) : lit les fichiers Compose de la racine. La Stripe CLI (`stripe/stripe-cli`, profil `stripe`, `docs/devops/docker-setup.md` § 8) ne reçoit que les correctifs et les digests : ses montées mineures et majeures sont ignorées, à faire à la main (ADR 0013). Dependabot reconnaît les noms `compose.yaml` et `compose.yml` ; pour `compose.prod.yaml` et `compose.prod-local.yaml`, la prise en charge n'est pas garantie : vérifier, dans l'onglet *Insights > Dependency graph > Dependabot* (ou la liste des mises à jour), que les images de ces fichiers sont bien suivies. À défaut, relever les digests à la main (voir ci-dessous).
- Images de `ci.yml` non suivies par Dependabot : le service `database` (`mariadb:11.4@sha256:…`) et l'image BuildKit (`driver-opts` de `setup-buildx-action`, `moby/buildkit:v0.35.1@sha256:…`). À relever à la main, puis à reporter dans `ci.yml` : `docker buildx imagetools inspect <image:tag>` ; un commentaire daté indique le relevé.

## Points ouverts

- **Intégrité des assets d'importmap** : **résolu** par ADR 0009 § 3. `assets/vendor/` est versionné (le contenu exact des paquets JavaScript est figé dans git) et la construction ne télécharge plus rien. `importmap:audit` reste exécuté en CI pour les failles connues.
- **Épinglage des images** : **fait** pour le `Dockerfile`, `compose.yaml` et `compose.prod.yaml` (digests). Mailpit est épinglé en `v1.34.1` ; l'étiquette `latest` n'est plus utilisée nulle part.
- **Tests JavaScript de la mesure d'audience** : absents de `ci.yml` (voir « Ce que fait le job `ci` »). À ajouter comme étape du job `ci` (`sh tests/Js/lancer.sh`) : décision à prendre, la CI n'est pas modifiée par la documentation.
- **Réglages GitHub** : le ruleset de `main` (statut requis « Qualité, migrations et tests ») reste à activer après le premier passage vert ; voir la section suivante.

## Réglages GitHub à faire (par l'utilisatrice)

Ces réglages se font dans l'interface GitHub (aucun n'est appliqué par le dépôt).

1. **Ruleset pour `main`** (Settings > Rules > Rulesets) : **à activer après le premier passage vert** de la CI, sinon le statut requis n'existe pas encore et bloque tout.
   - pull request obligatoire, 0 approbation requise ;
   - statut requis : **`Qualité, migrations et tests`** (nom exact du job dans `ci.yml`) ;
   - branche à jour avant fusion ;
   - interdire le force-push et la suppression de la branche.
2. **Settings > Actions > General** :
   - Workflow permissions : « Read repository contents and packages permissions » ;
   - ne pas autoriser GitHub Actions à créer ni approuver des pull requests ;
   - approbation requise pour les workflows de contributeurs externes (forks) ;
   - actions autorisées limitées à `actions/*` et `shivammathur/setup-php@*` ;
   - activer l'exigence d'épinglage par SHA de commit si l'option est proposée.
3. **Settings > Security** (Advanced Security) : secret scanning et push protection ; alertes Dependabot (et mises à jour de sécurité) ; signalement privé des vulnérabilités (Private vulnerability reporting).
