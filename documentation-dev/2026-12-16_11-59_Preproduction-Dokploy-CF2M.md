# Préproduction sur le Dokploy du CF2M (laetitia.cf2m.tech)

- **Date** : 2026-12-16 11:59
- **Branche** : preprod
- **Complétée** : 2026-12-16 12:24 (pages légales adaptées à la variante Dokploy, guide complété)

## Agents intervenus

| Agent | Niveau | Rôle / résultat |
|-------|--------|-----------------|
| session principale | opus (Claude Opus 5.5) | Lecture de la préproduction VPS ; lecture de la documentation de Dokploy (agent `web-fetch`) ; choix de l'utilisatrice recueillis (HTTPS par Traefik, images GHCR, compose lu sur `main`, Mailpit, puis correctifs de l'audit, sous-domaine Mailpit, hébergeur CF2M, Volume Backups seuls) ; mode de l'entrypoint corrigé dans git ; deux corrections de texte ; fiche et mémoire |
| web-fetch | — | Documentation Dokploy (Compose, domaines, Isolated Deployment, Environment, Schedules, Volume Backups) |
| devops | sonnet (Sonnet 5.5) | `compose.dokploy.yaml`, gabarits nginx derrière Traefik, exception `MAILER_CAPTURE`, `dokploy.env.exemple`, test de l'entrypoint, CI. Essai de bout en bout local, qui a révélé deux défauts (entrypoint non exécutable, tmpfs de Mailpit), corrigés |
| verificateur | haiku (Claude Haiku 5.5) | OK (lints, PHPStan, PHP-CS-Fixer, test de l'entrypoint, validation Compose) |
| auditeur-securite | opus (Claude Opus 5.5) | 1 haute (H1 : `X-Forwarded-*` falsifiables depuis `dokploy-network`), 2 moyennes (M1 : SMTP de Mailpit exposé ; M2 : Mailpit sur la même origine), 5 basses, 3 vérifications à faire sur le serveur |
| devops | sonnet (Sonnet 5.5) | Correctifs H1, M1/M2, B2, B4, procédure B1/B5 ; essai local repris (en-têtes forgés ignorés, Mailpit en 401/200, WebSocket) |
| verificateur | haiku (Claude Haiku 5.5) | OK (mêmes contrôles + `nginx -t` des gabarits derrière Traefik) |
| architecte | opus (Claude Opus 5.5) | ADR 0014 créé (une seconde topologie plutôt que huit amendements) ; amendement 13 de l'ADR 0009 ; ligne « Décisions » de la mémoire |
| redacteur-docs | haiku (Claude Haiku 5.5) | Guide `docs/devops/dokploy-preprod.md` et renvois ; incohérences signalées (pages légales, commentaire Mailpit, messages de l'entrypoint) |
| session principale | opus (Claude Opus 5.5) | Choix de l'utilisatrice pour les pages légales (sauvegardes chaque nuit, 7 conservées ; prestataire non encore choisi) |
| dev-symfony | sonnet (Sonnet 5.5) | Pages « Données personnelles » (fr, en, ja) conditionnées par `MAILER_CAPTURE` et `SAUVEGARDES` ; test `PreproductionDokployTest` ; 131 tests `Legal` + `Architecture` verts |
| redacteur-docs | haiku (Claude Haiku 5.5) | Guide Dokploy : `SAUVEGARDES`, textes légaux, réglage obligatoire des Volume Backups, contrôle de `/donnees-personnelles` ; renvoi dans `vps-preprod.md` |
| verificateur | haiku (Claude Haiku 5.5) | OK : lints (traductions comprises), PHPStan, PHP-CS-Fixer, entrypoint, Compose, **suite complète 1506 tests verts** (sur `e3de878`) |

**Échecs et reprises** :
- Premier essai local : l'image php ne démarrait pas (`entrypoint-prod: executable file not found`, fichier en `100644` dans git depuis sa création), et Mailpit ne démarrait pas en lecture seule. `devops` a ajouté `COPY --chmod=755` et un tmpfs `/tmp`.
- La première version faisait confiance aux `X-Forwarded-*` (`TRUSTED_PROXIES=private_ranges`) et exposait Mailpit à Traefik. L'audit a relevé ces deux points, que `devops` a repris.
- Après le second passage de `verificateur`, la session principale a corrigé deux textes : un commentaire de `compose.dokploy.yaml` et des messages de l'entrypoint. Le test de l'entrypoint (15 cas) et la validation Compose (fake et stripe) ont été relancés : OK.
- L'utilisatrice a committé au fil de l'eau (`202b07d`, `2430abd`, `a199490`, `10904f0`, puis `e3de878` avant la dernière vérification, qui porte donc exactement sur ce commit).

## Fichier(s) modifié(s)

- `compose.dokploy.yaml` — créé
- `docker/nginx/prod-proxy/default.conf.template` — créé
- `docker/nginx/prod-proxy/en-tetes.inc.template` — créé
- `docker/nginx/prod-proxy/fastcgi-symfony-proxy.inc` — créé
- `dokploy.env.exemple` — créé
- `scripts/tester-entrypoint-prod.sh` — créé
- `Dockerfile` — modifié
- `docker/php/entrypoint-prod.sh` — modifié (et mode passé en `100755` dans l'index)
- `.github/workflows/ci.yml` — modifié
- `docs/architecture/decisions/0014-preproduction-sur-dokploy-cf2m.md` — créé
- `docs/architecture/decisions/0009-preproduction-sur-vps.md` — modifié
- `docs/devops/dokploy-preprod.md` — créé
- `docs/devops/vps-preprod.md` — modifié
- `docs/devops/github-actions.md` — modifié
- `docs/devops/docker-setup.md` — modifié
- `docs/architecture/overview.md` — modifié
- `README.md` — modifié
- `.claude/MEMORY.md` — modifié
- `templates/legal/donnees_personnelles.fr.html.twig` — modifié
- `templates/legal/donnees_personnelles.en.html.twig` — modifié
- `templates/legal/donnees_personnelles.ja.html.twig` — modifié
- `config/services.yaml` — modifié
- `config/packages/twig.yaml` — modifié
- `.env` — modifié
- `tests/Functional/Legal/PreproductionDokployTest.php` — créé
- `documentation-dev/2026-12-16_11-59_Preproduction-Dokploy-CF2M.md` — créé

## Résumé des changements

- **Seconde variante de préproduction, Dokploy** (ADR 0014). La variante VPS reste inchangée.
  - `compose.dokploy.yaml` contient nginx, un service `migrations` ponctuel, php, worker, MariaDB et Mailpit.
  - Aucun port n'est publié. Les variables viennent de l'onglet Environment.
  - Le durcissement de la variante VPS est conservé.
- **nginx derrière Traefik**. Les gabarits `docker/nginx/prod-proxy/` sont choisis par `NGINX_ENVSUBST_TEMPLATE_DIR`.
  - nginx écoute en clair sur le port 80 et renvoie 444 pour un hôte inconnu.
  - HSTS est toujours envoyé.
  - Mailpit est servi par nginx sur `mailpit-laetitia.cf2m.tech`.
- **H1 corrigée** : PHP ne fait plus confiance à aucun `X-Forwarded-*`.
  - `TRUSTED_PROXIES` est vide.
  - `fastcgi-symfony-proxy.inc` force HTTPS et le port 443, et vide les en-têtes de transfert.
  - realip retient le dernier élément de `X-Forwarded-For`.
  - « Isolated Deployment » est obligatoire et se contrôle après chaque déploiement.
- **M1/M2 corrigées** : Mailpit n'est relié qu'aux réseaux internes `courrier` et `courrier_ui`, et n'a aucun lien avec Traefik. Son mot de passe d'interface est un secret de niveau administrateur.
- **Garde-fou de l'entrypoint** :
  - `MAILER_CAPTURE=1` n'autorise que `smtp://mailpit:1025` ;
  - le mot de passe de base est limité aux caractères sûrs dans une URL ;
  - les messages citent aussi l'onglet Environment de Dokploy.
  - Le test `scripts/tester-entrypoint-prod.sh` (15 cas) est lancé par la CI.
- **CI** : `compose.dokploy.yaml` est validé avec la passerelle fake et avec stripe.
- **Entrypoint exécutable** : `COPY --chmod=755` dans le `Dockerfile`, et mode `100755` dans git.
- **Pages légales adaptées à la variante Dokploy**, avec un paramètre par fait. Les globales Twig `emails_captures` et `sauvegardes` viennent des paramètres `app.legal.*`. Défauts dans `.env` : `MAILER_CAPTURE=0`, `SAUVEGARDES=restic`, donc le dev et la variante VPS sont inchangés. `compose.dokploy.yaml` fixe `MAILER_CAPTURE: "1"` et `SAUVEGARDES: dokploy`.
  - Emails : « aucun fournisseur d'envoi d'emails ». Les emails sont retenus dans une boîte de test réservée à l'administratrice, en mémoire, 500 au plus. L'adresse est confirmée à la main, et un compte non confirmé est supprimé à 7 jours. « Un email vous en informe » est retiré pour les commandes non payées.
  - Sauvegardes : chiffrées chaque nuit hors du serveur, 7 conservées, prestataire non encore choisi.
- **Documentation** : guide Dokploy pas à pas (DNS, Environment, Isolated Deployment, deux domaines HTTPS sur nginx:80, installation, contrôles, Schedules, Volume Backups, mise à jour), renvois dans les autres documents, ADR 0014.

## Raison

L'utilisatrice met la préproduction en ligne sur le Dokploy du CF2M, à https://laetitia.cf2m.tech/. Ce serveur de formation est partagé : Traefik y occupe les ports 80 et 443, et les autres applications sont des voisines peu sûres. La variante VPS supposait un serveur nu, avec certbot, `deployer.sh` et restic.

## Vérification

`verificateur` : **OK**, trois fois. La dernière fois (pages légales), suite complète en quatre blocs : **1506 tests verts** (180 + 544 + 298 + 484), traductions complètes en en et ja, paramètres `app.legal.*` résolus. Les deux premières fois (avant et après les correctifs de l'audit) :
- Contrôles : lints, PHPStan, PHP-CS-Fixer, test de l'entrypoint, validation Compose fake et stripe des trois fichiers, `nginx -t` des gabarits derrière Traefik, YAML du workflow.
- PHPUnit n'a pas été lancé : aucun code applicatif n'a changé.
- Les deux corrections de texte faites ensuite (commentaire, messages) ont été revérifiées par la session principale : `sh -n`, test de l'entrypoint en 15 cas OK, `config -q` fake et stripe OK.

Non testé, car hors de portée de Claude : Traefik et Dokploy réels, Isolated Deployment, TLS, DNS, images GHCR. Les contrôles correspondants sont à l'étape « Contrôles » du guide.

## Restes et points ouverts

- **Images** : fusionner dans `main`, puis attendre le job `image`. Les images php et nginx ont changé, et l'image php publiée jusqu'ici était probablement inutilisable (entrypoint non exécutable).
- **DNS** : créer `laetitia.cf2m.tech` et `mailpit-laetitia.cf2m.tech`.
- **Mentions légales** : saisir `HEBERGEUR_ADRESSE` (CF2M) dans l'onglet Environment.
- **Relire les nouveaux textes légaux** (français, anglais britannique) ; le japonais reste « non relu ».
- **Volume Backups** : à régler sur une sauvegarde par nuit, 7 conservées, sur une destination S3 chiffrée côté serveur, sinon la page « Données personnelles » devient inexacte. Changer ces réglages ou nommer un prestataire impose de modifier les gabarits.
- **Validation manuelle des comptes** : la purge des comptes non confirmés à 7 jours supprimera ceux que personne n'a validés en back-office. Il faut aussi décider comment prévenir les visiteuses.
- **À observer au premier déploiement** :
  - le `.env` que Dokploy écrit à la racine remplace le `.env` du dépôt dans le clone : sans effet sur les images, à confirmer ;
  - le nom du réseau créé par Isolated Deployment.
- **Risques acceptés** (ADR 0014) :
  - IP réelle confiée à Traefik et à l'isolation ;
  - onglet Environment en clair sur le serveur ;
  - déploiement par étiquette ;
  - SMTP de Mailpit joignable depuis nginx ;
  - pas de sauvegarde automatique avant migration.

## Mémoire

`.claude/MEMORY.md` : « Point de reprise » (nouvelle entrée) et « Décisions » (ligne de l'ADR 0014, ajoutée par `architecte`).

## Message de commit proposé

```
feat: préproduction sur le Dokploy du CF2M (ADR 0014) : compose Dokploy, nginx derrière Traefik sans confiance aux X-Forwarded-*, Mailpit sur sous-domaine, garde-fous de l'entrypoint, entrypoint exécutable, pages légales selon la variante, documentation
```
