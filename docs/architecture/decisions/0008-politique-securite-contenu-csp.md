# 0008 — Politique de sécurité du contenu (CSP) par nonce

[Retour à l'accueil](../../../README.md)

- **Date :** 2026-12-04
- **Statut :** acceptée le 2026-12-04 par l'utilisatrice (telle que proposée, § 10), amendée le 2026-12-16 (amendement 1, ADR 0015)
- **Auteur :** agent `architecte`
- **Liens :** ADR 0007 (back-office EasyAdmin) ; audit de l'étape 7 (M2 : CSP complète et HSTS) ; audit de sécurité de l'étape 12 ; `PLAN.md` étapes 12 et 13 ; `docker/nginx/security-headers.conf`

## Contexte

L'audit de l'étape 7 (M2) a reporté la CSP complète « avant la préproduction ». Aujourd'hui, seule `frame-ancestors 'none'` est envoyée, par nginx (`docker/nginx/security-headers.conf`, avec `X-Frame-Options`, `nosniff`, `Referrer-Policy`). L'audit de l'étape 12 propose une politique complète par nonce. État constaté dans le code le 2026-12-04 :

- **Script en ligne** : `templates/base.html.twig` l. 9, le script anti-flash du thème (lit `localStorage.theme`, pose `data-theme` sur `<html>` avant l'affichage). C'est le seul `<script>` en ligne de nos gabarits. Aucun gestionnaire en ligne (`onclick=`…) ni lien `javascript:`, ni chez nous ni dans les gabarits d'EasyAdmin.
- **Importmap** : `{{ importmap('app') }}` émet un `<script type="importmap">` en ligne, des `<link rel="modulepreload">` et un `<script type="module">import 'app'</script>` en ligne ; `ImportMapRenderer` accepte l'option `nonce` et la propage au polyfill.
- **Polyfill** : `framework.asset_mapper.importmap_polyfill` n'est pas défini, donc la valeur par défaut charge `es-module-shims` depuis `https://ga.jspm.io/…` (ressource tierce, contraire au choix « aucune ressource externe »).
- **CSS importé en JavaScript** : `assets/app.js` fait `import './styles/app.css'` et `assets/controllers.json` auto-importe `@symfony/ux-live-component/dist/live.min.css`. `ImportMapRenderer` (l. 86-91) rend chaque CSS préchargé en `<link rel="stylesheet">` **et** fait pointer son entrée d'importmap vers `data:application/javascript,` (module vide). Sans `data:` dans `script-src`, l'import échoue et, l'import étant statique, **tout `app.js` échoue** (Stimulus, Turbo, Live, thème, son).
- **Attributs `style`** dans nos gabarits HTML : `templates/catalogue/_clavier.html.twig` l. 39 (`style="--pos: N"` sur les 20 touches noires, lu par `left: calc(var(--pos) …)` dans `app.css`) et `templates/catalogue/_image.html.twig` l. 10 (`style="aspect-ratio: W / H"` sur l'emplacement sans photo ; trois couples seulement : 400×300, 900×675, 150×150). Les gabarits `templates/emails/` en contiennent aussi, mais la CSP ne s'applique pas aux emails.
- **Modifications de style par JavaScript** : `live_controller.js` (morphing) passe par `element.style.setProperty()` (CSSOM, non soumis à la CSP) ; Turbo lit `<meta name="csp-nonce">` pour la barre de progression et les scripts qu'il réactive.
- **EasyAdmin 5.10.4** : `layout.html.twig`, `_js_assets.html.twig`, `crud/new.html.twig`, `_theme_picker_script.html.twig` utilisent `{% guard function csp_nonce %}` ; la garde est résolue **à la compilation** du gabarit (il faut vider le cache Twig après l'installation du bundle qui fournit la fonction). Restent sans nonce possible : `crud/edit.html.twig` l. 23 et `page/login.html.twig` (des `<script src>` du même domaine, autorisés par `'self'`) ; des attributs `style` dans `crud/form_theme.html.twig` l. 385 (`<img style="cursor: initial">` du widget d'image Vich, que nous utilisons), `components/Flag.html.twig`, `crud/field/color.html.twig`, `crud/field/code_editor.html.twig` (non utilisés), et du HTML injecté par le JavaScript d'EasyAdmin.
- **Ressources** : aucune police distante, aucun `url()` dans `app.css` ; Bootstrap (EasyAdmin) utilise des images SVG en `data:` ; le son des pianos est synthétisé par Web Audio (aucun fichier, aucun worker) ; Live et Turbo ne contactent que le même domaine ; pas de manifeste.
- `nelmio/security-bundle` n'est pas installé. WebProfilerBundle (dev, test) sait compléter une CSP existante avec ses propres nonces (`ContentSecurityPolicyHandler`).

## Décision

### 1. Qui pose quoi

| En-tête | Posé par | Étape |
|---------|----------|-------|
| `Content-Security-Policy-Report-Only` (politique complète, § 3) | Symfony, `nelmio/security-bundle` | 12 |
| `Content-Security-Policy` (même politique, bloquante) | Symfony, `nelmio/security-bundle` | 13 |
| `Content-Security-Policy: frame-ancestors 'none'` | nginx (inchangé) | déjà en place |
| `X-Frame-Options`, `X-Content-Type-Options`, `Referrer-Policy` | nginx (inchangé) | déjà en place |
| `Strict-Transport-Security`, `Permissions-Policy`, `Cross-Origin-Opener-Policy` | nginx, bloc TLS de préproduction | 13 |

- La CSP vient de Symfony parce que le **nonce change à chaque requête** et doit être connu de Twig : nginx ne peut pas le produire.
- L'en-tête `frame-ancestors` de nginx est **conservé** : il protège aussi les réponses qui ne passent pas par Symfony (fichiers statiques, pages d'erreur nginx). Deux en-têtes CSP bloquants s'additionnent (le navigateur applique les deux, donc l'intersection) ; comme celui de nginx ne contient que `frame-ancestors`, le cumul est sans conflit. La politique Symfony répète `frame-ancestors 'none'` pour rester complète seule.
- Les en-têtes généraux de nginx restent à nginx ; les options équivalentes de nelmio (clickjacking, `nosniff`, referrer, `forced_ssl`…) sont **désactivées** pour ne pas doubler les en-têtes.

### 2. Bundle : `nelmio/security-bundle`

- Installation `composer require nelmio/security-bundle` (version 3.x compatible Symfony 7.4, à confirmer par Composer), configuration écrite à la main dans `config/packages/nelmio_security.yaml` (recette `recipes-contrib` non activée, comme Vich et Liip ; enregistrer le bundle dans `config/bundles.php`).
- Il fournit la fonction Twig `csp_nonce('script'|'style')`, ajoute les nonces effectivement demandés à l'en-tête, et sépare les sections `report` (Report-Only) et `enforce` (bloquant), ce qui rend le passage de l'étape 12 à l'étape 13 trivial (déplacer la politique d'une section à l'autre).
- Après installation : `cache:clear` (dev et test) pour que les gardes `{% guard function csp_nonce %}` d'EasyAdmin soient recompilées dans la branche avec nonce.
- Réglages : `compat_headers: false` (pas de `X-Content-Security-Policy` obsolète), `browser_adaptive` désactivé, `level1_fallback: false`, `content_types` par défaut.

### 3. Politique

```
default-src 'none';
script-src 'self' 'nonce-…';
style-src 'self' 'nonce-…';
img-src 'self' data:;
font-src 'self';
connect-src 'self';
manifest-src 'self';
form-action 'self';
frame-ancestors 'none';
base-uri 'none';
object-src 'none';
report-uri /csp-rapport
```

- `upgrade-insecure-requests` : ajouté **seulement en préproduction HTTPS** (`when@prod` ou variable d'environnement), jamais en dev HTTP.
- **Jamais** `data:`, `'unsafe-inline'`, `'unsafe-eval'` ni `'strict-dynamic'` dans `script-src`. `'strict-dynamic'` est inutile : tous les modules viennent de `'self'`.
- `style-src-attr` : **absent** de la politique de l'étape 12 (voir § 6).
- `form-action 'self'` : la passerelle simulée poste sur le même domaine. Le futur Stripe en mode test (redirection vers une page hébergée, pas de formulaire posté vers Stripe) ne demande pas d'exception ; si un jour Stripe.js est intégré, une nouvelle ADR élargira `script-src`, `frame-src` et `connect-src`.

### 4. Nonce plutôt qu'empreintes

Nonce par requête pour tous les `<script>` et `<style>` en ligne (importmap, EasyAdmin), dans `base.html.twig` :

- `{{ importmap('app', {'nonce': csp_nonce('script')}) }}` ;
- `<meta name="csp-nonce" content="{{ csp_nonce('script') }}">` dans `<head>` (Turbo) ;
- `framework.asset_mapper.importmap_polyfill: false` : les navigateurs visés gèrent les importmaps nativement, et le polyfill tiers disparaît.

Contrainte acceptée : une page portant un nonce ne doit **jamais** être servie depuis un cache partagé (aucun cache HTTP n'est en place ; à garder en tête si un reverse proxy est ajouté). Les instantanés de Turbo ne réexécutent pas les scripts, ce qui est compatible.

### 5. Script anti-flash du thème : fichier statique synchrone

- Déplacé dans `public/js/theme-init.js` (contenu identique, script classique et non module), chargé par `<script src="/js/theme-init.js"></script>` **synchrone**, en tête de `<head>`, avant toute feuille de style. Couvert par `'self'`, ni nonce ni empreinte à maintenir.
- Hors AssetMapper volontairement : un fichier versionné par AssetMapper serait aussi possible (`asset('theme-init.js')`), mais un nom fixe dans `public/js/` reste lisible et suffit pour 200 octets ; le coût est une absence d'empreinte de version dans l'URL (cache navigateur : sans importance pour un fichier qui ne change pas).
- `public/js/` est versionné (contrairement à `public/uploads/` et `public/media/`) ; nginx le sert directement.

### 6. CSS et attributs `style`

**Feuilles de style** : ne plus importer de CSS depuis JavaScript.

- Retirer `import './styles/app.css'` d'`assets/app.js` ; ajouter dans le bloc `stylesheets` de `base.html.twig` `<link rel="stylesheet" href="{{ asset('styles/app.css') }}">`.
- Passer l'auto-import `@symfony/ux-live-component/dist/live.min.css` à `false` dans `assets/controllers.json` et charger la feuille par `<link rel="stylesheet" href="{{ asset('@symfony/ux-live-component/live.min.css') }}">` (chemin logique à confirmer par `debug:asset-map`) — ou, plus simple, recopier sa règle unique (`[data-loading]…{display:none}`) dans `app.css` ; `dev-symfony` choisit et le note.
- Résultat attendu : plus aucune entrée `data:application/javascript,` dans l'importmap rendu (vérifiable par test).

**Attributs `style` de nos gabarits** : supprimés.

- Clavier : `style="--pos: N"` remplacé par `data-pos="N"` ; `clavier_controller.js` pose la variable à la connexion (`touche.style.setProperty('--pos', touche.dataset.pos)`, CSSOM non soumis à la CSP). Le clavier n'est rendu correctement qu'avec JavaScript, ce qui est déjà le cas pour le jouer.
- Emplacement sans photo : `style="aspect-ratio: …"` remplacé par une classe par format (`placeholder--carte` 4/3, `placeholder--detail` 4/3, `placeholder--vignette` 1/1) ou, plus simplement, une seule règle `aspect-ratio` déduite des attributs `width`/`height` passés au gabarit ; aucune donnée utilisateur n'est en jeu.

**`style-src-attr 'unsafe-inline'`** : **non accordé d'emblée, ni au site ni au back-office**.

- À l'étape 12 (Report-Only), la politique ne l'a pas : les rapports recensent exactement les attributs `style` qui seraient bloqués (attendus : `cursor: initial` du widget Vich et le HTML injecté par le JavaScript d'EasyAdmin).
- À l'étape 13 : si les violations restantes sont cosmétiques (cas attendu : un curseur), la politique bloquante reste sans `style-src-attr` ; sinon, ajout de `style-src-attr 'unsafe-inline'` **pour tout le site** (une CSP par chemin demanderait de réécrire l'en-tête de nelmio, complexité injustifiée), avec mention dans cette ADR. Le risque résiduel de cette exception est faible : un attribut `style` injecté suppose déjà une injection HTML (échappement Twig actif), et ses `url()` restent bornées par `img-src 'self' data:` et `font-src 'self'`.
- Un test empêche la réapparition d'attributs `style` dans `templates/` hors `templates/emails/` (§ 9).

### 7. Rapports de violation : route de collecte journalisée et limitée

Utile même dans un bac à sable : sans rapport, le mode Report-Only ne laisse de trace que dans la console du navigateur de qui regarde ; avec, les violations du back-office et des parcours de test deviennent visibles dans les journaux avant de passer en bloquant.

- Directive `report-uri /csp-rapport` (seule comprise par tous les navigateurs, Firefox compris). `report-to` / `Reporting-Endpoints` non utilisé pour l'instant (support inégal, et l'un ne remplace pas l'autre partout) ; la route accepte néanmoins les deux formats de corps (`application/csp-report` et `application/reports+json`) pour pouvoir l'ajouter sans la modifier.
- **Contrôleur maison** `App\Controller\RapportCspController`, route `POST /csp-rapport` (`app_rapport_csp`), plutôt que le contrôleur de nelmio, pour maîtriser la limite de débit, la taille et le contenu journalisé :
  - limiteur `rapport_csp` dans `config/packages/rate_limiter.yaml`, `sliding_window`, 30 par minute et par IP ; au-delà : 204 sans journaliser (inutile de signaler un dépassement au navigateur) ;
  - corps refusé au-delà de 8 Kio (413), JSON invalide ignoré (204) ;
  - journalisation sur un canal Monolog `csp` (niveau `warning`) des seuls champs utiles, tronqués à 255 caractères : chemin du document (sans chaîne de requête, qui peut contenir des jetons de réinitialisation ou de vérification), directive violée (`effective-directive`), `blocked-uri` réduite à son origine ou à `inline`/`eval`/`data`, fichier source et ligne ; jamais l'extrait de code (`script-sample`) ni l'IP en clair ;
  - réponse 204, aucune écriture en base, aucune session démarrée (route publique, pas d'accès à la session ni au jeton), aucun CSRF (le navigateur envoie les rapports sans cookies).
- Gardée à l'étape 13 (violations réelles en préproduction), avec en plus `client_max_body_size 16k` sur la `location = /csp-rapport` de nginx.

### 8. Plan de déploiement

**Étape 12 (dev, Report-Only)** — `dev-symfony` puis `testeur`, `verificateur` :

1. Installer et configurer nelmio (section `report` seule), `cache:clear`.
2. `importmap_polyfill: false` ; nonce sur `importmap()` ; `<meta name="csp-nonce">`.
3. `public/js/theme-init.js` synchrone ; suppression du script en ligne.
4. CSS en `<link>` (`app.css`, `live.min.css`) ; plus d'import CSS en JS.
5. Clavier `data-pos` + `style.setProperty` ; emplacement sans photo par classe.
6. Route `/csp-rapport`, limiteur, canal `csp`.
7. Parcours manuel complet (catalogue, panier Live, commande, paiement, compte, back-office : création et édition d'un piano avec image, transitions, comptes) avec la console ouverte, puis lecture du journal `csp` ; consigner les violations restantes.

**Étape 13 (préproduction HTTPS, bloquant)** — `devops`, `dev-symfony`, `auditeur-securite` :

1. Déplacer la politique de `report` à `enforce` (garder éventuellement une section `report` plus stricte pour essayer un durcissement) ; trancher `style-src-attr` selon les rapports de l'étape 12 (§ 6) ; ajouter `upgrade-insecure-requests`.
2. nginx TLS : `Strict-Transport-Security: max-age=300` le temps de valider HTTPS, puis `max-age=31536000; includeSubDomains` (**sans** `preload`, engagement difficilement réversible pour un domaine de démonstration) ; `Permissions-Policy` restrictive (`camera=(), microphone=(), geolocation=(), payment=()`… à affiner) ; `Cross-Origin-Opener-Policy: same-origin`.
3. Vérifier qu'aucune route de profiler ou `admin_ea_ui_kit_*` n'est exposée en `prod` (point ouvert de l'audit de l'étape 11).

### 9. Tests à écrire

- **Fonctionnel** : `GET /` porte un en-tête `Content-Security-Policy-Report-Only` contenant `default-src 'none'`, `script-src 'self' 'nonce-` et `report-uri /csp-rapport`, **sans** `unsafe-inline`, `unsafe-eval` ni `data:` dans `script-src` ; le nonce de l'en-tête est celui des `<script>` en ligne et de `<meta name="csp-nonce">` de la page ; deux requêtes donnent deux nonces différents.
- **Fonctionnel** : la page ne contient plus `ga.jspm.io`, ni `data:application/javascript`, ni de `<script>` en ligne sans `nonce` ; elle contient `<script src="/js/theme-init.js">` avant les feuilles de style et un `<link rel="stylesheet">` vers `app.css`.
- **Fonctionnel** : une page du back-office (tableau de bord, connecté en administrateur) porte l'en-tête, et ses `<script>`/`<style>` en ligne ont le nonce de l'en-tête (preuve que les gardes EasyAdmin sont actives).
- **Fonctionnel** : le détail d'un piano contient `data-pos` et aucun `style="--pos`.
- **Architecture** : aucun attribut `style="` dans `templates/` hors `templates/emails/` et `templates/bundles/` (liste blanche explicite si besoin).
- **Fonctionnel, rapport** : POST valide (`application/csp-report`) → 204 et une entrée sur le canal `csp` sans chaîne de requête ; corps de plus de 8 Kio → 413 ; JSON invalide → 204 sans journal ; GET → 405 ; au-delà de 30 rapports par minute → 204 sans journal (cache du limiteur vidé avant chaque test, comme `AideAuthentification`) ; aucun cookie de session dans la réponse.
- **Unitaire** : l'assainisseur de rapport (chemin sans requête, `blocked-uri` réduite, troncature).

## Conséquences

- Le site et le back-office passent sous une CSP sans `'unsafe-inline'` pour les scripts ; la principale protection contre l'exécution de script injecté s'ajoute à l'échappement Twig.
- Plus aucune ressource tierce (polyfill jspm retiré).
- Le chargement du CSS ne dépend plus de JavaScript (meilleur aussi sans JS) ; il faut veiller à ne plus jamais importer de CSS depuis un module (rappel dans `docs/architecture/overview.md`).
- Une dépendance de plus (`nelmio/security-bundle`) ; ses options autres que la CSP restent désactivées.
- Chaque montée de version d'EasyAdmin peut ajouter des scripts ou styles en ligne : à recontrôler (journal `csp` et test du back-office), comme la surcharge des messages flash (ADR 0007).
- Toute future intégration tierce (Stripe.js, statistiques, polices) exigera une révision explicite de la politique, ce qui est voulu.
- Aucun impact sur le schéma, le workflow `order_process`, les événements, les montants en centimes, les UUIDv7, le snapshot `OrderItem` ni `PaymentGatewayInterface`.

## Alternatives écartées

- **Écouteur `kernel.response` maison** pour poser la CSP : il faudrait aussi écrire la fonction Twig `csp_nonce` (attendue sous ce nom par EasyAdmin), la collecte des nonces demandés et la bascule Report-Only / bloquant ; nelmio le fait, est maintenu et reconnu par WebProfilerBundle.
- **CSP posée par nginx** : impossible avec un nonce (valeur par requête connue seulement de Twig) ; une politique statique imposerait `'unsafe-inline'` ou des empreintes figées.
- **Empreintes (`'sha256-…'`) au lieu du nonce** : l'importmap en ligne change à chaque modification d'un fichier versionné, et les scripts en ligne d'EasyAdmin changent à chaque version ; il faudrait recalculer les empreintes à chaque déploiement. EasyAdmin est déjà prévu pour un nonce.
- **Nonce ou empreinte pour le script anti-flash** : fonctionnerait, mais un fichier `'self'` supprime le seul script en ligne qui nous appartient, sans maintenance ; le coût (une requête synchrone de 200 octets, mise en cache) est négligeable.
- **Script anti-flash en module ou `defer`** : s'exécuterait après le premier affichage, d'où le flash qu'il doit justement empêcher.
- **Ajouter `data:` à `script-src`** pour garder les imports CSS : `data:` permet à un attaquant capable d'injecter une balise `<script src="data:…">` d'exécuter du code, ce qui annule la protection.
- **Garder le polyfill avec `https://ga.jspm.io` dans `script-src`** : ressource tierce chargée à chaque visite, contraire au choix « aucune ressource externe », et inutile pour des navigateurs récents.
- **`style-src 'unsafe-inline'`** : ignoré dès qu'un nonce est présent dans la même directive, et inutile puisque les `<style>` en ligne d'EasyAdmin portent le nonce.
- **`style-src-attr 'unsafe-inline'` accordé d'emblée** : on ne saurait jamais s'il est nécessaire ; la phase Report-Only permet de le décider sur pièces.
- **Politique distincte pour `/admin`** : demande de réécrire l'en-tête produit par nelmio selon le chemin ; complexité non justifiée par l'écart attendu (un curseur).
- **Aucun rapport (console seulement)** : le passage en bloquant se ferait à l'aveugle pour les parcours non rejoués à la main.
- **Contrôleur de rapport de nelmio** : pas de limite de débit et journalisation du rapport complet (dont `script-sample` et l'URL complète du document, qui peut contenir un jeton) ; le contrôleur maison est court et maîtrisé.
- **`report-to` seul** : non pris en charge par tous les navigateurs ; `report-uri` reste la base commune.
- **HSTS avec `preload`** : quasi irréversible pour un domaine de démonstration.

## 10. Points à valider par l'utilisatrice

1. Passage en deux temps (Report-Only à l'étape 12, bloquant à l'étape 13) — recommandé.
2. Route de collecte `/csp-rapport` (journal seulement, limitée) — recommandé ; alternative : console du navigateur uniquement.
3. Repli `style-src-attr 'unsafe-inline'` global à l'étape 13 si les rapports montrent des blocages non cosmétiques dans le back-office — recommandé, plutôt qu'une surcharge des gabarits d'EasyAdmin.
4. Fichier `public/js/theme-init.js` pour le script anti-flash — recommandé.

## Amendements

### Amendement 1 — Origine Matomo ajoutée dynamiquement (2026-12-16, ADR 0015)

- Quand la mesure d'audience est active (préproduction Dokploy, `MATOMO_URL` et `MATOMO_SITE_ID` valides), l'écouteur `App\Mesure\PolitiqueMesureSubscriber` (`kernel.response`, priorité -10, après nelmio) ajoute **la seule origine Matomo** à `script-src`, `connect-src` et `img-src`, dans l'en-tête bloquant comme dans le Report-Only. Suivi inactif : la politique de la présente ADR est inchangée. Toujours aucun script en ligne (configuration par balise meta, module AssetMapper). Détails, validation de l'origine et risque accepté M1 : **ADR 0015**.
