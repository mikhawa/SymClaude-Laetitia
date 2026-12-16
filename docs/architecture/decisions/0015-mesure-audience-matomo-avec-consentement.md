# 0015 — Mesure d'audience Matomo avec consentement

[Retour à l'accueil](../../../README.md)

- **Date :** 2026-12-16
- **Statut :** acceptée le 2026-12-16 par l'utilisatrice (décisions des § 1 à § 7, audit du 2026-12-16 compris : M1 accepté avec atténuations, M2, M3 et B1 à B10 à corriger) ; amendée le 2026-12-16 (amendement 1 : écarts de l'implémentation)
- **Auteur :** agent `architecte`
- **Liens :** ADR 0008 (CSP par nonce ; amendement 1 qui renvoie ici), 0010 (langues fr/en/ja, back-office en français seulement), 0014 (préproduction Dokploy du CF2M, `deploiement/dokploy/compose.yaml`) ; `src/Mesure/`, `assets/mesure/`, `templates/mesure/`, `assets/styles/mesure.css`, `src/Controller/Admin/DashboardController.php`, `templates/legal/donnees_personnelles.{fr,en,ja}.html.twig`, `.env`, `config/services.yaml` ; tests `tests/Unit/Mesure/`, `tests/Functional/Mesure/`, `tests/Js/mesure.test.mjs`

## Contexte

L'utilisatrice veut connaître la fréquentation de la préproduction publique (https://laetitia.cf2m.tech/, ADR 0014). Le CF2M met à sa disposition une instance **Matomo** (`https://matomo.cf2m.tech/`, **site 4**), serveur partagé de formation que ni elle ni nous ne contrôlons.

Jusqu'ici, le site ne contactait aucun tiers, ne déposait que des cookies strictement nécessaires et n'affichait donc aucun bandeau (page « Données personnelles ») ; la CSP (ADR 0008) n'autorise que `'self'` et le nonce. Introduire Matomo touche donc à la fois au **droit** (cookies de mesure soumis à consentement, art. 5.3 de la directive ePrivacy, art. 6.1.a RGPD), à la **CSP** (une origine tierce dans `script-src`) et à la **confidentialité des adresses** (jetons de réinitialisation, UUID de commande, `entityId` du back-office).

Une première version a été écrite sur la branche `preprod`, puis auditée le 2026-12-16 :

- **M1** (moyenne) : une fois accepté, `matomo.js`, servi par un serveur tiers partagé, s'exécute dans le back-office avec tous les droits de la page ; compromis, ou avec un module d'enregistrement de session activé pour le site 4, il pourrait lire les emails des clientes et déclencher des actions d'administration.
- **M2** : fuite d'adresses email par le suivi automatique des liens `mailto:`.
- **M3** : page légale incomplète (`_pk_ref` absent, liens sortants non mentionnés, « deux cookies », `_pk_id` annoncé à 13 mois).
- **B1 à B10** : cookies `_pk_*` laissés en place à l'expiration du choix, refus non propagé aux autres onglets, refus par rechargement de page, impossibilité de désactiver le suivi par une valeur vide (`${MATOMO_URL:-…}`), bandeau qui recouvre le pied de page, port non borné, en-tête Report-Only non complété, etc.

L'utilisatrice a choisi : **garder Matomo dans `/admin`, durci** (M1), et **tout corriger** (M2, M3, B1 à B10). Cette ADR décrit la **conception cible** après correctifs ; l'implémentation est en cours (`dev-symfony`).

## Décision

### 1. Portée et activation : tout le site, préproduction Dokploy seulement

