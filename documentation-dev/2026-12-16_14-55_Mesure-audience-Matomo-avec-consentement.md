# Mesure d'audience Matomo avec bandeau de consentement

- **Date** : 2026-12-16 14:55
- **Branche** : preprod

## Agents intervenus

| Agent | Niveau | Rôle / résultat |
|-------|--------|-----------------|
| session principale | opus (Claude Opus 5.5) | Recueil des choix de l'utilisatrice : cookies avec bandeau, préproduction seulement, `/admin` gardé et durci, tous les points de l'audit corrigés, tests JS en CI reportés. Cahier des charges, orchestration. Arrêt des agents et des processus PHPUnit orphelins. Correction d'une phrase du guide (rechargement). Fiche et mémoire |
| dev-symfony | sonnet (Sonnet 5.5) | Intégration : `src/Mesure/`, `assets/mesure/`, `templates/mesure/`, EasyAdmin par `configureAssets()`, CSP dynamique, pages légales conditionnelles, 29 tests |
| auditeur-securite | opus (Claude Opus 5.5) | Aucune faille critique ni haute ; 3 moyennes (M1 script tiers dans `/admin`, M2 emails transmis par les liens `mailto:`, M3 information RGPD incomplète) et 10 basses |
| dev-symfony | sonnet (Sonnet 5.5) | Correctifs M1 à M3 et B1 à B10, plus les précisions de l'ADR. Deux interruptions, puis reprise jusqu'à la fin |
| architecte | opus (Claude Opus 5.5) | ADR 0015 (conception cible), amendement 1 de l'ADR 0008, puis amendement 1 de l'ADR 0015 (cinq écarts d'implémentation, deux réserves) ; ligne « Décisions » de la mémoire |
| redacteur-docs | haiku (Claude Haiku 5.5) | `dokploy-preprod.md` § 5, `overview.md`, `docker-setup.md`, `github-actions.md`, README ; puis réalignement sur le code corrigé |
| verificateur | haiku (Claude Haiku 5.5) | **OK**, suite complète : **1545 tests verts** (180 + 571 + 298 + 496), total contrôlé |

**Échecs et reprises** :
- Une première vérification complète a été arrêtée volontairement, car les correctifs allaient la rendre périmée. Un `phpunit tests/Integration` resté actif dans le conteneur a été arrêté par la session principale, pour ne pas faire tourner deux suites sur `app_test`.
- `dev-symfony` a été interrompu deux fois : une fois par l'application, une fois à la demande de l'utilisatrice. Il a ensuite repris depuis son historique. Ses états intermédiaires ont été committés par l'utilisatrice (`42562aa`, `a93aa8c`, `7300017`, `b519fe0`, `56b2a1e`, `e165fe0`, `be402a8`).
- `redacteur-docs` avait écrit que la page se recharge au refus si Matomo est déjà chargé. C'est faux : le code n'a ni `location.replace` ni `reload`. La session principale a corrigé la phrase.

## Fichier(s) modifié(s)

- `src/Mesure/MesureAudience.php` — créé
- `src/Mesure/PolitiqueMesureSubscriber.php` — créé
- `src/Mesure/ContenuMesureAdmin.php` — créé
- `src/Controller/Admin/DashboardController.php` — modifié
- `templates/base.html.twig` — modifié
- `templates/mesure/_configuration.html.twig` — créé
- `templates/mesure/_bandeau.html.twig` — créé
- `templates/legal/donnees_personnelles.fr.html.twig` — modifié
- `templates/legal/donnees_personnelles.en.html.twig` — modifié
- `templates/legal/donnees_personnelles.ja.html.twig` — modifié
- `translations/messages+intl-icu.fr.yaml` — modifié
- `translations/messages+intl-icu.en.yaml` — modifié
- `translations/messages+intl-icu.ja.yaml` — modifié
- `assets/mesure/nettoyage.js` — créé
- `assets/mesure/consentement.js` — créé
- `assets/mesure/matomo.js` — créé
- `assets/mesure/demarrage.js` — créé
- `assets/app.js` — modifié
- `assets/styles/mesure.css` — créé
- `assets/styles/app.css` — modifié
- `importmap.php` — modifié
- `config/services.yaml` — modifié
- `config/packages/twig.yaml` — modifié
- `.env` — modifié
- `deploiement/dokploy/compose.yaml` — modifié
- `deploiement/dokploy/env.exemple` — modifié
- `tests/Unit/Mesure/MesureAudienceTest.php` — créé
- `tests/Functional/Mesure/MesureAudienceTest.php` — créé
- `tests/Architecture/RegleRoutesParametreesMesureTest.php` — créé
- `tests/Js/mesure.test.mjs` — créé
- `tests/Js/lancer.sh` — créé
- `docs/architecture/decisions/0015-mesure-audience-matomo-avec-consentement.md` — créé
- `docs/architecture/decisions/0008-politique-securite-contenu-csp.md` — modifié
- `docs/devops/dokploy-preprod.md` — modifié
- `docs/architecture/overview.md` — modifié
- `docs/devops/docker-setup.md` — modifié
- `docs/devops/github-actions.md` — modifié
- `README.md` — modifié
- `.claude/MEMORY.md` — modifié
- `documentation-dev/2026-12-16_14-55_Mesure-audience-Matomo-avec-consentement.md` — créé

## Résumé des changements

### Activation

- Matomo du CF2M (`https://matomo.cf2m.tech/`, site 4) sur **tout le site, back-office compris**, **en préproduction Dokploy seulement**.
- Variables `MATOMO_URL` et `MATOMO_SITE_ID` :
  - vides dans `.env`, donc inactives en dev, en test et sur la variante VPS ;
  - dans le compose Dokploy, `${MATOMO_URL-https://matomo.cf2m.tech/}` et `${MATOMO_SITE_ID-4}`.
- Comportement selon les valeurs :
  - variables absentes : suivi actif ;
  - variables écrites vides : suivi désactivé, sans message ;
  - valeur mal formée : suivi désactivé, avec une erreur journalisée une seule fois.

### Consentement

- `matomo.js` n'est chargé qu'après « Accepter ». Les deux boutons ont la même importance.
- Le choix est gardé 6 mois dans `localStorage`. Un `try` le protège si le stockage est inaccessible.
- Matomo tourne en `requireConsent` :
  - accord : `setConsentGiven` ;
  - refus : `forgetConsentGiven` et `deleteCookies`, sans rechargement, propagés aux autres onglets par l'événement `storage`.
- Les cookies `_pk_*` et `mtm_*` sont effacés en l'absence d'accord.
- `setVisitorCookieTimeout` vaut 6 mois, `setSecureCookie` est activé.
- Le bandeau laisse une réserve sous lui et rend le focus après un choix.
- « Gérer les cookies » en pied de page, et l'entrée « Gérer la mesure d'audience » dans `/admin`.

### CSP

- Un écouteur à la priorité -10 (après nelmio) ajoute la seule origine Matomo à `script-src`, `connect-src` et `img-src`.
- Il complète chaque en-tête CSP, y compris Report-Only, et seulement quand le suivi est actif.
- L'origine est validée : `https`, port de 1 à 65535, aucune injection possible.
- Aucun script en ligne : la configuration passe par une balise `meta`.

### Minimisation

- Chaînes de requête supprimées, sauf `page` et `categorie`.
- Jetons et signatures masqués.
- UUID de commande, de paiement et de compte masqués, ainsi que les `entityId`.
- Titre de page remplacé par « Administration » dans `/admin`.
- Référent externe réduit à l'origine et au chemin.
- Liens sortants : seuls les `https://` partent (réduits à l'origine et au chemin) ; `mailto:` et `tel:` sont neutralisés. Aucun suivi des liens dans `/admin`.
- Le test `RegleRoutesParametreesMesureTest` oblige à classer toute nouvelle route à paramètres.

### Back-office (M1, risque accepté)

- Les extensions HeatmapSessionRecording, FormAnalytics et MediaAnalytics sont neutralisées avant le chargement.
- Il reste un script tiers, sans SRI possible, exécuté dans une page d'administration.

### Pages légales (fr, en, ja)

- Section « Mesure d'audience » conditionnelle : finalité, consentement (art. 6.1.a), CF2M hébergeur pour le compte de l'éditrice (sans promesse).
- Cookies `_pk_id` (6 mois), `_pk_ses` (30 min) et `_pk_ref` (6 mois).
- Liens sortants, sauf email et téléphone.
- Retrait du consentement.

## Raison

Demande de l'utilisatrice : suivre la fréquentation de la préproduction avec le Matomo du CF2M, sur toutes les pages, back-office compris, en respectant le RGPD et l'APD belge :
- consentement préalable ;
- aucun contact avec Matomo avant l'accord ;
- aucun jeton ni identifiant transmis ;
- CSP élargie au strict nécessaire.

## Vérification

`verificateur` : **OK**.
- Lints : conteneur, Twig, YAML, traductions ; traductions en et ja complètes.
- PHPStan, PHP-CS-Fixer, `composer audit` et `importmap:audit` OK ; entrées AssetMapper `app` et `mesure` résolues.
- Tests JS (`sh tests/Js/lancer.sh`) OK.
- Validation Compose (trois fichiers, fake et stripe) et test de l'entrypoint OK.
- **PHPUnit : 1545 tests verts** en quatre blocs, `CatalogueControllerTest.php` et `FiltreParCategorieTest.php` compris. C'est 39 de plus qu'avant (1506).

Rien n'a été testé dans un navigateur : bandeau en modes clair et sombre, Turbo, focus, refus entre deux onglets, `/admin`.

## Restes et points ouverts

- **Tests JS dans la CI** (`tests/Js/lancer.sh`) : l'utilisatrice les ajoutera dans une autre session.
- **À obtenir du CF2M** :
  - anonymisation des IP (2 octets au moins) ;
  - durée de conservation ;
  - contrat de sous-traitance (art. 28) ;
  - origine du site 4 fixée à `laetitia.cf2m.tech` ;
  - liste écrite des extensions actives et confirmation des commandes `FormAnalytics::disableFormAnalytics` et `MediaAnalytics::disableMediaAnalytics`.
- **Relecture** : bandeau et page légale en anglais ; japonais « non relu ».
- **Contrôle dans un navigateur** : Playwright, méthode décrite dans la mémoire.
- **Déploiement** : fusion dans `main`, job image vert, nouveau `IMAGE_TAG` dans Dokploy, puis les contrôles du § 5 du guide.

## Mémoire

`.claude/MEMORY.md` : « Point de reprise » (nouvelle entrée, qui remplace le point d'arrêt de 14:24) ; « Décisions » (ligne de l'ADR 0015, ajoutée par `architecte`).

## Message de commit proposé

```
docs: fiche et mémoire de la mesure d'audience Matomo avec consentement (ADR 0015, 1545 tests verts)
```
