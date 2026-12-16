# TP-WEB2026-Symfony-With-Claude

[![CI](https://github.com/LaetitiaBraun/SymClaude/actions/workflows/ci.yml/badge.svg)](https://github.com/LaetitiaBraun/SymClaude/actions/workflows/ci.yml)

Création d'un site d'e-commerce sur les instruments de musique à clavier et à cordes frappées.

## Projet instruments de musique

Choix de la famille ou des sortes d'instruments :

Un instruments de musique à clavier et à cordes frappées, le Piano

## Liste des commandes claudes

- [Complètes](https://github.com/WebDevCF2m2026/Cours-Claude-Code-novembre-2026/blob/main/README.md)
- [Résumé](RESUME.md)

- [Conversation utilisateur/Claude](CONVERSATION.md)

## Prérequis à installer

[Prérequis à installer pour le projet](PREREQUIS.md)

## Plan pour bien débuter

[Plan pour débuter](PLAN.md)

# E-Commerce Sandbox (Symfony 7.4 LTS)

**Objectif** : Présentation d'une famille d'instruments de musique : les instruments à clavier et à cordes frappées, le piano. Ce dépôt contient une plateforme e-commerce factice (sandbox / démonstrateur technique) construite avec **Symfony 7.4 LTS**.
L'objectif est de produire un code de qualité production (architecture propre, typage strict, transactions ACID) tout en simulant les processus externes lourds (paiement, expédition, emails).

**Public cible** : Passionnés de musique et de piano.

**Langues du site** : français (par défaut), anglais et japonais. Le code (commentaires, messages de validation, noms de commits), la documentation et les échanges restent en français.

| Langue | Adresse | Remarque |
|--------|---------|----------|
| Français | `/` | Langue source ; seule la version française fait foi. |
| Anglais | `/en/` | Traduction rédigée par Claude, relecture par l'éditrice prévue. |
| Japonais | `/ja/` | Traduction rédigée par Claude. **Non relue par un locuteur natif.** |

Les catalogues sont dans `translations/` (`*+intl-icu.{fr,en,ja}.yaml`). Le back-office reste en français. Architecture et choix : [ADR 0010](docs/architecture/decisions/0010-internationalisation.md).

**Stack** : Symfony 7.4 LTS --webapp | PHP 8.5 | MariaDB 11.4 | Docker en development | ImportMap | AssetMapper | Symfony UX.

**Stack Docker de dev** : 

En `WSL` sous Windows 11, utilisation d'images Docker

5 services : `nginx`, `php` (8.5-fpm), `database` (MariaDB 11.4), `phpmyadmin`, `mailer` (Mailpit). 
- **Langage :** PHP 8.5+ (`declare(strict_types=1);` obligatoire en haut de chaque fichier PHP).
- **ORM :** Doctrine ORM 3.x (Migrations obligatoires, aucun `doctrine:schema:update --force`).
- **Front-end :** Twig + **AssetMapper** (zéro Node.js / Webpack) + **Symfony UX** (`ux-twig-component`, `ux-live-component`, `ux-turbo`).
- **Gestion des Images :** `VichUploaderBundle` + `LiipImagineBundle` pour la génération de miniatures, stockées dans `public/uploads/products/`.
- **Back-office :** `EasyAdminBundle` 5.

**Environnements** : dev (Docker local) ; préproduction publique sur le serveur Dokploy du CF2M (Traefik, [guide](docs/devops/dokploy-preprod.md)), fichiers prêts, déploiement à faire ; un VPS dédié reste possible ([ADR 0009](docs/architecture/decisions/0009-preproduction-sur-vps.md), [vps-preprod.md](docs/devops/vps-preprod.md)) ; la production se fera dans un second temps. La CI GitHub Actions contrôle chaque push et chaque pull request vers `main`, et publie l'image de production sur `main`.

**Accès de développement** (données de démo, `docker compose exec php php bin/console doctrine:fixtures:load -n`) :

- Site : `http://localhost:8000` (français), `http://localhost:8000/en/` (anglais), `http://localhost:8000/ja/` (japonais)
- Back-office : `http://localhost:8000/admin`, réservé à `ROLE_ADMIN`. Connexion par mot de passe requise (le cookie « se souvenir de moi » ne suffit pas). Compte : `admin@example.com` / `password`.
- Comptes clientes de démo : `client1@example.com` et `client2@example.com` / `password`.
- Mot de passe `password` réservé au développement local, jamais en préproduction.

Ports de développement publiés sur `127.0.0.1` uniquement : site `8000`, phpMyAdmin `8080`, Mailpit `8025`, MariaDB `3316`.

**Commandes d'exploitation** (dans le conteneur `php`, en essai avec `--dry-run`) :

```bash
docker compose exec php php bin/console app:commandes:expirer --dry-run          # commandes non payées après 24 h
docker compose exec php php bin/console app:demo:expedier-commandes --dry-run    # expédition des commandes de démo payées depuis 15 min
docker compose exec php php bin/console app:messenger:purger-echecs --dry-run    # emails en échec de plus de 30 jours
```

**Fonctionnalités** (état au 2026-12-14) :

- catalogue des pianos à queue et des pianos droits, filtre par catégorie (`/?categorie=pianos-droits`), fiche détaillée, panier sans compte ;
- commande après connexion, puis paiement factice (`PAYMENT_GATEWAY=fake`, par défaut) : succès, échec ou abandon ; ou paiement par Stripe Checkout en **mode test** (`PAYMENT_GATEWAY=stripe`, clés de test seulement) : autorisation puis capture, webhook signé, remboursement (`docs/devops/docker-setup.md`, § 8) ;
- expédition simulée (transporteur fictif, numéro de suivi), remboursement simulé (aucun mouvement d'argent), emails à la cliente à chaque étape, chronologie de la commande et annulation d'une commande en attente de paiement dans « Mon compte » ; commandes en attente annulées après 24 heures ;
- back-office EasyAdmin : pianos, catégories, commandes, comptes, stock ;
- son des pianos : accord égrené au survol des cartes du catalogue (bouton « son » coupé par défaut) ; clavier jouable de 4 octaves sur la fiche d'un piano, au clavier d'ordinateur, à la souris ou au toucher ;
- mesure d'audience Matomo en préproduction, avec bandeau de consentement : aucune requête vers Matomo sans accord (`MATOMO_URL` vide = suivi désactivé) ;
- modes clair et sombre.

Détails : [architecture](docs/architecture/overview.md) (§6.6 back-office, §6.7 démonstration, §6.8 langues, §6.10 expédition et remboursement) et [Docker](docs/devops/docker-setup.md).

**Pour les contributeurs : langues**

- Tout test fonctionnel qui appelle `/` doit envoyer `HTTP_ACCEPT_LANGUAGE` à `fr` : sans cet en-tête, `Request::create()` envoie `en-us` et la page d'accueil redirige vers `/en/` :
  ```php
  $client->request('GET', '/', [], [], ['HTTP_ACCEPT_LANGUAGE' => 'fr']);
  ```
- Ajouter une langue : `framework.enabled_locales` (`config/packages/translation.yaml`), `App\Enum\Langue`, les préfixes de `config/routes.yaml` et de `config/routes/ux_live_component.yaml`, les expressions de `access_control` (`config/packages/security.yaml`), les catalogues `translations/` (clés identiques), un gabarit légal par langue (`templates/legal/*.{fr,en,ja}.html.twig`), les colonnes de traduction du contenu et la mise à jour de `tests/Architecture/RegleLangueTest.php`. Les tests `TraductionsCompletesTest` et `AucunTexteEnDurTest` signalent les oublis.

**Déploiement** (préproduction : [guide Dokploy](docs/devops/dokploy-preprod.md) ; [guide VPS](docs/devops/vps-preprod.md)) : image de production construite et publiée par GitHub Actions, déploiement manuel par `scripts/deployer.sh <sha>`, sauvegardes chiffrées (`scripts/sauvegarder.sh`), limites de la démonstration (bandeau, quota de 3 exemplaires par 24 h, non-indexation). Intégration continue : [github-actions.md](docs/devops/github-actions.md).

