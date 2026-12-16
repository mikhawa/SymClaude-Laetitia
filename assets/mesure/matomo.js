/*
 * Pont vers Matomo (hébergé par le CF2M). Aucun contact avec le serveur Matomo avant `chargerMatomo()`, appelée
 * seulement après un accord explicite. `matomo.js` est servi par l'origine de la configuration (CSP : script-src).
 */

let charge = false;

function file() {
    window._paq = window._paq || [];

    return window._paq;
}

export function estCharge() {
    return charge;
}

/** Configure puis charge matomo.js (une seule fois). `url` : https://…/ finissant par « / ». */
export function chargerMatomo(url, identifiantSite) {
    if (charge) {
        return;
    }
    charge = true;
    const paq = file();
    paq.push(['setTrackerUrl', `${url}matomo.php`]);
    paq.push(['setSiteId', String(identifiantSite)]);
    // Une seule fois : le suivi des liens sortants et des téléchargements reste actif pendant la vie de la page.
    paq.push(['enableLinkTracking']);

    const balise = document.createElement('script');
    balise.async = true;
    balise.src = `${url}matomo.js`;
    document.head.appendChild(balise);
}

/** Une page vue, avec une adresse, un référent et un titre déjà nettoyés. */
export function suivrePage(urlNettoyee, referentNettoye, titre) {
    const paq = file();
    paq.push(['setReferrerUrl', referentNettoye]);
    paq.push(['setCustomUrl', urlNettoyee]);
    paq.push(['setDocumentTitle', titre]);
    paq.push(['trackPageView']);
}

/** Efface les cookies de Matomo (_pk_*) : celui de la bibliothèque si elle est chargée, puis en direct. */
export function effacerCookies() {
    if (charge) {
        file().push(['deleteCookies']);
    }
    const hote = window.location.hostname;
    for (const cookie of document.cookie.split(';')) {
        const nom = cookie.split('=')[0].trim();
        if (nom.startsWith('_pk_')) {
            for (const domaine of ['', `; Domain=${hote}`, `; Domain=.${hote}`]) {
                document.cookie = `${nom}=; Max-Age=0; Path=/${domaine}`;
            }
        }
    }
}