- Matomo du CF2M, site 4, sur **tout le site, back-office compris** (pages publiques `/`, `/en/`, `/ja/`, et `/admin`).
- **Inactif par défaut partout** : `MATOMO_URL` et `MATOMO_SITE_ID` sont **vides** dans `.env` (dev, test, variante VPS de l'ADR 0009 : aucun suivi, aucune origine ajoutée à la CSP, aucun bandeau).
- **Actif en préproduction Dokploy** : `deploiement/dokploy/compose.yaml` pose `MATOMO_URL: ${MATOMO_URL-https://matomo.cf2m.tech/}` et `MATOMO_SITE_ID: ${MATOMO_SITE_ID-4}`, **sans deux-points** : variable absente de l'onglet « Environment » → valeur par défaut ; variable présente mais **vide** → suivi **désactivé** (correctif B : avec `:-`, une valeur vide reprenait le défaut et le suivi ne pouvait plus être coupé sans modifier le fichier). Transmises à `php` seulement (et `worker` s'il rend des gabarits), jamais à `migrations`.
- **Validation dans `App\Mesure\MesureAudience`** (seule source de vérité, lue par Twig, l'écouteur CSP et EasyAdmin) :
  - URL : `https://` obligatoire, nom d'hôte (lettres, chiffres, tirets, points), **port facultatif au plus égal à 65535** (contrôle numérique, pas seulement 5 chiffres), chemin facultatif, `/` final ; ni identifiants, ni requête, ni fragment, ni espace, ni `;` ni `,` ; regex finie par `\z` (règle du projet) ;
  - identifiant de site : entier strictement positif ;
  - **les deux vides** → inactif, sans message ; **l'un vide ou une valeur mal formée** → inactif **avec un avertissement** journalisé (sans la valeur), **jamais d'exception** : une faute de frappe dans Dokploy ne doit pas mettre la boutique hors ligne, et le repli (aucune mesure, CSP inchangée) est le plus protecteur.
- **Raison :** mesurer la démo publique sans rien imposer au développement, aux tests ni à la variante VPS, et pouvoir couper le suivi depuis l'interface Dokploy sans déploiement de code.

### 2. Consentement préalable avec bandeau

Option retenue : **« cookies et bandeau »** (Matomo avec cookies, après accord), plutôt que la mesure sans cookies.

- **Rien avant l'accord** : `matomo.js` n'est **chargé qu'après « Accepter »** ; avant, aucune requête vers `matomo.cf2m.tech`, aucun cookie `_pk_*`.
- **Bandeau** (`templates/mesure/_bandeau.html.twig`) non modal, en bas de page, `data-turbo-permanent`, focusable, titre, texte, lien vers « Données personnelles », **deux boutons de même importance** (même classe, même taille, même contraste, même ordre de tabulation logique ; aucun bouton « Refuser » en lien discret).
- **Le bandeau ne recouvre jamais le pied de page** (correctif B) : la page réserve en bas l'espace occupé par le bandeau visible (ou le bandeau est placé dans le flux), de sorte que le lien « Gérer les cookies » et les liens légaux restent atteignables, au clavier comme au doigt.
- **Mémorisation** dans `localStorage` (clé `consentement_mesure`, `{"choix":"accepte"|"refuse","date":…}`, jamais envoyée au serveur), **6 mois** ; choix illisible, futur ou périmé = aucun choix, le bandeau est reproposé.
- **Retrait** : « Gérer les cookies » rouvre le bandeau (bouton du pied de page public `[data-mesure-gerer]`, entrée de menu `.mesure-gerer` du back-office).
- **Matomo en `requireConsent`** : `requireConsent` est poussé dans `_paq` avant tout, puis `setConsentGiven` à l'accord. Au **refus** (ou retrait) : `forgetConsentGiven` puis `deleteCookies`, **sans rechargement** de la page (correctif B : le rechargement faisait perdre la saisie en cours, notamment dans le back-office) ; plus aucune page vue n'est envoyée.
- **Cookies `_pk_*` effacés en l'absence d'accord** (correctif B1) : à chaque démarrage, si le choix n'est pas « accepte » (refus, aucun choix, choix périmé), les cookies `_pk_*` éventuels sont supprimés (par Matomo s'il est chargé, et directement sur le chemin `/` et le domaine du site).
- **Durées et attributs des cookies** : `setVisitorCookieTimeout` à **6 mois** (en secondes ; `_pk_id`, aligné sur la durée du choix), `_pk_ses` 30 min (défaut Matomo), `_pk_ref` 6 mois (défaut Matomo) ; **`setSecureCookie(true)`**.
- **Tous les onglets** (correctif B) : un écouteur `storage` sur la clé `consentement_mesure` applique **immédiatement** un refus dans les autres onglets (`forgetConsentGiven`, `deleteCookies`, arrêt des pages vues, bandeau masqué). Un accord donné dans un autre onglet n'active le suivi qu'à la prochaine page de chaque onglet (choix prudent : jamais de chargement de script tiers sans geste dans la page).
- **Langues** : bandeau en fr, en et ja sur le site public (domaine `messages`, clés `mesure.*`, japonais « non relu par un locuteur natif » comme le reste, ADR 0010) ; **en français dans le back-office** (ADR 0010 : administration en français seulement), y compris l'entrée « Gérer les cookies ».
- **Raison :** l'utilisatrice préfère des statistiques complètes (visiteurs récurrents, provenance) à une mesure exemptée ; le consentement préalable, le refus aussi simple que l'accord et le retrait à tout moment sont les conditions de validité de ce choix.

