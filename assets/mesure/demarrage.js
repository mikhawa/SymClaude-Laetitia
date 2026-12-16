/*
 * Mesure d'audience avec consentement : liaison avec la page. Sans configuration (balise <meta name="mesure-audience">
 * absente : suivi inactif), ce module ne fait rien. Il sert le site public (avec Turbo) et EasyAdmin (sans Turbo).
 *
 *  - aucun accord mémorisé (ou périmé) : le bandeau est affiché, Matomo n'est pas chargé, les cookies Matomo éventuels sont effacés ;
 *  - « Accepter » : matomo.js est chargé (avec `requireConsent`, puis `setConsentGiven`), la page courante est comptée ;
 *  - « Refuser » : `forgetConsentGiven`, cookies effacés, plus aucune page vue, SANS recharger la page ;
 *  - un élément `[data-mesure-gerer]` (pied de page) ou `.mesure-gerer` (menu du back-office) rouvre le bandeau (délégation : survit à Turbo) ;
 *  - le choix est relu avant chaque page vue et à chaque événement `storage` : un refus fait dans un autre onglet s'applique
 *    aussitôt, un accord seulement à la page suivante ;
 *  - une page vue par visite Turbo (`turbo:load`, y compris le premier chargement), jamais deux ;
 *    sans Turbo, une seule page vue au chargement ;
 *  - back-office (/admin) : aucun suivi des liens ni des téléchargements ;
 *  - localStorage inaccessible : le bandeau fonctionne, le choix vaut pour la session de la page seulement.
 */
import { nettoyerReferent, nettoyerUrl, titreAnonymise } from './nettoyage.js';
import { CLE, ecrireChoix, lireChoix } from './consentement.js';
import { chargerMatomo, donnerConsentement, effacerCookies, retirerConsentement, suivrePage } from './matomo.js';

/** Pied de page du site public (attribut) ou entrée de menu du back-office (classe posée par EasyAdmin sur l'élément de menu). */
const SELECTEUR_GERER = '[data-mesure-gerer], .mesure-gerer';
/** Élément à focaliser pour « Gérer » : le bouton du pied de page, ou le lien `a` de l'entrée du menu du back-office. */
const SELECTEUR_FOCUS_GERER = '[data-mesure-gerer], .mesure-gerer a, a.mesure-gerer';

const meta = document.querySelector('meta[name="mesure-audience"]');

