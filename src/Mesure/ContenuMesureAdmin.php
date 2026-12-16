<?php

declare(strict_types=1);

namespace App\Mesure;

use Twig\Environment;

/**
 * Fragments HTML de la mesure d'audience pour le back-office EasyAdmin, qui ne passe pas par `base.html.twig`
 * (injectés par `Assets::addHtmlContentToHead()` et `addHtmlContentToBody()`). Vides quand le suivi est inactif.
 */
final class ContenuMesureAdmin
{
    public function __construct(
        private readonly MesureAudience $mesure,
        private readonly Environment $twig,
    ) {
    }

    public function tete(): string
    {
        return $this->mesure->estActive() ? $this->twig->render('mesure/_configuration.html.twig') : '';
    }

    public function corps(): string
    {
        return $this->mesure->estActive() ? $this->twig->render('mesure/_bandeau.html.twig') : '';
    }
}
