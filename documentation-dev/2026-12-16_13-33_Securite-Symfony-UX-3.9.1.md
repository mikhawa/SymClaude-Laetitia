# Sécurité : Symfony UX 3.9.1

- **Date** : 2026-12-16 13:33
- **Branche** : preprod

## Agents intervenus

| Agent | Niveau | Rôle / résultat |
|-------|--------|-----------------|
| session principale | opus (Claude Opus 5.5) | Diagnostic de l'échec de la CI (audit Composer). Montée `composer update 'symfony/ux-*' --with-dependencies`. Contrôle du garde-fou LTS. Relance de `CatalogueControllerTest` (oublié par `verificateur`). Fiche et mémoire |
| verificateur | haiku (Claude Haiku 5.5) | OK : `composer audit`, `validate --strict`, garde-fou LTS, `importmap:audit`, lints, PHPStan, PHP-CS-Fixer, PHPUnit en quatre blocs (1486 tests). Total mal additionné dans le compte rendu (« 1 186 ») et `tests/Functional/CatalogueControllerTest.php` omis du bloc 4 |

**Échecs et reprises** : la session principale a relancé `CatalogueControllerTest.php` seul : OK, 20 tests. La suite complète passe donc à 1506 tests (180 + 544 + 298 + 464 + 20).

## Fichier(s) modifié(s)

- `composer.json` — modifié
- `composer.lock` — modifié
- `.claude/MEMORY.md` — modifié
- `documentation-dev/2026-12-16_13-33_Securite-Symfony-UX-3.9.1.md` — créé

## Résumé des changements

- `symfony/ux-live-component`, `symfony/ux-turbo` et `symfony/ux-twig-component` passent de 3.9.0 à **3.9.1**. Les contraintes de `composer.json` passent à `^3.9.1`, pour qu'aucune version vulnérable ne revienne.
- Ces versions corrigent 8 avis publiés le 2026-12-16 :
  - CVE-2026-153407 : divulgation d'informations par l'empreinte des composants enfants ;
  - CVE-2026-152709, CVE-2026-152708 : contournements d'autorisation (LiveActions, LiveProp d'entité) ;
  - CVE-2026-152733, CVE-2026-152734 : XSS (redirection en `javascript:`, modale d'erreur) ;
  - CVE-2026-152722, CVE-2026-152727 : altération de props ;
  - CVE-2026-152716 : `ux-turbo` et Mercure.
- Le JavaScript de Live est servi depuis `vendor/` (`importmap.php`) : les correctifs côté navigateur sont donc inclus sans autre changement.
- Symfony reste en 7.4 LTS (garde-fou `scripts/verifier-symfony-lts.php` OK).

## Raison

La CI du fork `mikhawa/SymClaude-Laetitia`, qui venait d'être activée, a échoué à l'audit Composer. Ces 8 avis empêchaient aussi de publier l'image de préproduction Dokploy.

## Vérification

`verificateur` : **OK**, complété par la session principale.
- `composer audit` et `importmap:audit` sans vulnérabilité.
- Lints, PHPStan et PHP-CS-Fixer OK, sans dépréciation.
- **1506 tests verts**, dont les composants Live du panier (`tests/Functional/Cart`, 16 tests).
- Le commit `86d7122` (« composer update ») de l'utilisatrice contient exactement l'état vérifié.

## Mémoire

`.claude/MEMORY.md` : « Point de reprise » (nouvelle entrée).

## Message de commit proposé

```
fix(sécurité): Symfony UX 3.9.1 (8 avis du 2026-12-16 : autorisation, XSS, divulgation)
```
