/*
 * Nettoyage des adresses envoyées à la mesure d'audience (Matomo). Module PUR : aucun accès au DOM, au stockage ni au
 * réseau, uniquement la classe standard URL, pour pouvoir être contrôlé hors navigateur (voir tests/Js/).
 *
 * Objectif : qu'aucun jeton ni identifiant ne quitte le site, ni dans l'adresse de la page (`setCustomUrl`), ni dans le
 * référent (`setReferrerUrl`). Règles :
 *  - le fragment (#…) est supprimé ;
 *  - la chaîne de requête est supprimée, sauf une liste blanche de paramètres à valeur contrôlée (`page`, `categorie`) ;
 *  - /mot-de-passe-oublie/reinitialiser/<jeton> : le jeton devient « jeton-masque » ;
 *  - tout segment qui est un UUID devient « id-masque », sauf dans /piano/<uuid> (fiche publique d'un piano) ;
 *  - dans /admin, tout segment numérique ou hexadécimal d'au moins 8 caractères devient « id-masque » ;
 *  - repli : tout segment de 32 caractères ou plus fait de lettres, chiffres, « - » et « _ » devient « jeton-masque ».
 * Les préfixes de langue /en et /ja sont conservés. Les paramètres d'URL à jeton (vérification d'email : id, expires,
 * signature, token ; connexion : _target_path ; back-office : entityId, crudAction…) tombent avec la liste blanche.
 */

export const MARQUEUR_JETON = 'jeton-masque';
export const MARQUEUR_IDENTIFIANT = 'id-masque';

const UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;
const LONG_JETON = /^[A-Za-z0-9_-]{32,}$/;
const IDENTIFIANT_ADMIN = /^(?:\d+|[0-9a-f-]{8,})$/i;

/** Paramètres de requête conservés, avec la forme que doit avoir leur valeur. */
const PARAMETRES_AUTORISES = {
    page: /^\d{1,4}$/,
    categorie: /^[a-z0-9-]{1,64}$/,
};

/** Segments d'adresse nettoyés (la liste commence par la chaîne vide avant le premier « / »). */
function nettoyerSegments(segments) {
    let debut = 1;
    if (segments[debut] === 'en' || segments[debut] === 'ja') {
        debut += 1;
    }
    const racine = segments[debut];
    const resultat = segments.slice();

    for (let i = debut; i < resultat.length; i += 1) {
        const segment = resultat[i];
        const precedent = i > debut ? segments[i - 1] : '';

        if (UUID.test(segment) && precedent === 'piano') {
            continue; // fiche publique d'un piano : identifiant sans caractère secret, utile aux statistiques
        }
        if (racine === 'mot-de-passe-oublie' && precedent === 'reinitialiser' && segment !== '') {
            resultat[i] = MARQUEUR_JETON;
        } else if (UUID.test(segment)) {
            resultat[i] = MARQUEUR_IDENTIFIANT;
        } else if (racine === 'admin' && IDENTIFIANT_ADMIN.test(segment)) {
            resultat[i] = MARQUEUR_IDENTIFIANT;
        } else if (LONG_JETON.test(segment)) {
            resultat[i] = MARQUEUR_JETON;
        }
    }

    return resultat;
}

/**
 * @param {string} brut adresse à nettoyer (absolue, ou relative à `origineSite`)
 * @param {string} origineSite origine du site, ex. « https://laetitia.cf2m.tech »
 * @returns {string} adresse absolue nettoyée ; en cas d'adresse illisible, la racine du site (jamais l'adresse brute)
 */
export function nettoyerUrl(brut, origineSite) {
    let url;
    try {
        url = new URL(brut, origineSite);
    } catch (e) {
        return `${origineSite}/`;
    }

    const segments = nettoyerSegments(url.pathname.split('/'));
    const requete = [];
    for (const [nom, valeur] of url.searchParams) {
        const motif = Object.hasOwn(PARAMETRES_AUTORISES, nom) ? PARAMETRES_AUTORISES[nom] : null;
        if (motif !== null && motif.test(valeur)) {
            requete.push(`${nom}=${valeur}`);
        }
    }

    return `${url.origin}${segments.join('/')}${requete.length > 0 ? `?${requete.join('&')}` : ''}`;
}

/**
 * Référent à transmettre : nettoyé comme une adresse du site s'il en vient ; s'il vient d'un autre site, réduit à
 * son origine et son chemin (sans requête ni fragment) ; chaîne vide s'il est vide, illisible ou non http(s).
 */
export function nettoyerReferent(referent, origineSite) {
    if (typeof referent !== 'string' || referent === '') {
        return '';
    }
    let url;
    try {
        url = new URL(referent);
    } catch (e) {
        return '';
    }

    if (url.origin === origineSite) {
        return nettoyerUrl(referent, origineSite);
    }
    // Site externe : adresse sans chaîne de requête ni fragment (les paramètres d'un autre site peuvent porter des jetons).
    return url.protocol === 'https:' || url.protocol === 'http:' ? `${url.origin}${url.pathname}` : '';
}

/**
 * Titre de page à transmettre : les titres du back-office peuvent contenir un nom ou une adresse email
 * (fiche d'un compte, d'une commande) ; ils sont remplacés par un titre fixe.
 */
export function titreAnonymise(titre, urlNettoyee) {
    return new URL(urlNettoyee).pathname.split('/')[1] === 'admin' ? 'Administration' : titre;
}

/**
 * Filtre des requêtes envoyées à Matomo (`setCustomRequestProcessing`), pour le suivi des liens :
 *  - une requête dont le paramètre `link` ou `download` ne commence pas par https:// (mailto:, tel:, http:…) est
 *    neutralisée en entier (`rec=0` : Matomo ne l'enregistre pas). Retirer seulement le paramètre la transformerait
 *    en page vue de la page courante, ce qui fausserait les statistiques ;
 *  - sinon, l'adresse de la cible est réduite à son origine et son chemin (sans requête ni fragment).
 *
 * @param {string} requete chaîne de requête (« idsite=4&rec=1&link=… »)
 * @returns {string}
 */
export function filtrerRequete(requete) {
    const parametres = new URLSearchParams(requete);
    let modifiee = false;
    for (const nom of ['link', 'download']) {
        if (!parametres.has(nom)) {
            continue;
        }
        const valeur = parametres.get(nom);
        let cible;
        try {
            cible = valeur.startsWith('https://') ? new URL(valeur) : null;
        } catch (e) {
            cible = null;
        }
        if (cible === null) {
            return 'rec=0';
        }
        const propre = `${cible.origin}${cible.pathname}`;
        if (propre !== valeur) {
            parametres.set(nom, propre);
            modifiee = true;
        }
    }

    return modifiee ? parametres.toString() : requete;
}
