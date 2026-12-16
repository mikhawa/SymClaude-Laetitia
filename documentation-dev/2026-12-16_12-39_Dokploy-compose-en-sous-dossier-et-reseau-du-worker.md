# Dokploy : compose dans un sous-dossier, réseau du worker

- **Date** : 2026-12-16 12:39
- **Branche** : preprod

## Agents intervenus

| Agent | Niveau | Rôle / résultat |
|-------|--------|-----------------|
| session principale | opus (Claude Opus 5.5) | Diagnostic du premier déploiement en échec (« required variable … is missing a value » pour toutes les variables). Défaut relevé à la relecture : le worker n'avait aucune sortie vers Internet. Orchestration, fiche et mémoire |
| web-fetch | — | Lecture du code de Dokploy (branche canary, `packages/server/src/utils/builders/compose.ts`) : où le `.env` est écrit, quelle commande `docker compose` est lancée, rôle du réglage « Create Env File » |
| devops | sonnet (Sonnet 5.5) | Déplacement du compose et de l'exemple d'Environment, `.gitignore` local, CI, références, dépannage dans le guide, amendement de l'ADR 0014 ; ajout en cours de mission : worker sur `web`, deux retouches de commentaires |
| verificateur | haiku (Claude Haiku 5.5) | OK : entrypoint, validation Compose de la CI (trois fichiers, fake et stripe), réseaux de chaque service, échec attendu sans variables, `.env` ignoré, YAML, lints, aucune ancienne référence |

**Échecs et reprises** : premier déploiement Dokploy de l'utilisatrice en échec. Aucune variable de l'onglet Environment n'atteignait Compose. Selon le code de Dokploy, la cause la plus probable est que « Create Env File » était désactivé : sans lui, Dokploy n'écrit aucun `.env` et ne passe pas `--env-file`. Compose lisait alors le `.env` Symfony à la racine du dépôt, qui ne définit pas `IMAGE`.

## Fichier(s) modifié(s)

- `compose.dokploy.yaml` — supprimé (déplacé)
- `deploiement/dokploy/compose.yaml` — créé (déplacé puis modifié)
- `dokploy.env.exemple` — supprimé (déplacé)
- `deploiement/dokploy/env.exemple` — créé (déplacé puis modifié)
- `deploiement/dokploy/.gitignore` — créé
- `.github/workflows/ci.yml` — modifié
- `Dockerfile` — modifié (commentaire)
- `docker/nginx/prod-proxy/default.conf.template` — modifié (commentaire)
- `docker/nginx/prod-proxy/fastcgi-symfony-proxy.inc` — modifié (commentaire)
- `docker/php/entrypoint-prod.sh` — modifié (commentaire)
- `docs/devops/dokploy-preprod.md` — modifié
- `docs/devops/vps-preprod.md` — modifié
- `docs/devops/github-actions.md` — modifié
- `docs/devops/docker-setup.md` — modifié
- `docs/architecture/overview.md` — modifié
- `docs/architecture/decisions/0014-preproduction-sur-dokploy-cf2m.md` — modifié (amendement du 2026-12-16)
- `docs/architecture/decisions/0009-preproduction-sur-vps.md` — modifié (chemin dans l'amendement 13)
- `.claude/MEMORY.md` — modifié
- `documentation-dev/2026-12-16_12-39_Dokploy-compose-en-sous-dossier-et-reseau-du-worker.md` — créé

## Résumé des changements

- **Compose Dokploy dans `deploiement/dokploy/`**, un dossier sans `.env` versionné et dont le `.gitignore` local ignore `.env`.
  - Dokploy y écrit l'onglet Environment, au lieu d'écraser le `.env` du dépôt dans son clone.
  - Un oubli de « Create Env File » échoue maintenant clairement, au lieu de lire le `.env` de dev.
- **Chemin à saisir dans Dokploy** : `./deploiement/dokploy/compose.yaml`. « Create Env File » doit être activé, puis enregistré par **Save**.
- **Commande attendue en haut du journal** : `--env-file deploiement/dokploy/.env`.
- **Worker sur `web`, `donnees` et `courrier`** : il consomme les événements Stripe, puis relit, capture ou rembourse via l'API. Les deux réseaux internes seuls ne lui laissaient aucune sortie. Sans effet tant que `PAYMENT_GATEWAY=fake`.
- **CI** : `--project-directory deploiement/dokploy --env-file /dev/null`.
- **Guide** : chemin et réglage mis à jour, nouvelle section de dépannage « required variable … is missing a value » avec trois causes :
  - « Create Env File » inactif ;
  - variables non enregistrées ;
  - variables du projet non citées par `${{project.NOM}}`.
- **Commentaires** : celui de « Durcissement » n'est plus en double, et la ligne longue du commentaire de Mailpit est recoupée.

## Raison

Le premier déploiement sur Dokploy a échoué. Le code de Dokploy montre deux choses :
- l'onglet Environment n'atteint Compose que par le fichier `.env` placé à côté du compose ;
- la commande tourne sous `env -i`, donc les variables ne sont pas non plus exportées dans l'environnement du processus.

À la racine du dépôt, ce fichier se confondait avec le `.env` Symfony. Par ailleurs, la relecture du compose a montré que Stripe n'aurait pas fonctionné, faute de sortie réseau pour le worker.

## Vérification

`verificateur` : **OK**.
- `sh -n` et test de l'entrypoint ;
- étape « Valider les fichiers Compose » de la CI rejouée à l'identique, pour les trois fichiers, en fake et en stripe ;
- réseaux de chaque service confirmés par `config --format json` ;
- échec attendu depuis la racine sans variables ; le `.env` racine n'est pas lu ;
- `deploiement/dokploy/.env` ignoré par git ;
- YAML valide, `lint:container`, `lint:yaml` ;
- plus aucune référence aux anciens chemins.

PHPUnit n'a pas été relancé : aucun code applicatif n'a changé. Le déploiement réel sur Dokploy n'a pas encore été rejoué.

## Mémoire

`.claude/MEMORY.md` : « Point de reprise » (nouvelle entrée), et le chemin du compose dans la ligne « Décisions » de l'ADR 0014.

## Message de commit proposé

```
fix: compose Dokploy dans deploiement/dokploy (plus de confusion avec le .env du dépôt) et accès sortant du worker pour Stripe
```
