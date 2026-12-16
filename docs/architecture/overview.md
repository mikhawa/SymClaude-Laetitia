# Architecture : vue d'ensemble

[Retour à l'accueil](../../README.md)

Ce document décrit l'architecture du sandbox e-commerce. Chaque élément est marqué selon son état réel dans le dépôt :

- **En place** : présent dans le code ou la configuration (vérifié).
- **Prévu (étape N)** : décrit dans `CLAUDE.md` ou `PLAN.md`, mais pas encore implémenté. Le numéro renvoie à l'étape correspondante de `PLAN.md`.
- **À définir** : décision non prise, à ne pas figer dans le code.

Les versions proviennent de `composer.lock` (sauf mention contraire).

## 1. Objet du projet

Plateforme e-commerce factice (sandbox et démonstrateur technique) qui présente des **pianos**, c'est-à-dire la famille des instruments à clavier et à cordes frappées. Public cible : passionnés de musique et de piano.

- Code de qualité production : architecture propre, typage strict, transactions ACID.
- Processus externes lourds simulés : **paiement**, **expédition**, **emails**. Le paiement est factice par défaut, ou Stripe Checkout en mode test (étape 17) ; les emails sont capturés par Mailpit.
- Langues du site : **français** (sans préfixe, langue source et par défaut), **anglais** (`/en/`) et **japonais** (`/ja/`), ADR 0010 (étape 14) : **En place** (§ 6.8). Le code, les commentaires, les commits et la documentation restent en français.

## 2. Vue d'ensemble technique

Schéma de la stack de développement (`compose.yaml`) ; la préproduction suit le tableau ci-dessous.

```mermaid
flowchart LR
    Nav["Navigateur"] -->|HTTP :8000| Nginx["nginx<br/>(sert public/, fichiers statiques)"]
    Nginx -->|FastCGI php:9000| PHP["php : PHP-FPM 8.5<br/>Symfony 7.4"]
    PHP -->|DATABASE_URL| DB[("database<br/>MariaDB 11.4")]
    PHP -->|MAILER_DSN smtp://mailer:1025| Mail["mailer<br/>Mailpit (UI :8025)"]
    PHP -->|écrit les images| Up["public/uploads/products/"]
    Nginx -->|lit en direct| Up
    Nav -.->|UI :8080| PMA["phpmyadmin"]
    PMA -.-> DB
```

- Nginx ne contient pas de PHP : il transmet les scripts à PHP-FPM. Le code est monté dans les deux conteneurs.
- Les images produits sont stockées sur le disque (`public/uploads/products/`), seul leur nom est en base.
- Les détails d'infrastructure (services, ports, variables, volumes, commandes) sont dans [docker-setup.md](../devops/docker-setup.md) : ce document ne les répète pas.
- CI GitHub Actions : **en place** (étape 13), [github-actions.md](../devops/github-actions.md) : lints, PHPStan, PHP-CS-Fixer, audits, migrations sur base vierge, tests avec couverture, et image de production publiée sur GHCR à chaque `main`.
- Préproduction : **deux variantes**. B (en place, déploiement à faire) : serveur Dokploy du CF2M, Traefik devant, [dokploy-preprod.md](../devops/dokploy-preprod.md). A (fichiers en place, VPS non commandé) : [vps-preprod.md](../devops/vps-preprod.md).

### Préproduction (ADR 0009)

| Élément | Rôle | État |
|---------|------|------|
| `compose.prod.yaml` | Stack autonome : `nginx` (TLS, seuls ports publiés : 80 et 443), `php` (php-fpm), `worker` (`messenger:consume async`), `database` (MariaDB, réseau interne `donnees`) | En place (fichier) |
| `Dockerfile`, cibles `prod` et `nginx-prod` | Images construites par GitHub Actions (job `image`, sur `main`) et publiées sur GHCR par SHA ; aucun code source sur le serveur | En place |
| `scripts/` | `deployer.sh` (sauvegarde, migrations, bascule, contrôles), `sauvegarder.sh` et `restaurer.sh` (base et images, envoi chiffré restic), `test-fumee.sh`, `prod-local.sh` (essai local) | En place |
| Sessions, limiteurs et cache | Dans `var/share`, volume partagé par `php` et `worker` : pas de Redis (un seul conteneur `php`) | En place |
| `deploiement/dokploy/compose.yaml`, `docker/nginx/prod-proxy/`, `deploiement/dokploy/env.exemple` | Variante B : stack pour Dokploy (Traefik termine le TLS, nginx en HTTP clair sur le réseau de l'application, `migrations` ponctuel, Mailpit capture les emails, Schedules et Volume Backups de Dokploy) | En place (fichiers) ; déploiement à faire ([dokploy-preprod.md](../devops/dokploy-preprod.md)) |
| Serveur VPS dédié (variante A) | Non commandé : l'exploitante lance les commandes, Claude ne se connecte jamais au serveur | Prévu |

### Mesure d'audience (Matomo, préproduction seulement)

Brique **en place** (2026-12-16), active seulement en préproduction Dokploy : `MATOMO_URL` et `MATOMO_SITE_ID` vides en dev et en test (`.env`), donc aucun suivi et CSP inchangée. Décision : ADR 0015 (`docs/architecture/decisions/0015-mesure-audience-matomo-avec-consentement.md`).

| Élément | Rôle | État |
|---------|------|------|
| `src/Mesure/` | Configuration validée (variables absentes : défauts ; vides : désactivé sans message ; valeur mal formée : désactivé, erreur journalisée une fois) ; complément de la CSP par l'origine de Matomo (`script-src`, `connect-src`, `img-src`) seulement quand le suivi est actif, sur le site public comme sur le back-office | En place |
| `assets/mesure/` | Consentement mémorisé dans le navigateur (6 mois), nettoyage des adresses et des titres avant envoi, chargement de `matomo.js` seulement après « Accepter » | En place |
| `templates/mesure/` | Bandeau de consentement et balise de configuration (aucun script en ligne) | En place |

Flux : sans accord, le navigateur n'envoie rien à Matomo et ne dépose aucun cookie `_pk_*`. Après « Accepter », les pages vues sont comptées (site n° 4). « Refuser » ou le retrait (lien « Gérer les cookies ») efface les cookies de mesure et arrête le suivi, sans rechargement et dans tous les onglets ouverts. Exploitation, réglages à obtenir du CF2M et contrôles : [dokploy-preprod.md](../devops/dokploy-preprod.md) § 5.

## 3. Stack applicative

| Composant | Version (source) | Rôle | État |
|-----------|------------------|------|------|
| PHP | `>= 8.5` (`composer.json`), image `php:8.5-fpm` | Langage. `declare(strict_types=1);` dans chaque fichier PHP | En place |
| Symfony (framework, console, etc.) | 7.4 LTS, `symfony/framework-bundle` v7.4.24 (lock) | Squelette `--webapp` | En place |
| Doctrine ORM | `doctrine/orm` 3.8.0, `doctrine/doctrine-bundle` 3.4.2 | Persistance (MariaDB), mapping par attributs | En place (6 entités) |
| Doctrine Migrations | `doctrine/doctrine-migrations-bundle` ^4.0 | Migrations obligatoires | En place (6 migrations : `Version20261202093723` (modèle, étape 4), `Version20261202105655` (authentification, étape 7), `Version20261207091341` (`customer_order.paid_at`, quota de démo, étape 13), `Version20261210095330` (traductions des pianos et catégories, `customer_order.locale`, étape 14), `Version20261211103448` (`category.forme` et `category.slug`, étape 15), `Version20261213091552` (expédition, remboursement et annulation de `customer_order`, étape 16)) |
| AssetMapper | `symfony/asset-mapper` v7.4.24 | Assets sans Node.js ni Webpack | En place (`assets/`, `importmap.php`) |
| Stimulus | `symfony/stimulus-bundle` v3.8.0 | Contrôleurs JS (dépendance des UX) | En place |
| UX Turbo | `symfony/ux-turbo` v3.8.0 | Navigation sans rechargement | En place (configuré) |
| UX Twig Component | `symfony/ux-twig-component` v3.8.0 | Composants Twig (`App\Twig\Components`) | En place (composants du panier, étape 8) |
| UX Live Component | `symfony/ux-live-component` v3.8.1 | `CartLiveComponent`, `AddToCartButtonComponent`, `CartCounterComponent` (étape 8) | En place |
| VichUploaderBundle | `vich/uploader-bundle` v3.0.0 | Upload des images produits ; suppression des fichiers désactivée (ADR 0006) | En place (mapping `products`, utilisé par `Product::$imageFile`) |
| LiipImagineBundle | `liip/imagine-bundle` 2.19.0 | Miniatures (driver GD) | En place (filtres `product_thumb`, `product_card`, `product_detail` 900×675) |
| EasyAdmin | `easycorp/easyadmin-bundle` v5.10.4 | Back-office : tableau de bord et CRUD (§6.6) | En place (étape 11) |
| Symfony Workflow | `symfony/workflow` v7.4.24 | Machine à états `order_process` (`config/packages/workflow.yaml`) | En place (étape 9) |
| Symfony Clock | `symfony/clock` v7.4.21 | Dates des entités (`Clock::get()->now()`), horloge simulable en test | En place |
| Symfony Translation et Intl | `symfony/translation` 7.4.*, `symfony/intl` 7.4.*, `twig/intl-extra` ^3.31 | Catalogues ICU en YAML, trois langues (§ 6.8) ; dates par les filtres `date_site` et `date_heure_site` (fuseau `Europe/Brussels`, format `en_GB` pour l'anglais) | En place (étapes 14 et 16) |
| Messenger / Doctrine Messenger | `symfony/doctrine-messenger` v7.4.24 | Transport `async` (table `messenger_messages`, `MESSENGER_TRANSPORT_DSN`). Emails asynchrones en production et préproduction : service `worker` (`messenger:consume async`). Envoi immédiat (`sync`) en dev et en test | En place (étape 13) |
| Mailer | `symfony/mailer` v7.4.24 | Envoi d'emails : Mailpit en dev ; en préproduction VPS, fournisseur SMTP (`MAILER_DSN` dans `secrets.env`) ; en préproduction Dokploy, Mailpit capture sans envoi (`MAILER_CAPTURE=1`, [ADR 0014](decisions/0014-preproduction-sur-dokploy-cf2m.md)) | En place |
| Commandes console d'exploitation | `src/Command/` | `app:demo:installer`, `app:demo:reinitialiser-stock`, `app:admin:creer`, `app:comptes:purger-non-confirmes` (ADR 0009 § 7 à 9) ; `app:commandes:expirer`, `app:demo:expedier-commandes`, `app:messenger:purger-echecs` (ADR 0012, § 6.10) | En place (étapes 13 et 16) |
| Sécurité | `symfony/security-bundle` v7.4.24 | Connexion par formulaire, déconnexion, « se souvenir de moi », rôles, limitation des essais, voters `ORDER_VIEW` et `ORDER_PAY` | En place (étapes 7, 9 et 10) |
| Formulaires et validation | `symfony/form` v7.4.25, `symfony/validator` v7.4.25 | Inscription, mot de passe oublié, nouveau mot de passe | En place (étape 7) |
| Limiteur de débit | `symfony/rate-limiter` v7.4.24 | Inscription (tentatives et créations), mot de passe oublié, renvoi de l'email de vérification, rapports CSP ; limites de la démo par compte (commande, paiement simulé) | En place (étapes 7, 12 et 13) |
| Politique de sécurité du contenu | `nelmio/security-bundle` v3.9.0 | En-tête CSP par nonce (fonction Twig `csp_nonce()`), **bloquante** (`enforce`) dans tous les environnements (ADR 0008, 0009 § 2). Les autres options du bundle sont désactivées : nginx pose les autres en-têtes | En place (étapes 12 et 13) |
| Son des pianos | Web Audio (API du navigateur), aucune dépendance | Synthèse d'un accord égrené et d'une note tenue, sans fichier audio (`assets/audio/piano.js`) | En place |
| Vérification d'email | `symfonycasts/verify-email-bundle` v1.18.0 | Lien signé de confirmation de l'adresse | En place (étape 7) |
| Mot de passe oublié | `symfonycasts/reset-password-bundle` v1.26.1 | Demande et réinitialisation (entité `ResetPasswordRequest`) | En place (étape 7) |
| Symfony UID | `symfony/uid` v7.4.21 | Identifiants `UuidV7` | En place (dans les 6 entités) |
| Fixtures | `doctrine/doctrine-fixtures-bundle` 4.3.1 (dev/test) | Chargement des données de démo | En place (`AppFixtures` charge `AppStory`) |
| Foundry | `zenstruck/foundry` v2.17.1 (dev/test) | Factories et stories de démo | En place (4 factories : `CategoryFactory`, `ProductFactory`, `UserFactory`, `OrderFactory` ; `AppStory`) |
| PHPUnit | `phpunit/phpunit` ^13.4 (dev) | Tests | En place (554 tests au 2026-12-04, selon `.claude/MEMORY.md` : unitaires, intégration, architecture, fonctionnels ; base `app_test`) |

L'authentification (étape 7) est configurée dans `config/packages/security.yaml` : fournisseur Doctrine sur `User` par email, `form_login`, déconnexion, « se souvenir de moi », contrôle d'accès par rôle (détail en §6.5).

Version du noyau : `bin/console about` affiche Symfony **7.4.25**, la version de `symfony/http-kernel`. Les autres composants peuvent avoir un numéro de correctif différent (`framework-bundle` v7.4.24) : c'est normal.

## 4. Organisation du code

### Ce qui existe

| Chemin | Contenu | État |
|--------|---------|------|
| `src/Kernel.php` | Noyau Symfony | En place |
| `src/Controller/CatalogueController.php` | Catalogue public : `app_catalogue` (`/`, liste paginée des produits actifs, tri par nom, filtre `?categorie=<slug>` à l'étape 15) et `app_piano_detail` (`/piano/{uuid}`, 404 si inactif) | En place (étapes 6 et 15) |
| `src/Dto/CatalogueQuery.php` | DTO `readonly` validé des paramètres `page` et `categorie` (slug, `#[MapQueryString]`) | En place (étapes 6 et 15) |
| `src/Twig/PriceExtension.php` | Filtre Twig `prix` : centimes → « 16 500,00 € », calcul entier, sans float | En place (étape 6) |
| `src/Service/CartService.php` | Panier en session (`RequestStack`, clé `panier`, contenu `[uuid => int]`), empreinte `getEmpreinte()`, voir §6.1 | En place (étapes 8 et 9) |
| `src/Cart/CartLine.php` | Ligne de panier calculée à la lecture (`product`, `quantity`, `lineTotalInCents`), `final readonly` | En place (étape 8) |
| `src/Exception/PanierException.php` | Opération de panier refusée (produit indisponible, quantité invalide), message affichable tel quel | En place (étape 8) |
| `src/Controller/CartController.php` | Page `/panier` (`app_panier`, GET) : rend le gabarit qui contient `CartLiveComponent` | En place (étape 8) |
| `src/Twig/Components/` | `AddToCartButtonComponent` (fiche piano), `CartLiveComponent` (page panier), `CartCounterComponent` (en-tête), tous `#[AsLiveComponent]` | En place (étape 8) |
| `templates/components/` | Gabarits des composants : `AddToCartButtonComponent`, `CartLiveComponent`, `CartCounterComponent` | En place (étape 8) |
| `templates/panier/index.html.twig` | Page `/panier` : titre et `<twig:CartLiveComponent />` | En place (étape 8) |
| `src/Controller/CheckoutController.php` | Passage de commande : `app_commande` (GET `/commande`, récapitulatif) et `app_commande_valider` (POST `/commande/valider`, CSRF, redirection 303) | En place (étape 9) |
| `src/Controller/AccountOrderController.php` | Historique `app_compte_commandes` (GET `/compte/commandes`, paginé) et détail `app_compte_commande` (GET `/compte/commandes/{id}`, 404 si non propriétaire) | En place (étape 9) |
| `src/Controller/AccountController.php` | Page « Mon compte » `app_compte` (`/compte`, ROLE_USER, 5 dernières commandes) et renvoi de l'email de vérification `app_compte_renvoyer_verification` (POST) | En place (étapes 7 et 9) |
| `src/Service/CheckoutService.php` | Transforme le panier en commande « en attente de paiement » (`passerCommande()`), voir §6.2 | En place (étape 9) |
| `src/Workflow/OrderTransition.php` | Noms des transitions du workflow (`CHECKOUT`, `PAY`, `CANCEL`, `SHIP`, `REFUND`), classe `final` de constantes | En place (étape 9) |
| `src/EventSubscriber/OrderCheckoutGuardSubscriber.php` | Garde de la transition `checkout` : refus d'une commande sans ligne (`workflow.order_process.guard.checkout`) | En place (étape 9) |
| `src/Security/Voter/OrderVoter.php` | Attributs `ORDER_VIEW` (commande visible par sa propriétaire) et `ORDER_PAY` (propriétaire et commande en `pending_payment`) | En place (étapes 9 et 10) |
| `src/Controller/FakePaymentController.php` | Passerelle simulée : `app_paiement` (GET `/paiement/{id}`), `app_paiement_succes`, `app_paiement_echec`, `app_paiement_abandon` (POST). Contrôleur maigre, voir §6.3 | En place (étape 10) |
| `src/Payment/PaymentGatewayInterface.php` | Contrat de la passerelle (`startPayment()`, renvoie l'URL de la page de paiement) : les contrôleurs n'en connaissent que lui | En place (étapes 10 et 17) |
| `src/Payment/FakePaymentGateway.php` | Passerelle simulée : `startPayment()` renvoie la route `app_paiement`, `refund()` renvoie une référence `SIMU-RB-…` sans mouvement d'argent. N'est plus l'alias de l'interface (voir `PasserelleDePaiement`) | En place (étapes 10, 16 et 17) |
| `src/Payment/PasserelleDePaiement.php` | Passerelle composite, alias de `PaymentGatewayInterface` (`#[AsAlias]`) : `startPayment()` selon `PAYMENT_GATEWAY`, `refund()` selon la passerelle qui a encaissé ; liste blanche des redirections (`app.paiement.hotes_autorises`) | En place (étape 17) |
| `src/Payment/Passerelle.php`, `src/Payment/PaiementAutorise.php` | Enum `fake` / `stripe` ; paiement autorisé (passerelle, référence, montant en centimes) | En place (étape 17) |
| `src/Payment/Stripe/` | `StripePaymentGateway` (session Checkout, capture, remboursement), `StripeApi` (adaptateur de l'API sur `HttpClient`), `TraitementEvenementStripe` (événements du webhook), `ReconciliationRetourStripe` (page de retour) | En place (étape 17) |
| `src/Webhook/` | `StripeRequestParser` (signature, tolérance, mode test, minimisation de la charge utile) ; `LimiteurWebhookSubscriber` (120 requêtes par minute et par IP) ; route `/webhook/stripe` | En place (étape 17) |
| `src/Controller/CommandePaiementController.php` | `app_commande_payer` (POST « Payer »), `app_commande_paiement_termine` (retour de Stripe), `app_commande_paiement_interrompu` (abandon) | En place (étape 17) |
| `src/Legal/UsageDeStripe.php` | Dit si les pages légales parlent de Stripe : passerelle Stripe active, ou au moins une commande payée par Stripe (requête gardée 300 s en cache). Global Twig `usage_stripe` | En place (étape 17) |
| `src/Routing/PasserelleSimulee.php` | Condition de routage `passerelle_simulee` : les routes du paiement n'existent que si `PAYMENT_GATEWAY=fake` (404 sinon) | En place (étape 10) |
| `src/Workflow/OrderTransitioner.php` | Point d'entrée unique pour changer l'état d'une commande après sa création : transaction et verrou pessimiste, voir §6.3 | En place (étape 10) |
| `src/Workflow/OrderContext.php` | Clé de contexte `sans_effets` : pose un état sans décrément de stock ni email (fabriques de démo) | En place (étape 10) |
| `src/Service/OrderPaymentService.php` | Règle du paiement réussi : transition `pay`, ou annulation si le stock manque (`PaymentOutcome`) | En place (étape 10) |
| `src/Service/OrderConfirmationMailer.php` | Email de confirmation de commande (lignes issues du snapshot, lien sur `DEFAULT_URI`) | En place (étape 10) |
| `src/EventSubscriber/OrderPaidSubscriber.php` | Effets de `workflow.order_process.completed.pay` : décrément du stock puis email | En place (étape 10) |
| `src/Enum/PaymentOutcome.php`, `src/Exception/StockInsuffisantException.php`, `src/Dto/ActionPaiementData.php` | Issue du paiement (`Paid`, `AlreadyProcessed`, `OutOfStock`), rupture de stock au décrément, DTO `readonly` du jeton CSRF des actions de paiement | En place (étape 10) |
| `templates/paiement/page.html.twig` | Page imitant une passerelle bancaire, trois formulaires POST (succès, échec, abandon) | En place (étape 10) |
| `src/Exception/CommandeException.php` | Validation de commande refusée (adresse non confirmée, panier vide ou modifié, plafond atteint), message affichable tel quel | En place (étape 9) |
| `src/Dto/ValidationCommandeData.php` | DTO `readonly` du formulaire de validation : `empreinte` (SHA-256, 64 caractères hexadécimaux) et `_token` | En place (étape 9) |
| `src/Dto/HistoriqueCommandesQuery.php` | DTO `readonly` validé du paramètre `page` de l'historique | En place (étape 9) |
| `src/Factory/OrderFactory.php` | Factory Foundry de commandes : lignes par `Order::addItem()`, états par le workflow (`enAttenteDePaiement()`, `payee()`, `expediee()`, `annulee()`, `remboursee()`) | En place (étape 9) |
| `src/Service/` | `RegistrationService` (inscription), `EmailVerifier` (email de confirmation signé), `PasswordResetService` (réinitialisation dans une transaction), `CartService`, `CheckoutService`, `OrderPaymentService` et `OrderConfirmationMailer` (paiement, étape 10) | En place (étapes 7 à 10) |
| `src/Form/` | `RegistrationFormType`, `PasswordResetRequestFormType`, `NewPasswordFormType` | En place (étape 7) |
| `src/Exception/EmailDejaUtiliseException.php` | Inscription concurrente sur un même email : affichée en erreur de formulaire (422) | En place (étape 7) |
| `config/packages/rate_limiter.yaml` | Limiteurs `inscription`, `mot_de_passe_oublie`, `verification_email` | En place (étape 7) |
| `config/packages/workflow.yaml` | Machine à états `order_process` (voir §6.2) | En place (étape 9) |
| `src/Entity/` | 6 entités : `Category`, `Order`, `OrderItem`, `Product`, `ResetPasswordRequest`, `User` | En place (étapes 4, 7 et 9) |
| `src/Repository/` | 5 repositories Doctrine : `CategoryRepository` (`findOneBySlug()` et `findAvecPianosActifs()`, étape 15), `OrderRepository` (`findForUserPaginated()` pour l'historique, `findLatestForUser()` pour « Mon compte », étape 9), `ProductRepository` (dont `findActiveByIds`, étape 8, et `findActivePaginated()` filtrable par catégorie, étape 15), `ResetPasswordRequestRepository`, `UserRepository`. Aucun pour `OrderItem` | En place (étapes 4, 7, 8 et 9) |
| `src/Enum/FormeDePiano.php` | `BackedEnum` `queue` (piano à queue) et `droit` (piano droit) : forme des pianos d'une catégorie, pilote l'image de démo et le son (ADR 0011) | En place (étape 15) |
| `src/Enum/OrderStatus.php` | `BackedEnum` des états de commande (`cart` à `refunded`), méthode `label()` en français pour l'affichage | En place (étapes 4 et 9) |
| `src/DataFixtures/AppFixtures.php`, `GardeEnvironnement.php` | Fixtures Doctrine (dev et test seulement) : `AppFixtures` charge `AppStory` ; `GardeEnvironnement` refuse tout autre environnement | En place |
| `src/Story/AppStory.php` | Story Foundry de démo (deux catégories, « Pianos à queue » et « Pianos droits », 24 pianos du catalogue `App\Demo\CatalogueDeDemo`, admin + 2 clients, 4 commandes de démo pour un client) | En place (étapes 5, 9 et 13) |
| `src/Demo/` | Démonstration, hors `DataFixtures` (dépendances GD et Vich seulement, donc présentes en production) : `CatalogueDeDemo` (deux catégories, 24 pianos : rangs 0 à 11 à queue, 12 à 23 droits ; prix en centimes `int`), `CategorieDeDemo`, `DessinCommun`, `DessinPianoDroit` (étape 15), `InstallateurDeDemo` (`app:demo:installer`, idempotent, sans compte), `ReinitialisationStockDeDemo` (remise à niveau des seuls pianos de démo), `ProductImageGenerator`, `PianoCamera`, `PianoCanvas` (images GD), `IdentifiantDeDemo` (UUIDv7 déterministes) | En place (étape 13, ADR 0009 § 7) |
| `src/Command/` | `app:demo:installer`, `app:demo:reinitialiser-stock` (cron horaire), `app:admin:creer <email> [--aleatoire]` (mot de passe saisi masqué, ou généré et affiché une fois), `app:comptes:purger-non-confirmes [--jours=7] [--dry-run]` (cron 4 h 30) | En place (étape 13) |
| `src/Service/QuotaDemoService.php`, `src/Exception/QuotaDemoDepasseException.php` | Quota de la démo : 3 exemplaires payés par compte sur 24 h glissantes (`customer_order.paid_at`), vérifié à la commande (`CheckoutService`) et au paiement (`OrderPaidSubscriber`, sous verrou du compte) | En place (étape 13) |
| `src/EventSubscriber/LimitesDeDemoSubscriber.php`, `NonIndexationDemoSubscriber.php` | Limites par compte (validation de commande et actions de paiement, réponse 429) ; en-tête `X-Robots-Tag: noindex, nofollow` | En place (étape 13) |
| `src/Service/EnvoyeurEmail.php` | Rend le corps d'un `TemplatedEmail` avant envoi : contexte vidé, aucune entité dans le message Messenger. Utilisé par tous les services d'email | En place (étape 13) |
| `src/Service/PurgeComptesNonConfirmes.php` | Suppression des comptes non confirmés depuis plus de N jours, hors comptes avec commande et hors administrateurs | En place (étape 13) |
| `src/Service/Admin/CreationAdministrateur.php`, `src/Exception/CreationAdministrateurException.php` | Création d'un compte administrateur (email vérifié, règles de mot de passe de l'inscription) pour `app:admin:creer` | En place (étape 13) |
| `src/Validator/MotDePasseRobuste.php` | Règles communes à tout mot de passe choisi (inscription, réinitialisation, création d'administrateur par `CreationAdministrateur`) | En place (étape 13) |
| `src/Log/MasqueJetonsProcessor.php` | Processeur Monolog (production) : masque les jetons dans les journaux (chaîne de requête, `token`, `signature`, segment `/reinitialiser/{token}`) | En place (étape 13) |
| `Dockerfile`, `.dockerignore`, `compose.prod.yaml`, `compose.prod-local.yaml`, `docker/php/entrypoint-prod.sh`, `docker/php/fpm/zz-prod.conf`, `docker/php/conf.d/prod.ini`, `docker/nginx/prod/` | Images et stack de préproduction (§ 2 et [vps-preprod.md](../devops/vps-preprod.md)) | En place (étape 13) |
| `scripts/` | Exploitation : `deployer.sh`, `sauvegarder.sh`, `restaurer.sh`, `test-fumee.sh`, `prod-local.sh`, `lib.sh`, `crontab.exemple`. ADR 0009 prévoyait `docker/prod/` : le dossier retenu est `scripts/` | En place (étape 13) |
| `templates/base.html.twig`, `templates/catalogue/`, `templates/bundles/TwigBundle/Exception/error404.html.twig` | Layout « Maison Clavier » (fr, messages flash, aucun CDN), pages liste et détail, page 404 | En place (étape 6) |
| `templates/commande/recapitulatif.html.twig` | Récapitulatif avant validation : lignes, total, formulaire POST (CSRF, empreinte) ; avis de confirmation d'adresse si elle manque | En place (étape 9) |
| `templates/account/commande.html.twig`, `commandes.html.twig`, `_orders_table.html.twig` | Détail d'une commande (lignes issues du snapshot, bloc « Paiement » si `pay` possible), historique paginé, tableau partagé avec « Mon compte » | En place (étape 9) |
| `assets/styles/app.css` | CSS maison : variables, mode sombre, grille responsive, focus visible | En place (étape 6) |
| `assets/` | `app.js`, `controllers/`, `styles/` | En place |
| `migrations/` | 6 migrations (la sixième, `Version20261213091552`, ajoute à `customer_order` les colonnes d'expédition, de remboursement et d'annulation, étape 16 ; la cinquième, `Version20261211103448`, ajoute `category.forme` et `category.slug`, étape 15 ; la troisième, `Version20261207091341`, ajoute `customer_order.paid_at`, étape 13 ; la quatrième, `Version20261210095330`, ajoute les colonnes de traduction et `customer_order.locale`, étape 14) : `Version20261202093723` (tables `app_user`, `category`, `customer_order`, `order_item`, `product`, `messenger_messages`, étape 4) ; `Version20261202105655` (colonne `app_user.is_verified` et table `reset_password_request`, étape 7) | En place (étapes 4, 7, 13, 14, 15 et 16) |
| `public/uploads/products/` | Dossier des images produits | En place |
| `src/Controller/Admin/` | Back-office EasyAdmin : `DashboardController` (`/admin`, compteurs), `ProductCrudController` (`/admin/pianos`), `CategoryCrudController` (`/admin/categories`), `OrderCrudController` (`/admin/commandes`), `UserCrudController` (`/admin/comptes`), trait `ActionAdminTrait` (jeton CSRF, délégation au service, redirection 303). Chaque classe porte `#[IsGranted('ROLE_ADMIN')]` | En place (étape 11) |
| `src/Service/Admin/` | `StockAdjuster` (ajustement atomique du stock), `AdministrationComptes` (rôles et email vérifié, dernier administrateur protégé), `ApercuRemboursement` (lignes remises en stock ou ignorées, affiché avant confirmation) | En place (étape 11) |
| `src/EventSubscriber/OrderRefundedSubscriber.php` | Effet de `workflow.order_process.completed.refund` : remise en stock si la commande était `paid` | En place (étape 11) |
| `src/EventSubscriber/OrderShippedSubscriber.php`, `OrderRefundGatewaySubscriber.php` | Transporteur et numéro de suivi posés sur `transition.ship` ; appel de `PaymentGatewayInterface::refund()` sur `transition.refund` (§ 6.10) | En place (étape 16) |
| `src/EventSubscriber/OrderStatusEmailSubscriber.php`, `src/Service/OrderStatusMailer.php`, `src/Service/AbstractOrderMailer.php` | Emails d'expédition, de remboursement et d'annulation (`completed.*`, priorité −10) ; code commun avec la confirmation de commande (§ 6.10) | En place (étape 16) |
| `src/Service/OrderRefundService.php`, `src/Payment/Remboursement.php`, `src/Exception/RemboursementRefuseException.php` | Remboursement d'une commande (`RefundOutcome`), résultat de la passerelle, refus de la passerelle | En place (étape 16) |
| `src/Expedition/` | `GenerateurNumeroSuivi` (interface) et `NumeroSuiviAleatoire` : numéros `PN-XXXX-XXXX-XXXX` | En place (étape 16) |
| `src/Enum/Transporteur.php`, `src/Enum/MotifAnnulation.php` | Transporteur fictif (`Pianissimo`) et motif d'annulation (`cliente`, `administration`, `rupture_de_stock`, `expiration`), libellés traduisibles | En place (étape 16) |
| `src/Controller/OrderCancelController.php`, `src/Dto/AnnulationCommandeData.php` | Annulation par la cliente d'une commande en attente de paiement (`app_commande_annuler`, POST) | En place (étape 16) |
| `src/Command/ExpirerCommandesCommand.php`, `ExpedierCommandesDeDemoCommand.php`, `PurgerEchecsMessengerCommand.php` | Commandes console de l'étape 16 (§ 6.10) | En place (étape 16) |
| `src/Log/MasqueDonneesPersonnellesProcessor.php` | Processeur Monolog (tous canaux) : exceptions réduites à leur classe, clés `email`, `token`, `user`… et adresses email masquées dans les journaux | En place (étape 16, audit court) |
| `src/Form/Admin/AjustementStockType.php`, `src/Form/Type/PrixEnEurosType.php`, `src/Form/DataTransformer/EurosEnCentimesTransformer.php` | Formulaire de variation de stock ; saisie du prix en euros, convertie en centimes entiers sans `float` | En place (étape 11) |
| `src/Dto/Admin/` | `ActionAdminData` (jeton CSRF des actions) et `AjustementStockData` (variation signée) | En place (étape 11) |
| `src/Enum/ResultatAdministrationCompte.php` | Issue d'une action sur un compte (effectuée, déjà dans cet état, email non vérifié, auto-rétrogradation, dernier administrateur) | En place (étape 11) |
| `templates/admin/` (`dashboard`, `confirmation`, `field/`), `templates/bundles/EasyAdminBundle/flash_messages.html.twig` | Tableau de bord, page de confirmation des actions sensibles, surcharge des messages flash (texte échappé) | En place (étape 11) |
| `src/Catalogue/VoixDePiano.php`, `src/Twig/VoixDePianoExtension.php` | Longueur du piano (cm) pour la synthèse sonore : première mention « NNN cm » de la description, bornée à 140-310 pour un piano à queue, 100-140 pour un piano droit (forme de la catégorie) ; à défaut, valeur stable dérivée de l'identifiant. Fonctions Twig `longueur_piano(product)` et `forme_piano(product)` | En place (étapes 12 et 15) |
| `assets/audio/piano.js` | Synthèse Web Audio : accord égrené au survol, note tenue du clavier, réverbération générée. Profil du piano droit (`forme` `droit` : déclin raccourci, harmoniques un peu plus présentes, étape 15). État « son » mémorisé (`localStorage`, clé `son`, coupé par défaut) et un seul `AudioContext` par page | En place (étape 12) |
| `assets/controllers/son_controller.js`, `piano_son_controller.js` | Bouton « son » de l'en-tête (`son`) ; arpège au survol ou au focus des cartes du catalogue (`piano-son`, rien si le son est coupé ou si le clavier de la page est actif) | En place (étape 12) |
| `assets/controllers/clavier_controller.js`, `templates/catalogue/_clavier.html.twig` | Clavier jouable de la page détail : 49 touches (Do 2 à Do 6), relié au clavier d'ordinateur par position physique (Maj = dièse, espace = pédale, Échap = arrêt), à la souris et au toucher | En place (étape 12) |
| `src/Demo/PianoCamera.php`, `PianoCanvas.php` | Scène 3D de démo : caméra en perspective (plongée légère, trois quarts) et surface de dessin GD qui projette polygones, segments et boîtes en cm. Déplacées de `DataFixtures` vers `Demo` à l'étape 13 | En place (étapes 12 et 13) |
| `src/Controller/RapportCspController.php`, `src/Csp/AssainisseurRapportCsp.php` | Route `POST /csp-rapport` (`app_rapport_csp`) : 204, 413 au-delà de 8 Kio, limite de 30 rapports par minute et par IP. Journal du canal `csp` (`var/log/csp.log` en dev), champs assainis (sans chaîne de requête, sans IP) | En place (étape 12) |
| `config/packages/nelmio_security.yaml` | Politique CSP de la section `enforce` (`Content-Security-Policy`, bloquante), voir ADR 0008 et 0009 § 2 ; `upgrade-insecure-requests` en `when@prod` seulement | En place (étapes 12 et 13) |
| `public/js/theme-init.js` | Script anti-flash du mode clair ou sombre, classique et synchrone, servi par nginx (remplace l'ancien script en ligne) | En place (étape 12) |
| `templates/emails/inscription_adresse_existante.*` | Email envoyé au titulaire d'une adresse quand quelqu'un tente de s'inscrire avec elle (§6.5) | En place (étape 12) |
| `tests/` | `Architecture/` (règles de commande, règle CSP : aucun `style=` hors emails, aucune feuille importée depuis JavaScript), `Unit/Entity/`, `Unit/Enum/`, `Unit/Security/`, `Unit/Service/`, `Unit/Twig/`, `Integration/` (story, chargement différé, `refresh()`, inscription concurrente, `CartService`, `CheckoutService`, workflow `order_process` : `Integration/Workflow/`), `Functional/` (catalogue, panier, sécurité, commandes : `Functional/Commande/`) ; base de test `app_test` | En place |
| `tests/Unit/Entity/` | Tests unitaires des entités (`CategoryTest`, `OrderTest`, `OrderItemTest`, `ProductTest`, `UserTest`) | En place (étapes 4 et 9) |

### Identité visuelle (en place, étapes 6 et 8, design épuré du 2026-12-03)

- **En-tête** (`templates/base.html.twig`, `assets/styles/app.css`) : barre fine (`.fallboard`) avec le nom de la maison, la navigation, le bouton « son » et le bouton de mode, puis une fine bande de clavier décorative.
- **Modes clair et sombre** : le mode du système s'applique par défaut ; le bouton lune/soleil pose `data-theme` sur `<html>` et mémorise le choix (`localStorage`, clé `theme`, `assets/controllers/theme_controller.js`). `public/js/theme-init.js` applique ce choix avant l'affichage. Les couleurs passent par `light-dark()`.
- **Style** : coins arrondis (variables `--radius-*`), boutons en pilule. Palatino pour les titres et les prix, police système pour le texte. Pas de police distante.
- **Images de démo** : piano à queue en perspective (trois quarts, couvercle relevé), dessiné avec GD par `ProductImageGenerator` (`src/Demo/`), sans texte ni téléchargement. Piano droit dans le même style, couvercle fermé, dessiné par `DessinPianoDroit` (étape 15).

### Dossiers : statut des propositions

Le nom du namespace `App\Service\CartService`, les enums `App\Enum\OrderStatus` et les composants `App\Twig\Components` sont imposés par `CLAUDE.md`. Les autres noms de dossiers (`src/Dto`, `src/Payment`, `src/Workflow`) sont des **propositions** ; elles sont désormais en place et ne figent rien d'autre.

| Chemin | Contenu | Source | État |
|--------|---------|--------|------|
| `src/Dto/` | DTOs `readonly` validés : `RegistrationData`, `PasswordResetRequestData`, `NewPasswordData` (étape 7), `CatalogueQuery` (étape 6), `ValidationCommandeData` et `HistoriqueCommandesQuery` (étape 9), `ActionPaiementData` (étape 10). Autres DTOs à venir (`MapRequestPayload`, `MapQueryString`, `MapEntity`) | Proposition (`CLAUDE.md` §5.2) | En place (étapes 6, 7, 9 et 10) ; autres à venir |
| `src/Payment/` | `PaymentGatewayInterface`, `PasserelleDePaiement`, `FakePaymentGateway` et `Stripe/` | Proposition (`CLAUDE.md` §4.4) | En place (étapes 10 et 17) |
| `src/Workflow/` | `OrderTransitioner` (étape 10), `OrderTransition` (étape 9), `OrderContext` (étape 10) | ADR 0006 | En place (étapes 9 et 10) |
| `src/EventSubscriber/` | Garde `checkout` (`OrderCheckoutGuardSubscriber`, étape 9) et effets de `completed.pay` (`OrderPaidSubscriber`, étape 10) | `CLAUDE.md` §4.3 | En place (étapes 9 et 10) |
| `src/Factory/` | `CategoryFactory`, `ProductFactory`, `UserFactory` et `OrderFactory` | Convention Foundry | En place (étapes 5 et 9) |
| `templates/components/` | Gabarits des composants anonymes (répertoire configuré dans `twig_component.yaml`) | `config/packages/twig_component.yaml` | En place (étape 8) |

Rien de ce tableau n'est en attente. Le paiement Stripe en mode test est en place (étape 17, §6.3b) ; un paiement réel n'est pas prévu.

## 5. Modèle de données

Résumé. Le schéma détaillé (colonnes, types SQL, index, relations, `onDelete`) est dans [database-schema.md](database-schema.md). Les décisions associées sont dans [decisions/](decisions/).

| Entité (table) | Identifiant | Points clés | État |
|----------------|-------------|-------------|------|
| `Product` (`product`) | UUIDv7 | Nom, prix en centimes, `imageFilename` `VARCHAR(255)`, stock (décrémenté au paiement, étape 10 ; remis en stock au remboursement et ajusté par le back-office, étape 11 ; colonne `updatable: false`, voir `database-schema.md`), `active` (retrait sans suppression, ADR 0004), catégorie obligatoire. Noms et descriptions en anglais et japonais, facultatifs, repli sur le français (étape 14). Pas de champs supplémentaires prévus (décision du 2026-12-02) | En place (étapes 4 et 14) |
| `Order` (`customer_order`) | UUIDv7 | Statut géré par le workflow (ADR 0002), total en centimes (somme des lignes, recalculée par `addItem()`), compte client obligatoire pour commander (décision du 2026-12-02). Pas d'adresse de livraison pour l'instant. Créée à l'état `cart` puis passée à `pending_payment` dans la même transaction (ADR 0006). Date de paiement `paid_at`, posée au passage à `paid` (quota de la démo). Expédition, remboursement et annulation (étape 16, ADR 0012) : `shippedAt`, `carrier`, `trackingNumber` (unique), `refundedAt`, `refundReference`, `cancelledAt`, `cancellationReason`, posés par le workflow, sans setter. Langue de la commande `locale` (étape 14) : snapshot et emails. Passerelle et référence de paiement `payment_gateway` et `payment_reference` (unique), posées au passage à `paid` (étape 17, ADR 0013) | En place (étapes 4, 9, 13, 14, 16 et 17) |
| `OrderItem` (`order_item`) | UUIDv7 (ADR 0001) | Snapshot immuable (ADR 0003) : `productName`, `productImage`, `unitPriceInCents` copiés au moment de l'achat. Créé seulement par `Order::addItem()` | En place (étapes 4 et 9) |
| `User` (`app_user`) | UUIDv7 | Email unique (identifiant de connexion), rôles `ROLE_USER` / `ROLE_ADMIN`, hash du mot de passe, `isVerified` (confirmation de l'email) | En place (étapes 4 et 7) |
| `ResetPasswordRequest` (`reset_password_request`) | UUIDv7 | Demande de réinitialisation : sélecteur et jeton haché, expiration, compte lié (`CASCADE`) | En place (étape 7) |
| `Category` (`category`) | UUIDv7 (ADR 0001) | Nom français unique, gérée dans le back-office (ADR 0004) ; noms anglais et japonais facultatifs (étape 14) ; `slug` unique, adresse du filtre, et `forme` (`queue` ou `droit`) (étape 15) | En place (étapes 4, 14 et 15) |

Règles transverses :

- **Identifiants** : UUIDv7 (`Symfony\Component\Uid\UuidV7`) avec le type Doctrine `uuid` pour toutes les entités, créés dans le constructeur, propriété `private Uuid $id` sans `readonly` ni setter (ADR 0001 amendée). La référence d'une commande affichée à la cliente est son UUID complet (aucune colonne supplémentaire, décision du 2026-12-02).
- **Montants** : entiers en centimes (`int`, ex. `1999` pour 19,99 €). Le type `float` est **interdit** pour les prix, taxes et totaux.
- **Images** : seul le nom de fichier est stocké en base (`imageFilename`, `VARCHAR(255)`). Pas de `BLOB`. Les fichiers sont dans `public/uploads/products/`.
- **Snapshot** : `OrderItem` est une archive immuable, qui copie le nom, l'image et le prix unitaire au moment de l'achat (CLAUDE.md §4.1).
- **Dates** : `\DateTimeImmutable` fournies par `Clock::get()->now()` (`symfony/clock`).

Configuration déjà en place pour ce modèle :

- `config/packages/doctrine.yaml` : mapping par attributs dans `src/Entity`, préfixe `App\Entity`, `underscore` comme naming strategy.
- `config/packages/vich_uploader.yaml` : mapping `products`, `uri_prefix: /uploads/products`, `SmartUniqueNamer`, `inject_on_load: false`. Suppression des fichiers **désactivée** à la mise à jour et à la suppression de l'entité (`delete_on_update: false`, `delete_on_remove: false`) : les commandes passées gardent le nom de leur image (ADR 0006). Des fichiers orphelins sont acceptés dans ce sandbox.

## 6. Flux principaux

### 6.1 Panier (en place, étape 8)

**Stockage** (`App\Service\CartService`) :

- Le panier est en session (`RequestStack::getSession()`), sous la clé `panier`, au format `[uuid RFC 4122 => quantité (int)]`. Aucune autre donnée n'est stockée.
- Quantités plafonnées au stock à l'ajout, à la modification et à la lecture.
- À chaque lecture (`getLines()`), les produits inconnus ou inactifs sont retirés, et les quantités ramenées au stock. Les produits sont chargés en une seule requête (`ProductRepository::findActiveByIds`). La session n'est réécrite que si le contenu a changé.
- Les lignes (`App\Cart\CartLine` : produit, quantité, total de ligne) sont calculées à la lecture. Les montants restent des `int` en centimes.
- Une lecture ne démarre jamais de session pour un visiteur qui n'en a pas : pas de cookie inutile. Un panier vide ne crée pas de session.
- Refus (produit inactif ou en rupture, quantité inférieure à 1) : `App\Exception\PanierException`, dont le message est affiché tel quel.
- **Empreinte** (`getEmpreinte()`, étape 9) : SHA-256 des triplets `uuid:quantité:prixEnCentimes`, triés par uuid. Elle sert à vérifier, au moment de la validation, que la cliente commande exactement ce qu'elle a vu.
- Choix de l'utilisatrice : le panier est **ouvert à tout visiteur** ; le compte n'est exigé qu'à la validation de la commande (étape 9).
- Connexion : la session est migrée (stratégie `migrate`, valeur par défaut de Symfony non surchargée), donc le panier est conservé. Déconnexion : la session est invalidée (comportement par défaut du pare-feu), donc le panier est perdu.

**Composants Live** (`src/Twig/Components/`, tous `#[AsLiveComponent]`) :

| Composant | Où | Rôle |
|-----------|----|------|
| `AddToCartButtonComponent` | fiche piano (`/piano/{uuid}`) | Bouton « Ajouter au panier » (`#[LiveAction] add`), message de retour |
| `CartLiveComponent` | page `/panier` (`app_panier`, `CartController`) | Lignes, incrémentation, décrémentation, retrait (`#[LiveAction]`), sous-total |
| `CartCounterComponent` | en-tête (`base.html.twig`) | Nombre d'articles, rafraîchi par `#[LiveListener('panier:modifie')]` |

- Les composants communiquent par l'événement Live **`panier:modifie`** : `AddToCartButtonComponent` et `CartLiveComponent` l'émettent après chaque modification réussie ; `CartCounterComponent` l'écoute.
- L'ajout et la modification passent uniquement par les composants Live.
- **Aucun `fetch()` ou AJAX manuel** en JavaScript.

### 6.2 Cycle de commande (workflow `order_process`, en place, étape 9)

Machine à états `state_machine` nommée `order_process` (`config/packages/workflow.yaml`), avec `App\Enum\OrderStatus` comme `BackedEnum`. Le statut n'est **jamais** modifié directement (`$order->setStatus(...)` est interdit) : seules les transitions sont autorisées. Les places sont les valeurs de l'enum (`'App\Enum\OrderStatus::*'`), l'état initial est `cart`, et `supports` cible `App\Entity\Order`. L'historique des transitions (`audit_trail`) n'est activé qu'en debug (`%kernel.debug%`).

**Transitions** (constantes de `App\Workflow\OrderTransition`) :

| Transition | De | Vers | Utilisée à | Remarque |
|------------|----|------|------------|----------|
| `checkout` | `cart` | `pending_payment` | étape 9 (validation du panier, `CheckoutService`) | Garde : refus d'une commande sans ligne (`OrderCheckoutGuardSubscriber`) |
| `pay` | `pending_payment` | `paid` | étape 10 (paiement factice, « Simuler succès ») ; étape 17 (Stripe : capture après webhook ou réconciliation, §6.3b) | Déclenche `completed.pay` : décrément du stock, email (§6.3) |
| `cancel` | `pending_payment` | `cancelled` | étape 10 (« Simuler abandon », ou rupture de stock au `pay`) ; étape 11 (bouton « Annuler » du back-office) ; étape 16 (annulation par la cliente depuis « Mon compte », expiration après 24 h) | Motif obligatoire (`MotifAnnulation`) ; email à la cliente sauf si elle annule elle-même (§ 6.10) |
| `ship` | `paid` | `shipped` | étape 11 (bouton « Expédier » du back-office, §6.6) ; étape 16 (commande console de démo) | Transporteur et numéro de suivi posés par le workflow ; email d'expédition (§ 6.10) |
| `refund` | `paid`, `shipped` | `refunded` | étape 11 (bouton « Rembourser », §6.6) | Remise en stock si la commande était `paid` (`OrderRefundedSubscriber`). Remboursement total par `PaymentGatewayInterface::refund()` (étape 16) ; passerelle simulée : aucun mouvement d'argent |

Aucune garde de sécurité dans le workflow : le contrôle d'accès se fait aux points d'entrée (voter, `access_control`). Les noms de transitions sont en anglais ; `pay` est imposé par le nom de l'événement `workflow.order_process.completed.pay` de `CLAUDE.md`.

```mermaid
stateDiagram-v2
    [*] --> cart
    cart --> pending_payment : checkout
    pending_payment --> paid : pay
    pending_payment --> cancelled : cancel
    paid --> shipped : ship
    paid --> refunded : refund
    shipped --> refunded : refund
```

Le graphe réel est vérifiable avec `docker compose exec php php bin/console workflow:dump order_process`. Le test `tests/Integration/Workflow/DefinitionOrderProcessTest.php` contrôle les places, l'état initial, les départs et arrivées des transitions et leur cohérence avec les constantes ; `TransitionsOrderProcessTest.php` joue les transitions autorisées et refusées.

**Persistance de l'état (ADR 0002)** :

- Colonne `status` de `Order` en enum (`VARCHAR(32)`, index `IDX_CUSTOMER_ORDER_STATUS`).
- Accès par le `MethodMarkingStore` natif (propriété `marking`) : `Order` expose `getMarking(): OrderStatus` et `setMarking(OrderStatus $marking, array $context = [])`, cette dernière `@internal` et réservée au workflow. Il n'existe pas de `setStatus()`. Le test `tests/Architecture/RegleCommandeTest.php` interdit tout appel direct à `->setMarking(` hors de `Order` et tout `->setStatus(` dans `src/`.
- Le constructeur de `Order` fixe `OrderStatus::Cart`. L'état `cart` n'est jamais écrit en base : la commande n'est persistée qu'à la validation, dans une seule transaction avec la transition `checkout`. Le panier reste en session tant qu'il n'est pas validé.

**Validation du panier** (`App\Service\CheckoutService::passerCommande(User $user, string $empreinte): Order`, ADR 0006 §2) :

1. Contrôles hors transaction, dans cet ordre (échec : `CommandeException`, panier conservé) :
   - l'adresse email doit être confirmée (`User::isVerified()`) : **une adresse non confirmée bloque la commande** (choix de l'utilisatrice). Le récapitulatif reste visible avec un lien vers « Mon compte » ;
   - le panier ne doit pas être vide (`getLines()` retire déjà les produits inactifs et ramène les quantités au stock) ;
   - l'empreinte renvoyée par le formulaire doit être égale à `getEmpreinte()` (comparaison `hash_equals()`) : un prix modifié, un produit retiré ou un stock baissé entre l'affichage et la validation refusent la commande ;
   - le total ne doit pas dépasser 2 147 483 647 centimes (plafond de la colonne `INT`).
2. Transaction (`EntityManagerInterface::wrapInTransaction()`) : `new Order($user)`, `addItem()` pour chaque ligne (snapshot et totaux calculés par l'entité), `persist()`, puis `apply(CHECKOUT)` du workflow. Le flush et le commit sont faits par `wrapInTransaction()`.
3. Après la validation seulement : `CartService::clear()`.

Le checkout **ne modifie pas le stock** : le décrément a lieu au paiement (étape 10).

**Parcours et contrôle d'accès** :

| Méthode | Chemin | Nom | Contrôleur | Accès |
|---------|--------|-----|------------|-------|
| GET | `/commande` | `app_commande` | `CheckoutController::recapitulatif` | `ROLE_USER` (`access_control ^/commande`) ; panier vide : redirection vers `/panier` |
| POST | `/commande/valider` | `app_commande_valider` | `CheckoutController::valider` | `ROLE_USER`, CSRF `commande_valider`, DTO `ValidationCommandeData` (`#[MapRequestPayload]`, champ `empreinte`) ; succès : redirection 303 vers le détail de la commande |
| GET | `/compte/commandes` | `app_compte_commandes` | `AccountOrderController::liste` | `ROLE_USER` (`^/compte`), commandes de l'utilisatrice, plus récentes d'abord (`id` décroissant), 10 par page, `page` validé par `HistoriqueCommandesQuery` ; page hors bornes : 404 |
| GET | `/compte/commandes/{id}` | `app_compte_commande` | `AccountOrderController::detail` | `#[MapEntity]` + `#[IsGranted(OrderVoter::VIEW, statusCode: 404)]` |

- **Voter** `App\Security\Voter\OrderVoter`, attribut `ORDER_VIEW` : accordé seulement si `order.user.id` égale l'identifiant de l'utilisatrice connectée (`Uuid::equals()`). Refus traduit en **404** : une commande d'autrui n'est jamais révélée. L'administration consulte les commandes dans le back-office (§6.6, étape 11), qui ne passe pas par ce voter.
- **Historique** : `OrderRepository::findForUserPaginated()`. Le tri sur l'identifiant UUIDv7 suit l'ordre chronologique, sans index supplémentaire. « Mon compte » affiche les 5 dernières commandes (`findLatestForUser()`) et un lien vers la liste complète.
- **Détail** : les lignes sont affichées **uniquement** à partir des colonnes snapshot (`productName`, `productImage`, `unitPriceInCents`), le catalogue ayant pu changer. Le statut s'affiche par `OrderStatus::label()` (libellés français, remplacés par la traduction plus tard).
- **Bloc « Paiement » (étape 10)** : après validation, la cliente est redirigée vers le détail de sa commande. Si la cliente a le droit `ORDER_PAY`, ce détail affiche un bloc « Paiement » avec un lien « Payer » vers la page de paiement, dont l'URL vient de `PaymentGatewayInterface::startPayment()`.

**Concurrence (en place pour le checkout et le paiement)** :

- Double soumission de « Valider » : le verrou de session natif de PHP sérialise les deux requêtes ; la seconde lit un panier déjà vidé et est redirigée vers l'historique avec le message « Votre commande a déjà été enregistrée ». La préproduction garde les sessions en fichiers (`var/share/sessions`, verrou natif de PHP) : même protection, sans Redis. Sans verrou de session, une seconde commande `pending_payment` pourrait apparaître, sans conséquence faute de réservation (ADR 0006).
- Stock au paiement (étape 10, en place) : décrément atomique `UPDATE product SET stock = stock - :q WHERE id = :id AND active = 1 AND stock >= :q`, sans réservation au checkout. Une cliente peut donc voir sa commande annulée au paiement si quelqu'un a payé avant elle (§6.3).
- Transitions concurrentes sur une même commande (étape 10, en place) : verrou pessimiste (`refresh(..., PESSIMISTIC_WRITE)`) dans `OrderTransitioner` (§6.3).

**Choix de l'utilisatrice (tranchés le 2026-12-02, ADR 0006 §7)** :

- **Stock** : aucune réservation ; décrément au paiement (étape 10).
- **Adresse non confirmée** : bloque la validation de la commande.
- **Expiration** des commandes `pending_payment` : reportée à « Plus tard » à l'étape 9, puis faite à l'étape 16 (24 heures, § 6.10).
- **Commandes de démo** : créées dès l'étape 9 par le workflow (§6.2 ci-dessous).
- **Images** : `delete_on_update` et `delete_on_remove` à `false` (§5).
- **Référence** : UUID complet, aucune colonne.
- **Graphe** : `refund` depuis `paid` et `shipped` ; pas d'annulation par la cliente à l'étape 9 (l'abandon par la cliente est le bouton « Simuler abandon » de l'étape 10, §6.3).

**Commandes de démo** (`App\Story\AppStory`, `App\Factory\OrderFactory`) : quatre commandes pour `client1@example.com`, du plus ancien au plus récent : `shipped` (un quart de queue), `paid` (un quart de queue et deux petits crapauds), `cancelled`, `pending_payment`. `client2@example.com` n'en a aucune (historique vide). Chaque commande est construite par `Order::addItem()` et les états sont joués par le workflow. Les fabriques posent l'état avec le contexte `sans_effets` (`OrderContext::SANS_EFFETS`) : ni décrément du stock ni email, puisque les stocks de démo sont fixés par la story.

### 6.3 Paiement factice (en place, étape 10)

**Passerelle** :

- Le contrôleur ne dépend que de `PaymentGatewayInterface` (`startPayment(Order): string`, qui renvoie l'URL de la page de paiement). L'implémentation par défaut, `FakePaymentGateway`, est l'alias de l'interface.
- La variable `PAYMENT_GATEWAY` (`.env`, valeur `fake`) active la simulation. La condition de routage `passerelle_simulee` (`App\Routing\PasserelleSimulee`) rend les routes du paiement inexistantes (404) pour toute autre valeur. Une future passerelle changera l'alias et cette valeur.

**Routes** (`FakePaymentController`, contrôleur maigre, préfixe `/paiement/{id}`, identifiant UUID) :

| Méthode | Chemin | Nom | Action |
|---------|--------|-----|--------|
| GET | `/paiement/{id}` | `app_paiement` | Page imitant une passerelle bancaire (`#[IsGranted(ORDER_PAY)]`) |
| POST | `/paiement/{id}/succes` | `app_paiement_succes` | « Simuler succès » : `OrderPaymentService::payer()` |
| POST | `/paiement/{id}/echec` | `app_paiement_echec` | « Simuler échec » : aucune transition, message flash et retour sur la page de paiement |
| POST | `/paiement/{id}/abandon` | `app_paiement_abandon` | « Simuler abandon » : transition `cancel` via `OrderTransitioner`, motif `cliente` (aucun email) |

- Les trois actions POST ont un jeton CSRF propre à l'action et à la commande (`paiement_{action}_{uuid}`) et ne demandent que `ORDER_VIEW` : un double clic sur une commande déjà payée donne un message neutre, pas une 404.
- Accès : `access_control` `^/paiement` exige `IS_AUTHENTICATED_FULLY`, GET compris, pour revenir sur la page de paiement après reconnexion.

**Changement d'état** : `App\Workflow\OrderTransitioner` est le point d'entrée unique pour changer l'état d'une commande après sa création (ADR 0006 §3).

- Il ouvre une transaction (`wrapInTransaction()`), relit la commande avec un **verrou pessimiste** (`refresh(..., PESSIMISTIC_WRITE)`), puis n'applique la transition que si `can()` est vrai.
- Deux requêtes concurrentes (double clic, deux onglets) sont sérialisées : la seconde voit l'état déjà changé et répond « déjà traitée ». `completed.pay` n'est donc jamais émis deux fois, ni double décrément ni double email.
- Une exception d'un abonné annule la transaction ; l'EntityManager est alors fermé (voir `OrderPaymentService` ci-dessous).

**Effets de `workflow.order_process.completed.pay`** (`App\EventSubscriber\OrderPaidSubscriber`, dans la transaction) :

1. **Quota de la démo** (`verifierLeQuota`, priorité la plus haute) : 3 exemplaires payés par compte sur 24 h glissantes, revérifié sous verrou du compte (`FOR UPDATE`) ; dépassement : `QuotaDemoDepasseException`, aucun décrément (§ 6.7).
2. **Décrément du stock** (priorité 10) : une requête par ligne, `UPDATE product SET stock = stock - :q WHERE id = :id AND active = 1 AND stock >= :q`, lignes triées par produit pour éviter les interblocages. Un produit retiré du catalogue pendant l'attente n'est pas vendu. Si une ligne ne passe pas, `StockInsuffisantException` annule tout le paiement.
3. **Email de confirmation** (priorité -10) : `OrderConfirmationMailer`, lignes issues du snapshot, lien construit sur `DEFAULT_URI`. Un échec d'envoi est journalisé sans annuler le paiement. Le message est **inséré dans la file Messenger** dans la transaction du paiement : il n'est envoyé que si la transaction est validée, et le worker l'envoie ensuite (ADR 0009 § 6). En dev et en test, l'envoi est immédiat (`sync`).
4. `paid_at` : posé une fois au passage à `paid` (`Order::setMarking()`), sauf contexte `sans_effets` (commandes de démo) ; il sert au quota.
- Contexte `sans_effets` (`OrderContext::SANS_EFFETS`) : les fabriques de démo et de test passent cette clé, et l'abonné ne fait alors ni décrément ni envoi.

**Service** (`App\Service\OrderPaymentService::payer()`, renvoie `App\Enum\PaymentOutcome`) :

- `Paid` : transition `pay` appliquée.
- `AlreadyProcessed` : la commande n'est plus en attente de paiement.
- `OutOfStock` : `StockInsuffisantException` levée ; la transaction de `pay` est annulée, l'EntityManager est réinitialisé, puis la commande est annulée (`cancel`, motif `rupture_de_stock`, email d'annulation depuis l'étape 16) dans une nouvelle transaction. Si l'annulation n'est plus possible, le résultat est `AlreadyProcessed`, pas `OutOfStock`.

**Sécurité** :

- Voter `ORDER_PAY` (`App\Security\Voter\OrderVoter`) : accordé au propriétaire seulement, et seulement si la commande est en `pending_payment`. Refus en 404 sur la page de paiement et sur les actions.
- Le workflow reste l'arbitre final : `OrderTransitioner` revérifie `can()` sous verrou.

**Évolution prévue** (« Plus tard », non implémenté) :

- Passerelle réelle (clés `live`) : non prévue ; les clés `live` sont refusées (§6.3b).
- Envoi d'email asynchrone : **en place** pour la préproduction (étape 13, § 6.5).

### 6.3b Paiement Stripe en mode test (en place, étape 17, ADR 0013)

Activé par `PAYMENT_GATEWAY=stripe` (`.env.local` en dev, `deploiement.env` en préproduction). `fake` reste la valeur par défaut partout. **Mode test seulement** : `StripeApi` refuse toute clé qui n'est pas `sk_test_` ou `rk_test_`, le parseur du webhook rejette `livemode: true`, et l'entrypoint de production refuse de démarrer sans clés de test (`docker/php/entrypoint-prod.sh`).

**Passerelle** : `PaymentGatewayInterface` a pour alias `PasserelleDePaiement`. `startPayment()` délègue à la passerelle active ; `refund()` délègue à la passerelle qui a encaissé (`customer_order.payment_gateway`, vide = simulée). Une commande payée en simulation reste donc remboursée en simulation après une bascule vers Stripe. Toute URL de redirection est validée par une liste blanche (`app.paiement.hotes_autorises` : `checkout.stripe.com`, ou chemin relatif) : point B4 fermé.

**Flux** :

1. **Démarrage** : le bouton « Payer » du détail de commande envoie un POST (`app_commande_payer`, jeton CSRF, quota de démonstration, limiteur `paiement_demarrage` : 20 par heure et par compte). `StripePaymentGateway::startPayment()` crée une session Checkout en mode `payment` avec **capture manuelle**, des lignes issues du snapshot `OrderItem` dans la langue de la commande, `metadata[commande]` (UUID), une validité de 1 heure et **sans l'email de la cliente**. Réponse 303 vers `checkout.stripe.com`.
2. **Retour** : `success_url` mène à `GET /commande/{id}/paiement-termine`. Si la commande attend encore son paiement, la session est relue par l'API et le même traitement que le webhook est appliqué (limiteur `paiement_retour` : 10 par minute et par compte). `cancel_url` mène à `paiement-interrompu` : message, aucune transition.
3. **Webhook** : `POST /webhook/stripe` (hors préfixe de langue, pare-feu `webhook` sans session ni cookie, limiteur `webhook_stripe`). `StripeRequestParser` vérifie la signature `Stripe-Signature` (HMAC-SHA256, tolérance de 300 s) et ne garde qu'un sous-ensemble de la charge utile (jamais l'email ni le nom). Le `RemoteEvent` est consommé par `TraitementEvenementStripe` (`#[AsRemoteEventConsumer('stripe')]`) : asynchrone en préproduction (transport `async` du worker), synchrone en dev et en test.
4. **Événements écoutés** :
   - `checkout.session.completed` : relecture du PaymentIntent par l'API, contrôle de la devise, du montant et de la métadonnée, puis `OrderPaymentService::payer()` (transition `pay` sous verrou). L'écouteur de capture de `completed.pay` (priorité 0 : après le quota et le stock, avant l'email) capture le montant. Si la commande n'est plus payable (annulée, expirée, rupture, quota, autre session), l'autorisation est libérée : aucun débit. Un PaymentIntent déjà encaissé sur une commande non payable est remboursé automatiquement (journal `critical` si ce remboursement échoue) ;
   - `checkout.session.expired` : journal `info` seulement, la commande reste payable jusqu'à 24 heures ;
   - `refund.failed`, ou `charge.refund.updated` et `refund.updated` de statut `failed` : journal `critical`, aucune transition.
5. **Remboursement** : `StripePaymentGateway::refund()` appelle `POST /v1/refunds` sur le paiement enregistré, pour le total, avec la clé `refund-<uuid de la commande>` et 3 essais au plus. Le statut `pending` est accepté ; tout autre statut, ou une issue incertaine, donne `RemboursementRefuseException` (transaction annulée, état inchangé).

**Client HTTP** : `HttpClient` de Symfony (client `stripe.client`, version d'API `Stripe-Version` épinglée à `2026-11-18.endive`, délai de 5 s par requête et 10 s au total), sans SDK. Seules les écritures portant une clé d'idempotence sont rejouées. En test, `StripeApi` est remplacée par une doublure : aucun appel réseau, ni en test ni en CI.

**CSP** : `form-action` est élargi à `checkout.stripe.com` (redirection après envoi d'un formulaire). Aucun script, cadre ni connexion tiers.

**Données conservées** : seuls les identifiants `pi_…` (`customer_order.payment_reference`, unique) et `re_…` (`customer_order.refund_reference`) sont enregistrés, avec la commande. L'identifiant de session `cs_…` n'est jamais enregistré : il n'apparaît que dans l'URL de retour, le temps de la réconciliation. L'email de la cliente n'est pas transmis à Stripe à la création de la session, et le webhook n'en garde ni l'email ni le nom. Les données saisies sur la page hébergée par Stripe relèvent de Stripe (voir les pages légales).

**Pages légales et bandeau** : le bandeau suit la passerelle active (`demo.bandeau_stripe` avec Stripe). Les pages légales (`templates/legal/`) ajoutent la mention de Stripe si `usage_stripe` (`App\Legal\UsageDeStripe`) est vrai : passerelle Stripe active, ou commande payée par Stripe existante (`existeAvecPasserelle()`, cache 300 s). Une commande Stripe reste donc mentionnée après un retour à `fake`, avec un délai de 5 minutes au plus.

Les deux points qui ne peuvent se vérifier qu'avec le compte de test (valeur de `payment_status`, événements de remboursement) sont à confirmer au parcours manuel de l'utilisatrice (lot 4). Procédures : `docs/devops/docker-setup.md` (§ 8) et `docs/devops/vps-preprod.md` (§ 6.5).

### 6.4 Images et médias

- Upload : VichUploaderBundle écrit dans `public/uploads/products/` (namer `SmartUniqueNamer`). Les fichiers ne sont pas supprimés lors d'une modification ou d'une suppression de produit (§5).
- Miniatures : LiipImagineBundle lit dans `public/uploads/products/` et écrit dans `public/media/cache/` (filtres `product_thumb` 150×150, `product_card` 400×300 et `product_detail` 900×675). Ces fichiers sont servis par Nginx.

### 6.5 Authentification et sécurité (en place, étapes 7 et 9)

- **Connexion** : `form_login` sur `/connexion` avec CSRF, fournisseur `app_user_provider` (entité `User`, propriété `email`). Après connexion : retour sur la page demandée, sinon `/compte`.
- **Déconnexion** : en POST sur `/deconnexion`, avec CSRF ; redirection vers le catalogue.
- **« Se souvenir de moi »** : cookie de 30 jours, signé avec le mot de passe (invalide si le mot de passe change). Case à cocher, jamais forcée.
- **Limitation des essais** : `login_throttling`, 5 essais par 15 minutes (couple IP et identifiant).
- **Rôles** : `ROLE_ADMIN` hérite de `ROLE_USER`. Contrôle d'accès (`config/packages/security.yaml`, première règle qui correspond) : `^/admin` réservé à `ROLE_ADMIN` (back-office, étape 11), `^/compte` à `ROLE_USER`, `^/commande` et `^/paiement` à `IS_AUTHENTICATED_FULLY` (un cookie « se souvenir de moi » ne suffit pas pour commander ou payer). Le pare-feu `dev` ne couvre que le profiler et les assets.
- **Inscription** : `/inscription`. Un lien de confirmation signé est envoyé (`EmailVerifier`, `symfonycasts/verify-email-bundle`) ; le compte reste à `isVerified = false` jusqu'à la confirmation. Renvoi possible depuis `/compte`.
  - **Réponse neutre** : le message de succès est le même que l'adresse soit libre ou déjà prise. Si elle est prise, `RegistrationService` ne crée pas de compte et envoie à son titulaire l'email `inscription_adresse_existante` (tentative signalée, liens de connexion et de mot de passe oublié). Le temps de réponse est égalisé par un hachage factice.
  - Le DTO `RegistrationData` ne porte plus de `UniqueEntity` : la vérification d'unicité ne se fait pas dans le formulaire. Une inscription concurrente sur le même email (`EmailDejaUtiliseException`) reçoit le même traitement que l'adresse prise.
  - Chaque soumission valide ou non consomme le limiteur `inscription_tentatives` avant la validation ; seule une création valide consomme `inscription`.
- **Mot de passe oublié** : `/mot-de-passe-oublie` (`symfonycasts/reset-password-bundle`, entité `ResetPasswordRequest`). `PasswordResetService` réinitialise le mot de passe dans une transaction. La réponse est identique que l'email existe ou non (anti-énumération).
- **Accès aux commandes et au paiement** : voters `ORDER_VIEW` (§6.2) et `ORDER_PAY` (§6.3), refus en 404. Les formulaires d'action du paiement sont protégés par CSRF par action et par commande.
- **Limiteurs** (`config/packages/rate_limiter.yaml`), réponse HTTP 429 (sauf `rapport_csp` : 204) :

| Limiteur | Limite | Clé |
|----------|--------|-----|
| `inscription_tentatives` | 20 par heure | IP (chaque soumission, avant validation) |
| `inscription` | 5 par heure | IP (créations valides seulement) |
| `mot_de_passe_oublie` | 5 par 15 minutes | IP (quel que soit l'email) |
| `verification_email` | 3 par heure | Utilisateur |
| `rapport_csp` | 30 par minute | IP (au-delà : 204 sans journaliser) |
| `commande_validation` | 10 par heure (limite de la démo) | Compte (UUID de l'utilisateur) : `POST /commande/valider`, réponse 429 |
| `paiement_simule` | 20 par heure (limite de la démo) | Compte : succès, échec et abandon du paiement simulé, réponse 429 |

- **Hôtes approuvés** : `framework.trusted_hosts` lit `SYMFONY_TRUSTED_HOSTS` (`.env` ; en dev `^(localhost|127\.0\.0\.1)$`). Côté nginx, un `default_server` renvoie 444 (connexion fermée) hors hôtes attendus, `server_tokens off`, et `expose_php = Off` dans `docker/php/conf.d/dev.ini`.
- **Proxys de confiance** : `framework.trusted_proxies` lit `TRUSTED_PROXIES` (`.env`, vide en dev : l'IP cliente est `REMOTE_ADDR`). Ce paramètre dit à Symfony quels proxys peuvent fournir les en-têtes `X-Forwarded-*` (IP cliente des limiteurs, schéma). **Vide en préproduction aussi** : nginx parle FastCGI au client, aucun proxy HTTP ne se trouve devant Symfony (ADR 0009 § 2). À renseigner seulement si un proxy est ajouté, avec ses seules adresses.
- **En-têtes HTTP** : nginx (`docker/nginx/security-headers.conf`) pose `X-Frame-Options: DENY`, `Content-Security-Policy: frame-ancestors 'none'`, `X-Content-Type-Options: nosniff` et `Referrer-Policy: strict-origin-when-cross-origin`. En préproduction, `docker/nginx/prod/en-tetes.inc.template` ajoute `Strict-Transport-Security` (valeur de `NGINX_HSTS`), `Permissions-Policy`, `Cross-Origin-Opener-Policy` et `X-Robots-Tag: noindex, nofollow`.
- **Politique de contenu (CSP)** : Symfony (`nelmio/security-bundle`) pose `Content-Security-Policy` **bloquante** (ADR 0008, 0009 § 2). Le nonce change à chaque requête, d'où la pose par Symfony et non par nginx. La politique est `default-src 'none'`, `script-src 'self'` plus le nonce, `style-src 'self'` plus le nonce, `img-src 'self' data:`, `report-uri /csp-rapport`, sans `'unsafe-inline'` ni `data:` dans `script-src`. Un `<script>` en ligne ou un attribut `style=` non prévu est donc bloqué, dans tous les environnements. Les violations sont signalées à `POST /csp-rapport` (`RapportCspController`, canal `csp`, taille limitée à 8 Kio).- **Rapports CSP** : `POST /csp-rapport` (route publique, sans session ni CSRF) ; le corps est assaini par `AssainisseurRapportCsp` (chemin sans chaîne de requête, directive, ressource réduite à son origine, ligne) avant journalisation.
- **Étape 13 (en place)** : politique bloquante, `upgrade-insecure-requests` en production seulement, HSTS, `Permissions-Policy` et `Cross-Origin-Opener-Policy` en TLS (nginx). Pas de `style-src-attr` ni de repli `'unsafe-inline'` : aucune violation n'a été rapportée (ADR 0008 § 6).
- **Emails** : expéditeur `no-reply@maison-clavier.example` (`config/packages/mailer.yaml`), sujets « Maison Clavier — … ». Routage Messenger `sync` en dev et en test (envoi immédiat) ; `async` en production et préproduction, où le service `worker` consomme la file (`messenger:consume async`, arrêt propre sur `SIGTERM`). Le corps est rendu avant envoi (`EnvoyeurEmail`) : aucune entité dans le message. `DEFAULT_URI` (`http://localhost:8000` en dev, `https://<domaine>` en préproduction) sert aux URL hors requête HTTP. Messages en échec : table `failed` (`messenger:failed:show`). `default_locale: fr`.

### 6.6 Back-office EasyAdmin (en place, étape 11)

Décision : [ADR 0007](decisions/0007-back-office.md).

**Accès** : `http://localhost:8000/admin` (dev). `access_control` exige `ROLE_ADMIN` **et** `IS_AUTHENTICATED_FULLY` : une session ouverte par le seul cookie « se souvenir de moi » ne suffit pas, la connexion par mot de passe est requise. Chaque contrôleur d'administration porte aussi `#[IsGranted('ROLE_ADMIN')]`, car l'attribut n'est pas hérité de la classe parente. Les routes se listent avec `docker compose exec php php bin/console debug:router admin`.

**Écrans** :

| Écran | Chemin | Préfixe de route | Contenu |
|-------|--------|------------------|---------|
| Tableau de bord | `/admin` | `admin` | Nombre de commandes par statut, pianos actifs en rupture de stock |
| Pianos | `/admin/pianos` | `admin_piano_` | Index, détail, création, édition. Pas de suppression (retrait par `active`, ADR 0004). Action « Ajuster le stock » |
| Catégories | `/admin/categories` | `admin_categorie_` | Création, édition (nom, forme, slug verrouillé en modification : étape 15). Suppression refusée tant qu'un piano la référence |
| Commandes | `/admin/commandes` | `admin_commande_` | Index filtrable par statut, détail (lignes lues dans le snapshot). Pas de création, d'édition ni de suppression |
| Comptes | `/admin/comptes` | `admin_compte_` | Index, détail. Pas de création, de mot de passe ni de suppression |

**Actions sensibles** : expédier, rembourser, annuler, ajuster le stock, accorder ou retirer le rôle administrateur, marquer l'email comme vérifié. Chacune suit le même schéma :

1. une page de confirmation (GET) rappelle l'objet et les conséquences ;
2. le POST est protégé par un jeton CSRF **à état**, propre à l'action et à l'entité (`admin_commande_ship_<uuid>`, `admin_stock_<uuid>`, `admin_compte_<action>_<uuid>`) ;
3. le contrôleur délègue au service, affiche un message flash et redirige en 303.

Les messages flash sont échappés : la surcharge de `flash_messages.html.twig` retire le `|raw` d'origine, car ils contiennent des noms saisis par l'administration.

**Commandes** : « Expédier » (`paid` vers `shipped`), « Rembourser » (`paid` ou `shipped` vers `refunded`), « Annuler » (`pending_payment` vers `cancelled`). Les trois passent par `OrderTransitioner` (§6.3) ; une commande déjà traitée donne un message, sans erreur. Le remboursement passe par `OrderRefundService` (passerelle, § 6.10). Depuis l'étape 16, chaque action envoie un email à la cliente, sauf une annulation par la cliente elle-même (§ 6.10).

**Stock** :

- `Product::$stock` est mappé avec `updatable: false` : Doctrine n'écrit jamais la colonne dans un `UPDATE`. Après l'insertion, le stock ne change que par des requêtes atomiques (voir `database-schema.md`).
- Création : champ « Stock initial » (valeur de départ seulement). Édition : le stock n'est pas dans le formulaire, il est affiché en lecture.
- Ajustement : variation signée appliquée par `App\Service\Admin\StockAdjuster` (`UPDATE ... WHERE stock + :delta >= 0`). Un stock ne peut pas devenir négatif ; un refus ne modifie rien.
- Remboursement depuis `paid` : `OrderRefundedSubscriber` remet le stock dans la transaction du remboursement. Un produit supprimé (lien `NULL`) est ignoré et journalisé. Un produit désactivé reçoit tout de même son stock. Depuis `shipped`, rien n'est remis en stock.

**Prix** : saisis en euros (`16500` ou `16500,50`), convertis en centimes par `EurosEnCentimesTransformer` (arithmétique entière, plafond 9 999 999,99 €). `MoneyField` n'est pas utilisé : sa conversion passe par un `float`.

**Comptes** (`App\Service\Admin\AdministrationComptes`) :

- Rôle administrateur accordé seulement à un compte dont l'email est vérifié.
- L'email vérifié ne peut être marqué que dans un sens (pas d'annulation).
- Un administrateur ne peut pas retirer son propre rôle.
- Le dernier administrateur ne peut pas être retiré, même par deux demandes simultanées : les comptes administrateurs sont verrouillés (`FOR UPDATE`) avant le recomptage.
- Un compte rétrogradé est déconnecté à sa requête suivante (Symfony recharge l'utilisateur).

**Images** : formats JPEG, PNG et WebP ; 4 Mo au plus ; 400×300 au minimum, 4000×4000 au plus, 16 Mpx au plus (`Assert\Image` sur `Product::$imageFile`). La chaîne d'envoi est alignée : `upload_max_filesize = 5M` et `post_max_size = 8M` (`docker/php/conf.d/dev.ini`), `client_max_body_size 8m` (nginx). Les fichiers ne sont pas supprimés (`delete_on_update` et `delete_on_remove` à `false`).

**Journalisation** : chaque ajustement de stock, action sur un compte et refus est écrit dans les journaux applicatifs (`LoggerInterface`). Aucune table d'audit en base (ADR 0007).

**Hors périmètre** : historique des mouvements de stock en base.

### 6.7 Démonstration publique et exploitation (étape 13, ADR 0009 § 7 à 10)

- **Paiement simulé, stock réel** : le paiement factice décrémente le stock réel. Pour que quelques visiteurs ne vident pas le catalogue : 10 validations de commande et 20 actions de paiement par heure et par compte (§ 6.5) ; 2 exemplaires au plus par ligne de panier (`CartService::QUANTITE_MAX_PAR_LIGNE`) ; quota de 3 exemplaires payés par compte sur 24 h glissantes (`DEMO_QUOTA_EXEMPLAIRES_PAR_JOUR`, administrateurs compris). Un remboursement ne rend pas le quota.
- **Parcours complet sans intervention** (étape 16) : `app:demo:expedier-commandes` expédie les commandes payées depuis 15 minutes, `app:commandes:expirer` annule les commandes non payées après 24 heures (§ 6.10, tâches du § 9 de [vps-preprod.md](../devops/vps-preprod.md)).
- **Remise à niveau du stock** : `app:demo:reinitialiser-stock` remet les seuls pianos de démo à leur stock du catalogue, chaque heure (cron de l'hôte). Les pianos créés dans le back-office ne sont pas touchés.
- **Comptes** : `app:demo:installer` ne crée aucun compte. Le premier administrateur se crée par `app:admin:creer` (mot de passe masqué ou généré). Les comptes non confirmés depuis 7 jours sont purgés chaque nuit (hors comptes avec commande et hors administrateurs).
- **Bandeau et indexation** : bandeau « Site de démonstration » sur chaque page (`DEMO_BANDEAU=1`), `noindex, nofollow` (en-tête, balise `meta`, `robots.txt`).
- **Journaux** : en production, `MasqueJetonsProcessor` retire les jetons des messages et contextes ; nginx journalise `$uri` sans chaîne de requête et masque le segment de réinitialisation ; FPM ne journalise pas les accès.
- **Procédures** : déploiement, sauvegardes, planification et liste de contrôle dans [vps-preprod.md](../devops/vps-preprod.md). Mentions légales et données personnelles : pages `/mentions-legales` et `/donnees-personnelles` (§ 6.8), à renseigner par `HEBERGEUR_NOM` et `HEBERGEUR_ADRESSE` dans `deploiement.env`.

### 6.8 Internationalisation (en place, étape 14, ADR 0010)

- **Langues** : français sans préfixe (langue source et par défaut), anglais sous `/en/`, japonais sous `/ja/`. Source unique en PHP : `App\Enum\Langue` (`fr`, `en`, `ja`), miroir de `framework.enabled_locales` (`config/packages/translation.yaml`, `fallbacks: [fr]`, `Content-Language` posé d'après la locale).
- **Routes localisées** : `config/routes.yaml` importe les contrôleurs avec `prefix: { fr: '', en: '/en', ja: '/ja' }`. Chaque route existe en trois exemplaires (`app_catalogue.fr`, `.en`, `.ja`) ; `path('app_catalogue')` choisit celui de la langue courante. Sous `/en/` et `/ja/`, `_route` porte le **nom canonique** (`app_catalogue`), ce que lisent `LimitesDeDemoSubscriber` et le sélecteur. Exclus du préfixe : le back-office (`/admin`, français seulement) et le rapport CSP (`/csp-rapport`, adresse fixe). Les composants Live sont localisés (`/_components`, `/en/_components`, `/ja/_components`, `config/routes/ux_live_component.yaml`).
- **Segments de chemin en français** sous le préfixe (`/en/panier`, `/ja/compte`) ; pas de chemins traduits.
- **Sécurité** : `access_control` en expressions régulières `^/(?:(?:en|ja)/)?compte`, `…commande`, `…paiement` (`config/packages/security.yaml`) ; `^/admin` inchangé. Garde-fou : `tests/Architecture/RegleLangueTest.php` (chaque règle couverte sous chaque préfixe, et `Langue` égal à `enabled_locales`).
- **Sélecteur et `hreflang`** (`templates/_langues.html.twig`) : trois liens `FR`, `EN`, `日本語` (chacun dans sa langue), la langue courante porte `aria-current`. La cible est la même page dans l'autre langue (`LangueExtension::languesDisponibles()`) ; `<link rel="alternate" hreflang>` pour `fr`, `en`, `ja` et `x-default` (français), absents des pages privées (compte, commande, paiement, jetons). Pas de session pour ces liens.
- **Cookie `langue`** : posé par le navigateur au clic sur le sélecteur (`assets/controllers/langue_controller.js`, valeur `fr`, `en` ou `ja`, 1 an, `SameSite=Lax`). Il décide de la langue de la page d'accueil (voir ci-dessous).
- **Détection à l'accueil** (`App\EventSubscriber\RedirectionAccueilSubscriber`) : seule la page `/` (GET, sans chaîne de requête) est redirigée en 302 vers `/en/` ou `/ja/` : un cookie `langue` valide décide (`en` ou `ja` redirige même si `Accept-Language` préfère une autre langue, `fr` ne redirige pas) ; sans cookie valide, `Accept-Language` décide (`fr` par défaut). Les réponses de `/` portent `Vary: Accept-Language, Cookie`. Les autres pages ne sont jamais redirigées. Ne démarre aucune session.
- **Pages d'erreur** (`LocaleDesErreursSubscriber`) : pour une 404 sans route, la langue vient du premier segment (`/en/…`, `/ja/…`), sinon le français.
- **Catalogues** (`translations/`) : YAML au format ICU, `messages+intl-icu.{fr,en,ja}.yaml` (site public, flashes, JavaScript), `validators+intl-icu.*` (contraintes), `emails+intl-icu.*` (sujets et corps). Clés sémantiques hiérarchiques, identiques dans les trois langues. Garde-fous : `TraductionsCompletesTest` (mêmes clés et mêmes paramètres ICU), `ClesDeTraductionFrancaisesTest`, `AucunTexteEnDurTest`, et en CI `lint:translations` et `debug:translation en|ja --domain=messages|emails --only-missing`.
- **Messages hors gabarit** : l'exception `App\Exception\QuotaDemoDepasseException` porte un `TranslatableMessage` ; `App\Enum\OrderStatus::trans()` traduit l'état de commande. Les flashes du site public passent par `TranslatorInterface::trans()`.
- **Contenu saisi en base** (`ContenuTraduitExtension`, filtres `nom_traduit`, `description_traduite`, fonctions `lang_du_nom`, `lang_de_la_description`) : noms et descriptions des pianos, noms des catégories. Colonnes `name_en`, `name_ja`, `description_en`, `description_ja` (produit) et `name_en`, `name_ja` (catégorie), nullables ; sans traduction, le texte français s'affiche avec `lang="fr"`. Le français reste obligatoire. Le catalogue se trie toujours par nom français (`ProductRepository`). `VoixDePiano` lit la description française (longueur en cm).
- **Langue des commandes** : `customer_order.locale` (`Langue`, défaut `fr`) est posée à la création de la commande d'après la langue de la requête (`CheckoutService`). Le snapshot `OrderItem::productName` est copié dans cette langue (`Product::getLocalizedName($order->getLocale())`). L'empreinte du panier porte sur les identifiants, quantités et prix, pas sur les noms.
- **Emails** : `OrderConfirmationMailer` rend sujet, URL et corps dans la langue de la commande (`LocaleSwitcher::runWithLocale()`, `TemplatedEmail::locale()`), donc l'URL porte le préfixe `/en` ou `/ja`. Les emails de compte (vérification, réinitialisation, adresse déjà utilisée) suivent la langue de la requête.
- **Formats** : le filtre `prix` (`PriceExtension`) reste en arithmétique entière et toujours en euros : « 16 500,00 € » en français, « €16,500.00 » en anglais et en japonais. Dates par `format_date` et `format_datetime` de `twig/intl-extra`, fuseau `Europe/Brussels`.
- **Pages légales** : un gabarit par langue (`templates/legal/{mentions_legales,donnees_personnelles}.{fr,en,ja}.html.twig`, choisi par `LegalController`). Les versions anglaise et japonaise précisent que seule la version française fait foi. La page « Données personnelles » mentionne le cookie `langue`.
- **Back-office** : français seulement (`/admin`). Formulaires des pianos et des catégories en onglets « Français », « English », « 日本語» ; colonne « Traductions manquantes » dans la liste. Les flashes et messages d'administration restent en français, en dur.
- **Traductions et relecture** : anglais et japonais rédigés par Claude ; la relecture de l'anglais par l'éditrice est prévue. **Le japonais n'a pas été relu par un locuteur natif** (mention dans le pied de page japonais et dans le `README.md`).
- **Noms des notes du clavier** : adaptés à chaque langue (Do Ré Mi, C D E, ド レ ミ ; clés `clavier.notes.0` à `11`), numérotation d'octave inchangée.

### 6.9 Catégories, pianos droits et filtre du catalogue (en place, étape 15, ADR 0011)

- **Forme** : `Category.forme` (`App\Enum\FormeDePiano`, `queue` ou `droit`, défaut `queue`). Elle choisit le dessin de démo et le profil sonore. La cote de la description (« NNN cm ») est la longueur d'un piano à queue et la hauteur d'un piano droit.
- **Slug** : `Category.slug`, unique. Posé à la création (calculé depuis le nom français si le champ est vide), verrouillé en modification dans le back-office : un renommage ne change jamais le lien.
- **Filtre** : `/?categorie=<slug>`, aussi sous `/en/` et `/ja/`.
  - Sans paramètre : tous les pianos actifs, 12 par page.
  - Slug mal formé ou inconnu : 404.
  - Catégorie sans piano actif : 200 avec le message « aucun piano dans cette catégorie ».
  - La pagination est calculée sur la liste filtrée et garde le filtre.
  - Le filtre n'est affiché que s'il y a au moins deux catégories avec un piano actif. Il est fait de liens simples (`aria-current` sur l'entrée courante), sans JavaScript.
- **Langue** : `categorie` fait partie des paramètres conservés par le sélecteur de langue (liste blanche de `LangueExtension`, avec `page`).
- **Fiche** : lien de retour vers la catégorie du piano.
- **Démo** : deux catégories, `pianos-a-queue` et `pianos-droits`, 24 pianos (rangs 0 à 11 à queue, 12 à 23 droits). Les identifiants des pianos à queue restent inchangés ; ceux des pianos droits sont déterministes (`IdentifiantDeDemo`).
- **Installation sur une base existante** : `app:demo:installer` est idempotent. Il crée la catégorie « Pianos droits » et ses 12 pianos, sans modifier les pianos déjà présents (seules leurs traductions vides sont complétées).

### 6.10 Expédition, remboursement, emails et annulation (en place, étape 16, ADR 0012)

- **Expédition simulée** (`ship`, depuis `paid`) : le transporteur fictif « Transports Pianissimo » (`App\Enum\Transporteur::Pianissimo`) et un numéro `PN-XXXX-XXXX-XXXX` (`NumeroSuiviAleatoire`) sont posés par `OrderShippedSubscriber` sur `transition.ship`, puis écrits par `Order::setMarking()` avec la date d'expédition, une seule fois. Sans contexte : `\LogicException`. Pas d'adresse de livraison, pas d'état « livré », pas de page de suivi publique : le suivi s'affiche dans « Mon compte ». Livraison estimée = date d'expédition + 5 jours (`OrderStatusMailer::JOURS_DE_LIVRAISON`), calculée à l'affichage.
- **Remboursement** (`refund`, depuis `paid` ou `shipped`) : `OrderRefundGatewaySubscriber` appelle `PaymentGatewayInterface::refund(Order): Remboursement` sur `transition.refund`, sous le verrou d'`OrderTransitioner`. Le montant est toujours le total ; le contrat est idempotent par commande. Passerelle simulée : toujours acceptée, référence `SIMU-RB-<uuid>`. Un refus lève `RemboursementRefuseException` : la transaction est annulée (aucune remise en stock, aucun email) et `OrderRefundService::rembourser()` renvoie `GatewayRefused`, affiché en flash d'erreur au back-office. Le refus n'est testé que par une passerelle de substitution.
- **Motif d'annulation** : `App\Enum\MotifAnnulation` (`cliente`, `administration`, `rupture_de_stock`, `expiration`), obligatoire pour `cancel` (`\LogicException` sinon) ; posé avec `cancelledAt`.
- **Emails à la cliente** : `OrderStatusEmailSubscriber` (`completed.ship`, `completed.refund`, `completed.cancel`, priorité −10) confie l'envoi à `OrderStatusMailer`. Langue de la commande, lien absolu sur `DEFAULT_URI`, gabarits `templates/emails/commande_expediee`, `commande_remboursee`, `commande_annulee`. Un échec d'envoi est journalisé sans annuler la transition.

  | Événement | Email |
  |-----------|-------|
  | Expédition | oui (transporteur, numéro, livraison estimée) |
  | Remboursement | oui (montant, mention « simulé : aucun mouvement d'argent ») |
  | Annulation par l'administration, rupture de stock, expiration | oui (motif, « aucun montant n'a été débité ») |
  | Annulation par la cliente | **non** : elle voit la confirmation à l'écran |

- **Annulation par la cliente** : `POST /commande/{id}/annuler` (`app_commande_annuler`, routes localisées), réservée aux commandes `pending_payment` (`OrderVoter::CANCEL`, refus en 404). Jeton CSRF à état `commande_annuler_<uuid>`, connexion complète requise (`^/commande`) : une cliente reconnue seulement par le cookie « se souvenir de moi » voit un lien « Reconnectez-vous ». Une commande déjà annulée par la cliente donne le message neutre `commande.flash.deja_traitee`. Une commande payée n'est pas annulable par la cliente : elle contacte la boutique, et l'administratrice rembourse. Indépendant de la passerelle.
- **Chronologie** dans le détail de la commande (« Mon compte », `/compte/commandes/{id}`) : commande passée, payée, expédiée (transporteur, suivi, livraison estimée), remboursée (référence), annulée (motif). Les dates absentes (commandes antérieures à la migration) sont omises. La liste des commandes n'affiche pas le numéro de suivi.
- **Commandes console** (`src/Command/`, toutes avec `--dry-run`) :

  | Commande | Effet | Planification (préproduction) |
  |----------|-------|-------------------------------|
  | `app:commandes:expirer [--heures=N]` | Annule (motif `expiration`) les `pending_payment` créées il y a plus de N heures. Défaut : `COMMANDES_EXPIRATION_HEURES`, 24. Une commande payée entre-temps est ignorée. | toutes les heures, à la 10ᵉ minute |
  | `app:demo:expedier-commandes [--minutes=N]` | Expédie les commandes `paid` payées depuis plus de N minutes (15 par défaut), par le même chemin que le back-office. | toutes les 15 minutes |
  | `app:messenger:purger-echecs [--jours=N]` | Supprime de `messenger_messages` (file `failed`) les messages de plus de N jours (30 par défaut) : ils contiennent le destinataire et le corps des emails. | chaque jour, à 4 h 45 |

  Les commandes passent toutes par `OrderTransitioner` (verrou, transaction) ; elles s'arrêtent à la première erreur et journalisent la classe de l'exception.
- **Journaux sans données personnelles** (audit court de l'étape 16) : `App\Log\MasqueDonneesPersonnellesProcessor` (tous canaux) réduit chaque exception à sa classe, masque les clés `email`, `token`, `username`, `user` (sauf identifiant UUID) et `error`, et remplace les adresses email des textes par `[email masqué]`. En production, le canal `security` a son propre gestionnaire (`php://stderr`, à partir de `warning`) hors du tampon `fingers_crossed`.
- **Quota de démo** : un remboursement ne rend pas le quota ; l'annulation d'une commande jamais payée ne le modifie pas.

## 7. Règles et conventions transverses

- **`declare(strict_types=1);`** en tête de chaque fichier PHP. Exception : les fichiers régénérés automatiquement par Symfony, comme `config/reference.php`, qui perdent toute modification manuelle.
- **Migrations obligatoires** (`make:migration` puis `doctrine:migrations:migrate -n`). Jamais de `doctrine:schema:update --force`.
- **Contrôleurs maigres** : aucune logique métier ni requête Doctrine complexe ; délégation aux services et repositories.
- **Validation des entrées** : DTOs `readonly` avec les attributs `#[MapRequestPayload]`, `#[MapQueryString]`, `#[MapEntity]`, contraintes du composant Validator.
- **Injection** : promotion de propriétés dans le constructeur (`private readonly ...`). `#[Autowire]` ou `#[AutowireIterator]` si nécessaire. `#[Target('order_process')]` pour injecter le workflow.
- **Statut de commande** : uniquement via le workflow, jamais de `setStatus()` direct.
- **Emails** : passer par `EnvoyeurEmail` (rendu avant envoi) ; aucune entité dans le contexte d'un `TemplatedEmail`.
- **Entités et `readonly`** : jamais de `readonly` sur une propriété Doctrine de type objet (identifiant, date, association) ; l'immuabilité passe par l'encapsulation (écriture dans le constructeur, aucun setter). `readonly` reste permis sur les scalaires immuables, comme le snapshot de `OrderItem`. Garde-fou : test d'architecture (ADR 0005).
- **Langue** : français pour le code (commentaires, messages), la documentation et les commits. Textes visibles du site traduits par clés (§ 6.8) : aucun texte français en dur dans les gabarits publics, garde-fou `tests/Architecture/AucunTexteEnDurTest.php`.
- **Montants** : `int` en centimes, jamais `float`.
- **CSS et JavaScript (ADR 0008)** : ne jamais importer de CSS depuis un module JavaScript (`import './styles/...css'`) : la feuille doit rester un `<link>` dans `base.html.twig`. Pas d'attribut `style=` dans les gabarits (hors `templates/emails/` et surcharges du bundle) ; pour une valeur variable, passer par une donnée (`data-*`) lue par un contrôleur Stimulus, qui pose la propriété avec `style.setProperty()`. Pas de script en ligne : le JavaScript passe par `importmap` (avec nonce) ou par un fichier statique. Garde-fou : `tests/Architecture/RegleCspTest.php`.

Commandes de contrôle (à lancer dans le conteneur `php`) :

```bash
docker compose exec php php bin/console lint:container
docker compose exec php php bin/console lint:twig templates/
docker compose exec php php bin/console lint:yaml config/
docker compose exec php php bin/phpunit
```

Vérifier le workflow :

```bash
docker compose exec php php bin/console workflow:dump order_process
docker compose exec php php bin/console debug:config framework workflows
```

## 8. État d'avancement

Source : `PLAN.md`.

| Étape | Contenu | État |
|-------|---------|------|
| 0 | Décisions et préalables (famille d'instruments, public, langues) | Fait |
| 1 | Stack Docker de dev (`compose.yaml`, `docker/`) | Fait |
| 2 | Squelette Symfony 7.4 LTS `--webapp` | Fait |
| 3 | Installation des bundles | Fait |
| 4 | Modèle de données (`Product`, `Order`, `OrderItem`, `User`, `Category`, enum `OrderStatus`) | Fait |
| 5 | Données de démo (factories Foundry, story, images) | Fait |
| 6 | Catalogue public (layout, liste, détail, miniatures) | Fait |
| 7 | Authentification (inscription, connexion, rôles) | Fait |
| 8 | Panier (`CartService`, composants Live) | Fait |
| 9 | Commande et workflow `order_process` (validation du panier par un compte) | Fait |
| 10 | Paiement factice (`PaymentGatewayInterface`, `OrderTransitioner`, `OrderPaidSubscriber`, tests fonctionnels) | Fait |
| 11 | Back-office EasyAdmin (tableau de bord, pianos, catégories, commandes, comptes ; ADR 0007) | En place |
| 12 | Qualité, sécurité et documentation (CSP par nonce, en Report-Only à cette étape puis bloquante à l'étape 13, garde des fixtures, inscription à réponse neutre, son et clavier des pianos, documentation) | En place (2026-12-04 ; PHPStan niveau 6, PHP-CS-Fixer, pcov) |
| 13 | CI GitHub Actions et préproduction (ADR 0009) | CI et image GHCR en place ; stack de préproduction, scripts et procédure prêts (`docs/devops/vps-preprod.md`) ; variante Dokploy préparée (`docs/devops/dokploy-preprod.md`), **déploiement à faire** ; VPS dédié non commandé |
| 14 | Traduction en anglais et japonais (ADR 0010 acceptée le 2026-12-08, cinq lots : socle de langue, extraction du français, anglais et japonais, contenu et commandes, pages légales et détection) | En place (lots 1 à 5) |
| 15 | Pianos droits et filtre par catégorie (ADR 0011 acceptée le 2026-12-11 : catégorie et filtre, image 3D, son, démo à deux catégories) | En place (lots 1 à 4) ; contrôle visuel par l'utilisatrice à faire |
| 16 | Expédition simulée, remboursement par la passerelle, emails à la cliente, annulation par la cliente, expiration des commandes, commandes console (ADR 0012 acceptée le 2026-12-13 : quatre lots) | En place (lots 1 à 4) ; validation par l'utilisatrice à faire (emails dans Mailpit, « Mon compte ») |
| 17 | Paiement Stripe en mode test (ADR 0013 acceptée le 2026-12-14 : quatre lots, Checkout hébergé à capture manuelle, webhook signé, remboursement par la passerelle, outillage et préproduction) | En place (lots 1 à 4) ; audits du lot 2 et du lot 4 faits, correctifs appliqués ; parcours manuel en mode test à faire |

## 9. Documents liés

- [Stack Docker de dev](../devops/docker-setup.md) : services, ports, variables, volumes.
- [Schéma de base de données](database-schema.md) : colonnes, index, relations et contraintes du modèle de l'étape 4.
- Décisions d'architecture (ADR) :
  - [0001 — Identifiants UUIDv7 générés dans le constructeur](decisions/0001-identifiants-uuidv7.md)
  - [0002 — Persistance de l'état du workflow `order_process`](decisions/0002-persistance-etat-workflow-order-process.md)
  - [0003 — `OrderItem`, snapshot immuable](decisions/0003-snapshot-orderitem-immuable.md)
  - [0004 — Catégories et retrait des produits](decisions/0004-categories-et-retrait-des-produits.md)
  - [0005 — Propriétés `readonly` des entités et hydratation Doctrine](decisions/0005-readonly-et-hydratation-doctrine.md)
  - [0006 — Passage de commande et workflow `order_process`](decisions/0006-commande-et-workflow-order-process.md)
  - [0007 — Back-office EasyAdmin](decisions/0007-back-office.md)
  - [0008 — Politique de sécurité du contenu (CSP) par nonce](decisions/0008-politique-securite-contenu-csp.md)
  - [0009 — Préproduction sur VPS](decisions/0009-preproduction-sur-vps.md)
  - [0010 — Internationalisation : anglais et japonais](decisions/0010-internationalisation.md)
- [Préproduction sur VPS](../devops/vps-preprod.md), [préproduction sur Dokploy](../devops/dokploy-preprod.md) et [CI GitHub Actions](../devops/github-actions.md).
- [Plan de travail](../../PLAN.md) et [README](../../README.md).