### 3. CSP : origine Matomo ajoutée dynamiquement

- `App\Mesure\PolitiqueMesureSubscriber`, écouteur **`kernel.response` à la priorité -10** (donc après celui de nelmio), requête principale seulement, **seulement si le suivi est actif** : ajoute **la seule origine** Matomo (schéma, hôte, port éventuel ; jamais le chemin, jamais de joker) aux directives **`script-src`** (`matomo.js`), **`connect-src`** (`matomo.php` par `sendBeacon` ou XHR) et **`img-src`** (pixel de repli).
- Les deux en-têtes sont complétés : **`Content-Security-Policy` et `Content-Security-Policy-Report-Only`** (correctif B), chacun s'il est présent ; une directive absente n'est pas créée (le repli sur `default-src 'none'` reste) ; l'ajout est idempotent.
- **Aucune injection de directive possible** : l'origine provient de `MesureAudience`, dont la validation (§ 1) exclut `;`, `,`, espaces et guillemets ; le port est borné à 65535.
- **Aucun script en ligne** : la configuration est publiée par une balise `<meta name="mesure-audience" content="<url>" data-site-id="<id>">` (`templates/mesure/_configuration.html.twig`) ; le code est le module AssetMapper `mesure` (`assets/mesure/demarrage.js`), importé par `app.js` sur le site public, et ajouté au back-office par **`DashboardController::configureAssets()`** (`addAssetMapperEntry('mesure')`, `addCssFile('styles/mesure.css')`, configuration en tête et bandeau en fin de corps par `App\Mesure\ContenuMesureAdmin`) parce qu'EasyAdmin ne passe pas par `base.html.twig`. Le snippet Matomo standard (script en ligne) n'est pas utilisé ; `matomo.js` est inséré par le module, autorisé par `script-src`.
- La politique statique de nelmio (`config/packages/nelmio_security.yaml`) **ne change pas** : sans suivi actif, la CSP reste exactement celle de l'ADR 0008 (amendement 1 de l'ADR 0008).

### 4. Minimisation des données envoyées (`assets/mesure/nettoyage.js`)

Module pur (ni DOM, ni stockage, ni réseau), testé hors navigateur. Toute adresse, tout référent et tout titre passent par lui avant `setCustomUrl`, `setReferrerUrl` et `setDocumentTitle` ; le `document.location` brut n'est jamais transmis.

