// Contrôle des modules purs de la mesure d'audience (assets/mesure/nettoyage.js et consentement.js), hors navigateur.
// Pas de Node dans le conteneur php : voir la commande dans l'en-tête de tests/Js/lancer.sh.
import assert from 'node:assert/strict';
import { filtrerRequete, nettoyerReferent, nettoyerUrl, titreAnonymise } from '../../assets/mesure/nettoyage.mjs';
import { CLE, ecrireChoix, lireChoix } from '../../assets/mesure/consentement.mjs';

const O = 'https://laetitia.cf2m.tech';
const U = '0192f0c8-7b1e-7a3c-9d2e-4f6a8b0c1d2e';
const cas = [
    // [entrée, attendu]
    [`${O}/`, `${O}/`],
    [`${O}/?page=2&categorie=pianos-droits`, `${O}/?page=2&categorie=pianos-droits`],
    [`${O}/?page=abc&categorie=PIANOS%20X&secret=1&utm=2`, `${O}/`],
    [`${O}/?page=2#ancre`, `${O}/?page=2`],
    [`${O}/en/?categorie=pianos-a-queue`, `${O}/en/?categorie=pianos-a-queue`],
    [`${O}/piano/${U}`, `${O}/piano/${U}`],
    [`${O}/ja/piano/${U}`, `${O}/ja/piano/${U}`],
    [`${O}/mot-de-passe-oublie/reinitialiser/AbCdEf123456`, `${O}/mot-de-passe-oublie/reinitialiser/jeton-masque`],
    [`${O}/en/mot-de-passe-oublie/reinitialiser/AbCdEf123456?x=1`, `${O}/en/mot-de-passe-oublie/reinitialiser/jeton-masque`],
    [`${O}/mot-de-passe-oublie/reinitialiser`, `${O}/mot-de-passe-oublie/reinitialiser`],
    [`${O}/inscription/verifier?id=${U}&expires=1&signature=abc&token=def`, `${O}/inscription/verifier`],
    [`${O}/connexion?_target_path=/commande/${U}`, `${O}/connexion`],
    [`${O}/commande/${U}/payer`, `${O}/commande/id-masque/payer`],
    [`${O}/paiement/${U}`, `${O}/paiement/id-masque`],
    [`${O}/compte/commandes/${U}`, `${O}/compte/commandes/id-masque`],
    [`${O}/admin/commandes/${U}/edit?entityId=${U}&crudAction=edit`, `${O}/admin/commandes/id-masque/edit`],
    [`${O}/admin/comptes/12345/detail`, `${O}/admin/comptes/id-masque/detail`],
    [`${O}/admin?page=3`, `${O}/admin?page=3`],
    [`${O}/quelquechose/${'a'.repeat(40)}`, `${O}/quelquechose/jeton-masque`],
    ['/panier?x=1', `${O}/panier`],
    ['http://[invalide', `${O}/`],
];
for (const [entree, attendu] of cas) {
    assert.equal(nettoyerUrl(entree, O), attendu, entree);
}

// Référent
assert.equal(nettoyerReferent('', O), '');
assert.equal(nettoyerReferent('pas une url', O), '');
assert.equal(nettoyerReferent(`${O}/mot-de-passe-oublie/reinitialiser/Secret1234`, O), `${O}/mot-de-passe-oublie/reinitialiser/jeton-masque`);
assert.equal(nettoyerReferent('https://www.google.com/search?q=piano', O), 'https://www.google.com/search?q=piano');

// Titre
assert.equal(titreAnonymise('Compte client@example.com', `${O}/admin/comptes/id-masque/detail`), 'Administration');
assert.equal(titreAnonymise('Catalogue', `${O}/`), 'Catalogue');

// Filtre des requêtes Matomo (suivi des liens)
assert.equal(filtrerRequete('idsite=4&rec=1&link=https%3A%2F%2Fexemple.org%2F&url=x'), 'idsite=4&rec=1&link=https%3A%2F%2Fexemple.org%2F&url=x');
assert.equal(filtrerRequete('idsite=4&rec=1&download=https%3A%2F%2Flaetitia.cf2m.tech%2Fa.pdf'), 'idsite=4&rec=1&download=https%3A%2F%2Flaetitia.cf2m.tech%2Fa.pdf');
assert.equal(filtrerRequete('idsite=4&rec=1&link=mailto%3Aclient%40example.com&url=x'), 'rec=0');
assert.equal(filtrerRequete('idsite=4&rec=1&link=tel%3A%2B3212345'), 'rec=0');
assert.equal(filtrerRequete('idsite=4&rec=1&link=http%3A%2F%2Fexemple.org%2F'), 'rec=0');
assert.equal(filtrerRequete('idsite=4&rec=1&download=ftp%3A%2F%2Fx'), 'rec=0');
assert.equal(filtrerRequete('idsite=4&rec=1&action_name=Accueil&url=https%3A%2F%2Fx%2F'), 'idsite=4&rec=1&action_name=Accueil&url=https%3A%2F%2Fx%2F');
assert.ok(!filtrerRequete('rec=1&link=mailto:a@b.c').includes('mailto'));

// Consentement
const stockage = () => {
    const m = new Map();

    return { getItem: (k) => m.get(k) ?? null, setItem: (k, v) => m.set(k, v) };
};
const t0 = new Date('2026-12-16T10:00:00Z');
let s = stockage();
assert.equal(lireChoix(s, t0), null);
ecrireChoix(s, 'accepte', t0);
assert.equal(lireChoix(s, new Date('2027-06-15T00:00:00Z')), 'accepte');
assert.equal(lireChoix(s, new Date('2027-06-16T10:00:00Z')), null, 'périmé à 6 mois');
ecrireChoix(s, 'refuse', t0);
assert.equal(lireChoix(s, t0), 'refuse');
s.setItem(CLE, 'pas du json');
assert.equal(lireChoix(s, t0), null);
s.setItem(CLE, JSON.stringify({ choix: 'peut-etre', date: t0.toISOString() }));
assert.equal(lireChoix(s, t0), null);
s.setItem(CLE, JSON.stringify({ choix: 'accepte', date: '2099-01-01T00:00:00Z' }));
assert.equal(lireChoix(s, t0), null, 'date future refusée');

// Stockage inaccessible (null) : aucun choix connu, aucune exception ; l'écriture signale l'échec.
assert.equal(lireChoix(null, t0), null);
assert.equal(ecrireChoix(null, 'accepte', t0), false);
assert.equal(ecrireChoix(stockage(), 'accepte', t0), true);
assert.equal(ecrireChoix({ setItem() { throw new Error('quota'); } }, 'accepte', t0), false);

console.log(`OK : ${cas.length} adresses, référent, titre, consentement`);
