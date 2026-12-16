/*
 * Choix de consentement à la mesure d'audience, mémorisé dans le navigateur (localStorage, jamais envoyé au serveur).
 * Module sans effet de bord : le stockage et la date sont passés en paramètres (contrôle hors navigateur possible).
 * Valeur de la clé : {"choix":"accepte"|"refuse","date":"<ISO 8601>"} ; périmée au bout de 6 mois (on redemande).
 */

export const CLE = 'consentement_mesure';
export const DUREE_MOIS = 6;

/** `stockage` peut être null (localStorage inaccessible) : aucun choix connu. @returns {'accepte'|'refuse'|null} null : aucun choix, choix illisible ou périmé (il faut redemander) */
export function lireChoix(stockage, maintenant = new Date()) {
    let valeur;
    try {
        valeur = JSON.parse(stockage.getItem(CLE));
    } catch (e) {
        return null;
    }
    if (valeur === null || typeof valeur !== 'object' || !['accepte', 'refuse'].includes(valeur.choix)) {
        return null;
    }
    const date = new Date(valeur.date);
    if (Number.isNaN(date.getTime())) {
        return null;
    }
    const echeance = new Date(date);
    echeance.setUTCMonth(echeance.getUTCMonth() + DUREE_MOIS);

    return maintenant < echeance && date <= maintenant ? valeur.choix : null;
}

/** @returns {boolean} faux si le stockage est indisponible (null, navigation privée stricte, quota) : le choix vaut alors pour la session seulement */
export function ecrireChoix(stockage, choix, maintenant = new Date()) {
    try {
        stockage.setItem(CLE, JSON.stringify({ choix, date: maintenant.toISOString() }));

        return true;
    } catch (e) {
        return false;
    }
}