- **Chaîne de requête supprimée**, sauf `page` (1 à 4 chiffres) et `categorie` (slug `[a-z0-9-]`, 64 caractères au plus) ; fragment supprimé.
- **Jetons masqués** : jeton de réinitialisation du mot de passe (`/mot-de-passe-oublie/reinitialiser/<jeton>` → `jeton-masque`), signatures et paramètres de vérification d'email (tombent avec la requête), repli sur tout segment long de forme « jeton ».
- **Identifiants masqués** : UUID de commande, de paiement et de compte (`id-masque`), `entityId` et identifiants du back-office ; seule exception, l'UUID public de `/piano/<uuid>` (fiche de catalogue, sans secret).
- **Titre fixe « Administration »** pour toute page sous `/admin` (les titres EasyAdmin peuvent contenir un nom ou un email).
- **Référent nettoyé** : interne → même nettoyage ; externe → adresse sans requête ni fragment (jamais les paramètres d'un autre site, qui peuvent porter des jetons).
- **Liens sortants** : seuls les liens **`https://`** vers une autre origine sont signalés, avec une adresse sans requête ni fragment ; **jamais `mailto:`** (correctif M2 : l'adresse email de contact ou d'une cliente partait dans Matomo), ni `tel:`, ni `http:`, ni liens internes. Le mécanisme (filtrage du suivi automatique ou `trackLink` explicite) relève de l'implémentation, pourvu que la règle soit testée.
- **Aucun suivi des liens dans `/admin`** (ni sortants, ni téléchargements).
- **Garde-fou de non-régression** : un test d'architecture énumère **toutes les routes dont le chemin a un paramètre** (`{…}`) et échoue si l'une n'est pas classée explicitement (« masquée par nettoyage.js » ou « publique, conservée » : aujourd'hui `/piano/{id}` seulement). Toute nouvelle route à paramètre oblige donc à décider de son traitement avant fusion.

### 5. Risque accepté M1 : `matomo.js` dans le back-office

- **Risque :** après l'accord donné par une administratrice, `matomo.js`, servi par un **serveur tiers partagé** (CF2M) et **sans SRI possible** (fichier généré et mis à jour par Matomo, à empreinte variable), s'exécute dans `/admin` avec tous les droits de la page : lecture du DOM (emails et commandes des clientes), envoi de requêtes au nom de l'administratrice (les jetons CSRF à état réduisent mais n'annulent pas ce risque, le script lisant la page). Un serveur Matomo compromis, ou un module d'enregistrement de session activé pour le site 4, suffirait.
- **Décision de l'utilisatrice :** garder Matomo dans `/admin`, **durci** ; l'alternative « pas de Matomo dans `/admin` » est **écartée** par elle.
- **Atténuations :**
  - extensions **HeatmapSessionRecording**, **FormAnalytics** et **MediaAnalytics** neutralisées côté client : les commandes de désactivation de chaque extension sont poussées dans `_paq` **avant** l'insertion de `matomo.js` (noms exacts à reprendre de la documentation Matomo et à couvrir par le test JS) ;
  - pas de suivi des liens dans l'administration (§ 4), titre et adresses masqués ;
  - l'accord est propre à chaque navigateur : une administratrice qui refuse n'exécute jamais `matomo.js` ;
  - **le CF2M doit confirmer par écrit** les extensions actives sur le site 4 (§ 7) ; la neutralisation côté client ne protège pas contre un `matomo.js` modifié.
- **Raison du choix :** connaître l'usage du back-office pendant la démonstration ; risque jugé acceptable pour une préproduction de démonstration aux données fictives ou peu nombreuses, sur une instance gérée par l'organisme de formation.

### 6. Pages légales (`donnees_personnelles` fr, en, ja)

