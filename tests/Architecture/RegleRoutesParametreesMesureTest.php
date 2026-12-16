<?php

declare(strict_types=1);

namespace App\Tests\Architecture;

use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Routing\RouterInterface;

/**
 * Garde-fou de la mesure d'audience (ADR 0015 § 4) : toute route dont le chemin a un paramètre peut mettre un jeton ou
 * un identifiant dans l'adresse d'une page, que `assets/mesure/nettoyage.js` envoie à Matomo. Chaque route à
 * paramètre doit donc être classée ici ; une nouvelle route fait échouer ce test tant que son traitement n'a pas été
 * décidé (et, si besoin, ajouté à `nettoyage.js` et à `tests/Js/mesure.test.mjs`).
 */
final class RegleRoutesParametreesMesureTest extends KernelTestCase
{
    /** Routes à paramètre MASQUÉ par nettoyage.js (UUID → « id-masque », jeton → « jeton-masque », entityId du back-office). */
    private const MASQUEES = [
        'app_commande_annuler',
        'app_commande_paiement_interrompu',
        'app_commande_paiement_termine',
        'app_commande_payer',
        'app_compte_commande',
        'app_mot_de_passe_reinitialiser',
        'app_paiement',
        'app_paiement_abandon',
        'app_paiement_echec',
        'app_paiement_succes',
        'admin_categorie_delete',
        'admin_categorie_detail',
        'admin_categorie_edit',
        'admin_commande_annuler',
        'admin_commande_delete',
        'admin_commande_detail',
        'admin_commande_edit',
        'admin_commande_expedier',
        'admin_commande_rembourser',
        'admin_compte_accorder_admin',
        'admin_compte_delete',
        'admin_compte_detail',
        'admin_compte_edit',
        'admin_compte_marquer_verifie',
        'admin_compte_retirer_admin',
        'admin_piano_ajuster_stock',
        'admin_piano_delete',
        'admin_piano_detail',
        'admin_piano_edit',
    ];

    /** Routes à paramètre PUBLIC conservé tel quel : l'identifiant d'une fiche de catalogue n'a rien de secret. */
    private const PUBLIQUES = [
        'app_piano_detail',
    ];

    /** Routes à paramètre sans page de navigation (images, composants Live en XHR, kit d'interface d'EasyAdmin, profileur). */
    private const SANS_PAGE_SUIVIE = [
        'liip_imagine_filter',
        'liip_imagine_filter_runtime',
        'ux_live_component',
        'admin_ea_ui_kit_component',
        'admin_ea_ui_kit_foundation',
    ];

    /**
     * @return list<string> noms canoniques (sans suffixe de langue) des routes dont le chemin a un paramètre
     */
    private function routesAParametre(): array
    {
        self::bootKernel();
        $routeur = static::getContainer()->get(RouterInterface::class);
        $noms = [];
        foreach ($routeur->getRouteCollection() as $nom => $route) {
            if (str_starts_with($nom, '_') || !str_contains($route->getPath(), '{')) {
                continue;
            }
            $noms[(string) preg_replace('/\.(fr|en|ja)\z/', '', $nom)] = true;
        }
        $noms = array_keys($noms);
        sort($noms);

        return $noms;
    }

    #[Test]
    public function chaqueRouteAParametreEstClasseExplicitement(): void
    {
        $classees = [...self::MASQUEES, ...self::PUBLIQUES, ...self::SANS_PAGE_SUIVIE];

        $nonClassees = array_values(array_diff($this->routesAParametre(), $classees));

        self::assertSame([], $nonClassees, 'Route(s) à paramètre non classée(s) : décider si l\'adresse doit être masquée par assets/mesure/nettoyage.js (et le tester), puis les ajouter à l\'une des listes.');
    }

    #[Test]
    public function lesListesNeContiennentAucuneRouteDisparue(): void
    {
        $classees = [...self::MASQUEES, ...self::PUBLIQUES, ...self::SANS_PAGE_SUIVIE];

        self::assertSame([], array_values(array_diff($classees, $this->routesAParametre())), 'Route classée mais inexistante ou sans paramètre : nettoyer les listes.');
        self::assertSame([], array_values(array_intersect(self::MASQUEES, self::PUBLIQUES)), 'Une route ne peut être à la fois masquée et publique.');
    }

    #[Test]
    public function lesRoutesMasqueesCorrespondentAuxReglesDeNettoyage(): void
    {
        // Contrôle de cohérence avec nettoyage.js : le segment d'un jeton, ou un UUID / entityId sous /admin, est masqué.
        $nettoyage = (string) file_get_contents(\dirname(__DIR__, 2).'/assets/mesure/nettoyage.js');
        foreach (['mot-de-passe-oublie', 'reinitialiser', 'jeton-masque', 'id-masque', "racine === 'admin'", "precedent === 'piano'"] as $regle) {
            self::assertStringContainsString($regle, $nettoyage, 'Règle absente de nettoyage.js : '.$regle);
        }
    }
}
