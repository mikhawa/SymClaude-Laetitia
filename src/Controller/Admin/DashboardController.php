<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Enum\OrderStatus;
use App\Mesure\ContenuMesureAdmin;
use App\Mesure\MesureAudience;
use App\Repository\OrderRepository;
use App\Repository\ProductRepository;
use EasyCorp\Bundle\EasyAdminBundle\Attribute\AdminDashboard;
use EasyCorp\Bundle\EasyAdminBundle\Config\Assets;
use EasyCorp\Bundle\EasyAdminBundle\Config\Dashboard;
use EasyCorp\Bundle\EasyAdminBundle\Config\MenuItem;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractDashboardController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Tableau de bord du back-office (ADR 0007, § 1). Aucune logique métier : des compteurs en lecture seule.
 */
#[AdminDashboard(routePath: '/admin', routeName: 'admin')]
#[IsGranted('ROLE_ADMIN')]
#[IsGranted('IS_AUTHENTICATED_FULLY')]
final class DashboardController extends AbstractDashboardController
{
    public function __construct(
        private readonly OrderRepository $commandes,
        private readonly ProductRepository $pianos,
        private readonly MesureAudience $mesure,
        private readonly ContenuMesureAdmin $contenuMesure,
    ) {
    }

    public function index(): Response
    {
        return $this->render('admin/dashboard.html.twig', [
            'statuts' => OrderStatus::cases(),
            'commandesParStatut' => $this->commandes->countByStatus(),
            'pianosEnRupture' => $this->pianos->countActiveOutOfStock(),
        ]);
    }

    public function configureDashboard(): Dashboard
    {
        return Dashboard::new()
            ->setTitle('Maison Clavier — Administration');
    }

    /**
     * Mesure d'audience (Matomo) : bandeau de consentement et module JS, seulement si le suivi est actif.
     * EasyAdmin ne passe pas par base.html.twig : la configuration et le bandeau sont injectés ici.
     */
    public function configureAssets(): Assets
    {
        $assets = parent::configureAssets();
        if ($this->mesure->estActive()) {
            $assets
                ->addCssFile('styles/mesure.css')
                ->addAssetMapperEntry('mesure')
                ->addHtmlContentToHead($this->contenuMesure->tete())
                ->addHtmlContentToBody($this->contenuMesure->corps());
        }

        return $assets;
    }

    public function configureMenuItems(): iterable
    {
        yield MenuItem::linkToDashboard('Tableau de bord', 'fa fa-gauge');
        yield MenuItem::linkTo(ProductCrudController::class, 'Pianos', 'fa fa-music');
        yield MenuItem::linkTo(CategoryCrudController::class, 'Catégories', 'fa fa-tags');
        yield MenuItem::linkTo(OrderCrudController::class, 'Commandes', 'fa fa-receipt');
        yield MenuItem::linkTo(UserCrudController::class, 'Comptes', 'fa fa-users');
        yield MenuItem::section();
        if ($this->mesure->estActive()) {
            // Retrait du consentement : rouvre le bandeau (classe `mesure-gerer`, lue par assets/mesure/demarrage.js ; EasyAdmin n'offre pas d'attribut data-* sur ce type d'entrée).
            yield MenuItem::linkToUrl('Gérer la mesure d\'audience', 'fa fa-chart-simple', '#')->setCssClass('mesure-gerer');
        }
        yield MenuItem::linkToRoute('Retour au site', 'fa fa-arrow-left', 'app_catalogue');
    }
}
