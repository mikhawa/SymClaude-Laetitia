# Dokploy : image GHCR du fork et SHA git

- **Date** : 2026-12-16 13:40
- **Branche** : preprod

## Agents intervenus

| Agent | Niveau | Rôle / résultat |
|-------|--------|-----------------|
| session principale | opus (Claude Opus 5.5) | Diagnostic de deux échecs de déploiement. D'abord, aucune image n'existait sur le fork, dont les Actions étaient désactivées. Ensuite, `IMAGE_TAG` contenait une étiquette `sha256-…` (artefact d'attestation GHCR). SHA de `main` et job « Image de production (GHCR) » relevés par l'API publique. Fiche et mémoire |
| redacteur-docs | haiku (Claude Haiku 5.5) | `deploiement/dokploy/env.exemple` et `docs/devops/dokploy-preprod.md` alignés sur le fork. Ajouts dans le guide : mise en garde `sha256-…`, paquet à rendre public, Actions à activer sur un fork, deux cas de dépannage |

**Échecs et reprises** : trois déploiements de l'utilisateur en échec.
1. `IMAGE_TAG` saisi tel quel, avec son texte d'exemple entre chevrons : « invalid reference format ».
2. `IMAGE_TAG` mis à `sha256-c0d6e37…` : « not found ».
3. Avant cela, aucune image n'était publiée par le fork : 0 exécution de workflow sur le fork d'après l'API GitHub.

Valeurs correctes : `IMAGE=ghcr.io/mikhawa/symclaude-laetitia`, `IMAGE_TAG=32185158a23a8dc151393dda10c5792573198dcc` (`main`, fusion de la PR #4, job image vert).

## Fichier(s) modifié(s)

- `deploiement/dokploy/env.exemple` — modifié
- `docs/devops/dokploy-preprod.md` — modifié
- `.claude/MEMORY.md` — modifié
- `documentation-dev/2026-12-16_13-40_Dokploy-image-du-fork-et-SHA-git.md` — créé

## Résumé des changements

- `IMAGE` vaut `ghcr.io/mikhawa/symclaude-laetitia`. C'est le paquet publié par la CI du dépôt qui déploie ; son nom est en minuscules.
- `IMAGE_TAG` est le SHA git complet du commit de `main` dont le job image est vert, **jamais** une étiquette `sha256-…`.
- Le paquet doit être **public**, sinon il faut déclarer un registre GHCR dans Dokploy avec un jeton `read:packages`.
- Guide :
  - Prérequis : activer les Actions sur un fork.
  - Dépôt : `https://github.com/mikhawa/SymClaude-Laetitia.git`.
  - Dépannage : « not found » sur `…:php-sha256-…`, et « unauthorized » ou « denied » quand le paquet est privé.

## Raison

La préproduction Dokploy se déploie depuis le fork `mikhawa/SymClaude-Laetitia`, pas depuis `LaetitiaBraun/SymClaude`. Les images d'origine sont anciennes, sans gabarits proxy et avec un entrypoint non exécutable : elles ne conviennent pas.

## Vérification

Sans objet : documentation et fichier d'exemple seulement. Le déploiement avec les bonnes valeurs reste à faire par l'utilisateur.

## Restes

- Badge de CI du `README.md` : il pointe vers `LaetitiaBraun/SymClaude`. À décider : il est juste pour le dépôt d'origine.

## Mémoire

`.claude/MEMORY.md` : « Point de reprise » (nouvelle entrée).

## Message de commit proposé

```
docs: préproduction Dokploy depuis le fork (image GHCR mikhawa/symclaude-laetitia, SHA git et non étiquette sha256)
```
