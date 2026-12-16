/*
 * Pont vers Matomo (hébergé par le CF2M). Aucun contact avec le serveur Matomo avant `chargerMatomo()`, appelée
 * seulement après un accord explicite. `matomo.js` est servi par l'origine de la configuration (CSP : script-src).
 *
 * Défense en profondeur :
 *  - `requireConsent` : une fois chargé, Matomo n'envoie plus rien tant que `setConsentGiven` n'a pas été appelé, et
 *    plus rien après `forgetConsentGiven` : le refus s'applique sans recharger la page ;
 *  - les extensions qui lisent la page (enregistrement de session, analyse de formulaires, de médias) sont désactivées
 *    avant le chargement. Sans l'extension côté serveur, ces commandes sont sans effet : matomo.js signale seulement
 *    dans la console qu'une méthode est inconnue (vérifié dans le matomo.js du CF2M : aucune de ces extensions n'y figure) ;
 *  - un filtre écarte les requêtes de suivi de lien dont la cible n'est pas en https:// (mailto:, tel:…).
 */
import { filtrerRequete } from './nettoyage.js';

/** Durée de vie du cookie `_pk_id`, en secondes : 6 mois (alignée sur la page « données personnelles »). */
const DUREE_COOKIE_VISITEUR = 15552000;

let charge = false;

function file() {
    window._paq = window._paq || [];

    return window._paq;
}

export function estCharge() {
    return charge;
}

/**
 * Configure puis charge matomo.js (une seule fois). `url` : https://…/ finissant par « / ».
 * `suiviDesLiens` : faux dans le back-office (aucun suivi de liens ni de téléchargements).
 */
export function chargerMatomo(url, identifiantSite, suiviDesLiens) {
    if (charge) {
        return;
    }
    charge = true;
    const paq = file();
    paq.push(['HeatmapSessionRecording::disable']);
    paq.push(['FormAnalytics::disableFormAnalytics']);
    paq.push(['MediaAnalytics::disableMediaAnalytics']);
    paq.push(['requireConsent']);
    paq.push(['setCustomRequestProcessing', filtrerRequete]);
    paq.push(['setVisitorCookieTimeout', DUREE_COOKIE_VISITEUR]);
    if (window.location.protocol === 'https:') {
        paq.push(['setSecureCookie', true]);
    }
    paq.push(['setTrackerUrl', `${url}matomo.php`]);
    paq.push(['setSiteId', String(identifiantSite)]);
    if (suiviDesLiens) {
        // Une seule fois : le suivi des liens sortants et des téléchargements reste actif pendant la vie de la page.
        paq.push(['enableLinkTracking']);
    }

    const balise = document.createElement('script');
    balise.async = true;
    balise.src = `${url}matomo.js`;
    document.head.appendChild(balise);
}

/** Accord donné : Matomo peut envoyer. Sans mémorisation de l'accord par Matomo (aucun cookie `mtm_consent`). */
export function donnerConsentement() {
    if (charge) {
        file().push(['setConsentGiven']);
    }
}

/** Accord retiré : Matomo n'envoie plus rien, ses cookies sont effacés. Sans recharger la page. */
export function retirerConsentement() {
    if (charge) {
        file().push(['forgetConsentGiven']);
        file().push(['deleteCookies']);
    }
    effacerCookies();
}

/** Une page vue, avec une adresse, un référent et un titre déjà nettoyés. */
export function suivrePage(urlNettoyee, referentNettoye, titre) {
    const paq = file();
    paq.push(['setReferrerUrl', referentNettoye]);
    paq.push(['setCustomUrl', urlNettoyee]);
    paq.push(['setDocumentTitle', titre]);
    paq.push(['trackPageView']);
}

/**
 * Efface en direct les cookies de Matomo : `_pk_*` et `mtm_*`. `forgetConsentGiven` pose lui-même `mtm_consent_removed`
 * (mémoire du retrait côté Matomo) : on l'efface aussi, le choix du visiteur étant mémorisé dans localStorage.
 */
export function effacerCookies() {
    const hote = window.location.hostname;
    for (const cookie of document.cookie.split(';')) {
        const nom = cookie.split('=')[0].trim();
        if (nom.startsWith('_pk_') || nom.startsWith('mtm_')) {
            for (const domaine of ['', `; Domain=${hote}`, `; Domain=.${hote}`]) {
                document.cookie = `${nom}=; Max-Age=0; Path=/${domaine}`;
            }
        }
    }
}