if (meta !== null) {
    const url = meta.content;
    const identifiantSite = meta.dataset.siteId;
    const origineSite = window.location.origin;
    const estAdmin = window.location.pathname.split('/')[1] === 'admin';
    const bandeau = () => document.getElementById('mesure-bandeau');
    let actif = false;
    let precedente = null;
    let focusAvant = null;
    let choixDeSession = null;
    // Turbo est chargé de façon asynchrone par Stimulus : on ne le détecte pas, on lit le réglage de la page.
    // EasyAdmin pose data-turbo="false" sur <html> (aucune visite Turbo) ; le site public ne le pose pas.
    const avecTurbo = document.documentElement.dataset.turbo !== 'false';

    /** `window.localStorage` lève une exception si le stockage est bloqué : null dans ce cas. */
    const stockage = () => {
        try {
            return window.localStorage;
        } catch (e) {
            return null;
        }
    };
    const choixCourant = () => lireChoix(stockage()) ?? choixDeSession;

    /** Les liens email ne doivent jamais partir vers Matomo (le filtre de requête est le second garde-fou). */
    const ignorerLiensEmail = () => {
        for (const lien of document.querySelectorAll('a[href^="mailto:" i], a[href^="tel:" i]')) {
            lien.classList.add('matomo_ignore');
        }
    };

    /** Réserve en bas de page la hauteur du bandeau (variable CSS lue par mesure.css), pour qu'il ne masque pas le pied de page. */
    let observateur = null;
    const mesurerBandeau = () => {
        const element = bandeau();
        if (element === null || typeof ResizeObserver === 'undefined') {
            return;
        }
        observateur?.disconnect();
        observateur = new ResizeObserver(() => {
            document.documentElement.style.setProperty('--mesure-bandeau-hauteur', `${Math.ceil(element.getBoundingClientRect().height) + 32}px`);
        });
        observateur.observe(element);
    };

    const afficher = (prendreLeFocus) => {
        const element = bandeau();
        if (element !== null) {
            element.hidden = false;
            mesurerBandeau();
            if (prendreLeFocus) {
                focusAvant = document.activeElement;
                element.focus();
            }
        }
    };

    const masquer = () => {
        const element = bandeau();
        if (element !== null) {
            element.hidden = true;
        }
    };

    /** Après un choix : le focus revient à l'élément qui l'avait avant l'ouverture, sinon au bouton « Gérer ». */
    const rendreLeFocus = () => {
        const cible = focusAvant !== null && document.contains(focusAvant) ? focusAvant : document.querySelector(SELECTEUR_FOCUS_GERER);
        focusAvant = null;
        cible?.focus();
    };

    const activer = () => {
        actif = true;
        chargerMatomo(url, identifiantSite, !estAdmin);
        donnerConsentement();
        ignorerLiensEmail();
    };

    const arreter = () => {
        actif = false;
        retirerConsentement();
    };

    /** Aligne l'état du suivi et du bandeau sur le choix mémorisé (relu à chaque appel). */
    const synchroniser = () => {
        const choix = choixCourant();
        if (choix === 'accepte') {
            masquer();
            if (!actif) {
                activer();
            }

            return;
        }
        if (actif) {
            arreter();
        } else {
            effacerCookies();
        }
        if (choix === null) {
            afficher(false);
        } else {
            masquer();
        }
    };

    /** Une visite : relit le choix, met à jour la « page précédente » et compte la page si le suivi est actif. */
    const visite = () => {
        synchroniser();
        const courante = nettoyerUrl(window.location.href, origineSite);
        if (actif) {
            ignorerLiensEmail();
            const referent = precedente ?? nettoyerReferent(document.referrer, origineSite);
            suivrePage(courante, referent, titreAnonymise(document.title, courante));
        }
        precedente = courante;
    };

    const choisir = (choix) => {
        if (!ecrireChoix(stockage(), choix)) {
            choixDeSession = choix;
        } else {
            choixDeSession = null;
        }
        masquer();
        if (choix === 'accepte') {
            if (!actif) {
                activer();
                // La page courante est la première comptée ; `precedente` vaut déjà la page d'avant (ou rien).
                const courante = nettoyerUrl(window.location.href, origineSite);
                suivrePage(courante, precedente ?? nettoyerReferent(document.referrer, origineSite), titreAnonymise(document.title, courante));
                precedente = courante;
            }
        } else if (actif) {
            arreter();
        } else {
            effacerCookies();
        }
        rendreLeFocus();
    };

    document.addEventListener('click', (evenement) => {
        const cible = evenement.target instanceof Element ? evenement.target : null;
        const choix = cible?.closest('[data-mesure-choix]');
        if (choix !== null && choix !== undefined) {
            evenement.preventDefault();
            choisir(choix.dataset.mesureChoix);

            return;
        }
        if (cible?.closest(SELECTEUR_GERER)) {
            evenement.preventDefault();
            afficher(true);
        }
    });

    // Choix modifié dans un autre onglet : un refus (ou un retrait) s'applique aussitôt ici. Un accord, lui, n'active
    // pas le suivi tout de suite : il prend effet à la page suivante de cet onglet (jamais de script tiers chargé sans
    // geste dans l'onglet ; voir visite()). Le bandeau est seulement masqué.
    window.addEventListener('storage', (evenement) => {
        if (evenement.key !== CLE && evenement.key !== null) {
            return;
        }
        if (choixCourant() === 'accepte') {
            masquer();
        } else {
            synchroniser();
        }
    });

    const demarrer = () => {
        // Sans accord valide, aucun cookie de mesure ne doit subsister (accord périmé, refus, cookies d'une session passée).
        synchroniser();
        if (avecTurbo) {
            // Le premier turbo:load suit le chargement initial : pas de page vue directe, donc pas de double comptage.
            document.addEventListener('turbo:load', visite);
        } else {
            visite();
        }
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', demarrer, { once: true });
    } else {
        demarrer();
    }
}