Sections conditionnées à `mesure.estActive` (sans suivi actif, le texte actuel « aucun outil d'analyse, aucune bannière » reste exact) :

- **finalité** (fréquentation, pages vues, provenance) et **base légale : consentement** (art. 6.1.a RGPD) ;
- **destinataire** : le CF2M **héberge Matomo pour l'éditrice** ; **aucune promesse** de contrat de sous-traitance, d'anonymisation des adresses IP ni de durée de conservation tant qu'elles ne sont pas obtenues (§ 7) ;
- **données transmises** après accord, avec le nettoyage du § 4 (adresse sans requête ni identifiant, titre, référent, liens sortants `https://`, IP, caractéristiques du navigateur) ; back-office compris ;
- **cookies**, les trois : `_pk_id` (**6 mois**), `_pk_ses` (**30 min**), `_pk_ref` (**6 mois**), déposés seulement après accord, et la clé `consentement_mesure` (6 mois) ; plus de « deux cookies » ni de « 13 mois » (correctif M3) ;
- **liens sortants** : le clic sur un lien vers un autre site est signalé (adresse de destination nettoyée) ;
- **retrait du consentement** : « Gérer les cookies » puis « Refuser », effet immédiat dans tous les onglets, cookies effacés ; ou réglages du navigateur ;
- la liste des tiers et la mention « votre navigateur ne contacte que le site lui-même » sont nuancées : **sans votre accord**.

Les gabarits anglais et japonais reprennent ces points (« seule la version française fait foi », ADR 0010). Toute relecture des textes légaux reste à faire par l'utilisatrice.

### 7. À obtenir du CF2M (bloquant pour une mise en avant publique, pas pour l'activation de la démo)

1. **Anonymisation des adresses IP** sur au moins **2 octets** dans Matomo (site 4 ou global).
2. **Durée de conservation** des données brutes et des rapports.
3. **Liste écrite des extensions actives** sur le site 4 (confirmation que HeatmapSessionRecording, FormAnalytics, MediaAnalytics, et tout module de relecture de session, sont absents ou désactivés).
4. **Contrat de sous-traitance** (art. 28 RGPD) ou engagement équivalent.
5. **Origine du site 4 fixée à `laetitia.cf2m.tech`** (URL du site et exclusion des autres domaines dans Matomo), pour éviter des données injectées par un autre site.

Quand ces points sont obtenus, les pages légales sont complétées (durée, anonymisation, contrat) ; d'ici là, elles n'affirment rien de ce qui n'est pas confirmé.

### 8. Invariants préservés

Aucune migration ; aucun changement du workflow `order_process`, de ses événements, de `PaymentGatewayInterface`, des montants en centimes, des UUIDv7 ni du snapshot `OrderItem`. Aucune donnée de mesure n'est stockée par l'application. CSP de l'ADR 0008 inchangée quand le suivi est inactif ; aucune exception à « pas de script en ligne ».

### 9. Tests à écrire ou à compléter

- **Unitaires `MesureAudience`** : les deux vides → inactif sans journal ; un seul vide, `http://`, sans `/` final, avec requête, fragment, identifiants, espace, `;`, `,`, port `65536` ou `99999` → inactif **avec avertissement** ; port `65535` accepté ; identifiant `0`, négatif, non numérique → inactif ; `origine()` sans chemin, avec port.
- **Unitaires `PolitiqueMesureSubscriber::completer()`** : ajout aux trois directives, autres directives intactes, directive absente non créée, idempotence ; **écouteur** : les deux en-têtes (bloquant et Report-Only) complétés, rien si inactif, rien sur une sous-requête.
- **Fonctionnels** : suivi actif → `<meta name="mesure-audience">`, bandeau (fr, `/en/`, `/ja/`) et origine dans la CSP ; inactif → ni meta, ni bandeau, ni origine ; back-office actif → module `mesure`, configuration, bandeau **en français** et entrée « Gérer les cookies » ; page « Données personnelles » active → `_pk_id`, `_pk_ses`, `_pk_ref`, 6 mois, liens sortants, retrait.
- **Architecture** : test qui énumère les routes à paramètres et exige leur classement (§ 4).
- **JavaScript** (`tests/Js/mesure.test.mjs`, lancé par `node --test` dans un conteneur `node:22-alpine`, pas de `node` dans le conteneur `php`) : nettoyage (requête, jetons, UUID, `entityId`, `/piano/<uuid>` conservé, préfixes de langue, titre « Administration », référents interne et externe), filtre des liens sortants (`https://` externe seulement, jamais `mailto:`), consentement (6 mois, choix illisible, futur ou périmé), et, avec une `_paq` factice : ordre `requireConsent` puis désactivation des extensions puis chargement, `setConsentGiven` à l'accord, `forgetConsentGiven` + `deleteCookies` au refus sans rechargement, `setVisitorCookieTimeout` à 6 mois, `setSecureCookie`, aucun suivi des liens sous `/admin`.
- **Compose** : la CI valide `deploiement/dokploy/compose.yaml` ; contrôle que `MATOMO_URL=` vide donne une valeur vide (forme `${VAR-défaut}`).

## Conséquences

- La préproduction contacte un tiers (après accord seulement) et affiche un bandeau ; le reste des environnements est inchangé.
- La CSP n'est plus entièrement statique : un second composant (`PolitiqueMesureSubscriber`) la modifie après nelmio. Toute évolution de la politique ou de nelmio (priorité de son écouteur, noms d'en-têtes) doit être recontrôlée avec ce composant.
- Le back-office exécute, chez les administratrices qui acceptent, un script tiers non vérifiable (M1, risque accepté). Une compromission du Matomo du CF2M devient un incident de sécurité pour la boutique.
- Chaque nouvelle route à paramètre oblige à classer son traitement dans `nettoyage.js` (test d'architecture).
- Les textes légaux dépendent d'informations du CF2M encore manquantes (§ 7) ; ils seront à compléter et à relire par l'utilisatrice (fr, en, ja).
- `docs/devops/vps-preprod.md` (partie Dokploy) et `docs/architecture/overview.md` doivent décrire l'activation et la désactivation (`MATOMO_URL=` vide) : à confier à `redacteur-docs`.

## Alternatives écartées

- **Mesure sans cookies** (`disableCookies`, sans bandeau, sous conditions d'exemption) : écartée par l'utilisatrice au profit de statistiques complètes ; elle aurait évité le bandeau et réduit M1 sans le supprimer.
- **Pas de Matomo dans `/admin`** : supprimait M1 ; **écartée par l'utilisatrice** (§ 5).
- **Snippet Matomo en ligne avec nonce** : fonctionne avec la CSP, mais réintroduit un script en ligne et mêle configuration et code ; la balise meta + module AssetMapper garde la règle « aucun script en ligne » (ADR 0008).
- **Origine Matomo écrite dans `nelmio_security.yaml`** : elle serait autorisée même suivi inactif (dev, test, VPS) et ne pourrait pas suivre la variable d'environnement ; l'ajout dynamique la limite aux cas où elle sert.
- **Copie locale ou proxy de `matomo.js`** (servi par notre nginx, avec SRI) : supprimerait la dépendance d'exécution au serveur tiers, mais demande de suivre les versions de Matomo à la main et une configuration de proxy en plus ; disproportionné pour une démo, à reconsidérer si le site devient public au-delà de la préproduction.
- **Refus par rechargement de la page** (première version) : perd la saisie en cours et ne couvre pas les autres onglets ; remplacé par `forgetConsentGiven` + `deleteCookies` + écouteur `storage`.
- **Choix mémorisé dans un cookie** : envoyé au serveur à chaque requête sans utilité ; `localStorage` suffit, le serveur n'a jamais besoin de connaître le choix.
- **Matomo Tag Manager** : un conteneur de balises tiers exécuterait du code configurable à distance, aggravant M1.
- **Erreur au démarrage sur une valeur invalide** : mettrait la boutique hors ligne pour une faute de frappe ; le repli sans suivi est plus sûr.
- **`${MATOMO_URL:-…}`** (avec deux-points) : rendait impossible la désactivation par une valeur vide (§ 1).
- **Durée de 13 mois pour `_pk_id`** (défaut Matomo) : plus longue que la durée de validité du choix ; alignée sur 6 mois.

## Choix produit ouverts (non tranchés)

- Démarches et réponses du CF2M (§ 7), et attitude si le contrat de sous-traitance ou l'anonymisation IP ne sont pas obtenus (maintien, passage à la mesure sans cookies ou arrêt).
- Relecture des textes du bandeau et de la page « Données personnelles » en anglais et en japonais.
- Mesure éventuelle sur une future production (hors préproduction) : non décidée.

## Amendements

### Amendement 1 — Écarts de l'implémentation (2026-12-16)

Constatés par `dev-symfony` à la fin des correctifs de l'audit. Ils l'emportent sur le texte des paragraphes cités.

1. **Journalisation (§ 1).** Une configuration mal formée est journalisée au niveau **`error`**, et non en avertissement, **une seule fois par processus**. Une valeur vide ne journalise rien. **Raison :** en production, le gestionnaire `fingers_crossed` (`action_level: error`) jette les niveaux inférieurs ; un avertissement serait perdu, et la désactivation passerait inaperçue.
2. **Liens sortants (§ 4).** Quand la cible d'un lien sortant ou d'un téléchargement ne commence pas par `https://` (`mailto:`, `tel:`, `http:`, `ftp:`…), **toute la requête est neutralisée** (`rec=0`). Une cible `https://` est réduite à **son origine et son chemin**. Les liens `mailto:` et `tel:` portent en plus la classe **`matomo_ignore`**. **Raison :** retirer seulement le paramètre du lien transformerait la requête en **page vue factice** ; la classe `matomo_ignore` empêche Matomo de traiter ces liens dès le départ.
3. **Retrait du consentement dans le back-office (§ 2).** L'entrée de menu « Gérer la mesure d'audience » est repérée par la **classe `mesure-gerer`**, et non par l'attribut `data-mesure-gerer`. **Raison :** EasyAdmin n'accepte pas d'attribut `data-*` sur une entrée `MenuItem::linkToUrl()`.
4. **Tests JavaScript (§ 9).** Il s'agit d'un script **`node:assert`**, lancé par **`sh tests/Js/lancer.sh`** dans un conteneur `node:22-alpine` jetable, et non par `node --test`. Ce script **ne tourne pas encore en CI**. **Raison :** il ne demande aucune dépendance et aucun lanceur de test. L'intégration à la CI est reportée : l'utilisatrice l'ajoutera dans une autre session.
5. **Liens retenus (§ 4).** C'est **Matomo qui décide** de ce qui est un lien sortant ou un téléchargement. Le filtre accepte tout lien `https://` qu'il envoie, **téléchargements du site compris**. Le § 4 disait « vers une autre origine » seulement. **Raison :** reproduire la classification de Matomo serait fragile. Les cibles sont de toute façon réduites à leur origine et leur chemin (point 2), sans requête ni jeton.

**Réserves :**

- **Noms des commandes de désactivation (§ 5).** Seul `HeatmapSessionRecording::disable` est confirmé par la documentation de Matomo. `FormAnalytics::disableFormAnalytics` et `MediaAnalytics::disableMediaAnalytics` restent **à confirmer**, auprès du CF2M ou dans la documentation. Le `matomo.js` du CF2M ignore une commande inconnue sans erreur : un nom faux laisserait l'extension active, en silence. La confirmation écrite des extensions actives (§ 7, point 3) reste donc indispensable.
- **Cookie `mtm_consent_removed`.** `forgetConsentGiven` pose ce cookie, mais il est **effacé aussitôt après** par l'effacement des cookies du refus. Il n'est donc pas listé dans la page légale. Si cet effacement change un jour, il faudra l'ajouter au tableau des cookies.
