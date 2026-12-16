/*
 * Mesure d'audience avec consentement : liaison avec la page. Sans configuration (balise <meta name="mesure-audience">
 * absente : suivi inactif), ce module ne fait rien. Il sert le site public (avec Turbo) et EasyAdmin (sans Turbo).
 *
 *  - aucun accord mémorisé (ou périmé) : le bandeau est affiché, Matomo n'est pas chargé ;
 *  - « Accepter » : matomo.js est chargé, la page courante est comptée ;
 *  - « Refuser » : cookies Matomo effacés ; si Matomo était chargé, la page est rechargée pour l'arrêter complètement ;
 *  - un élément `[data-mesure-gerer]` (pied de page, menu du back-office) rouvre le bandeau (délégation : survit à Turbo) ;
 *  - une page vue par visite Turbo (`turbo:load`, y compris le premier chargement), jamais deux ;
 *    sans Turbo, une seule page vue au chargement.
 */
import { nettoyerReferent, nettoyerUrl, titreAnonymise } from './nettoyage.js';
import { ecrireChoix, lireChoix } from './consentement.js';
import { chargerMatomo, effacerCookies, estCharge, suivrePage } from './matomo.js';

/** Pied de page du site public (attribut) ou entrée de menu du back-office (classe posée par EasyAdmin). */
const SELECTEUR_GERER = '[data-mesure-gerer], .mesure-gerer';

const meta = document.querySelector('meta[name="mesure-audience"]');

if (meta !== null) {
    const url = meta.content;
    const identifiantSite = meta.dataset.siteId;
    const origineSite = window.location.origin;
    const bandeau = () => document.getElementById('mesure-bandeau');
    let actif = false;
    let precedente = null;
    // Turbo est chargé de façon asynchrone par Stimulus : on ne le détecte pas, on lit le réglage de la page.
    // EasyAdmin pose data-turbo="false" sur <html> (aucune visite Turbo) ; le site public ne le pose pas.
    const avecTurbo = document.documentElement.dataset.turbo !== 'false';

    const afficher = (prendreLeFocus) => {
        const element = bandeau();
        if (element !== null) {
            element.hidden = false;
            if (prendreLeFocus) {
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

    /** Une visite : met à jour la « page précédente » et compte la page si le suivi est actif. */
    const visite = () => {
        const courante = nettoyerUrl(window.location.href, origineSite);
        if (actif) {
            const referent = precedente ?? nettoyerReferent(document.referrer, origineSite);
            suivrePage(courante, referent, titreAnonymise(document.title, courante));
        }
        precedente = courante;
    };

    const activer = () => {
        actif = true;
        chargerMatomo(url, identifiantSite);
    };

    const choisir = (choix) => {
        ecrireChoix(window.localStorage, choix);
        masquer();
        if (choix === 'accepte') {
            if (!actif) {
                activer();
                // La page courante est la première comptée ; `precedente` vaut déjà la page d'avant (ou rien).
                const courante = nettoyerUrl(window.location.href, origineSite);
                suivrePage(courante, precedente ?? nettoyerReferent(document.referrer, origineSite), titreAnonymise(document.title, courante));
                precedente = courante;
            }

            return;
        }

        const etaitCharge = estCharge();
        actif = false;
        effacerCookies();
        if (etaitCharge) {
            // Matomo, déjà chargé, ne peut pas être déchargé : une page neuve (GET) l'empêche de poursuivre.
            window.location.replace(window.location.href);
        } else {
            const gerer = document.querySelector(SELECTEUR_GERER);
            if (gerer !== null) {
                gerer.focus();
            }
        }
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

    const demarrer = () => {
        if (lireChoix(window.localStorage) === 'accepte') {
            activer();
        } else if (lireChoix(window.localStorage) === null) {
            afficher(false);
        }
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
