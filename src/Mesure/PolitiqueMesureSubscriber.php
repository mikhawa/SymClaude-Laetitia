<?php

declare(strict_types=1);

namespace App\Mesure;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Ajoute l'origine de Matomo à la CSP, seulement quand le suivi est actif (ADR 0008).
 *
 * La configuration de nelmio est statique : l'en-tête est donc complété ici, après nelmio (priorité plus basse que la
 * sienne, qui est 0). Trois directives seulement, jamais de joker : `script-src` (matomo.js), `connect-src`
 * (`matomo.php` par sendBeacon ou XHR) et `img-src` (pixel de repli). Concerne le site public comme le back-office.
 */
final class PolitiqueMesureSubscriber
{
    private const DIRECTIVES = ['script-src', 'connect-src', 'img-src'];

    public function __construct(
        private readonly MesureAudience $mesure,
    ) {
    }

    #[AsEventListener(event: KernelEvents::RESPONSE, priority: -10)]
    public function onResponse(ResponseEvent $event): void
    {
        $origine = $this->mesure->origine();
        if ('' === $origine || !$this->mesure->estActive() || !$event->isMainRequest()) {
            return;
        }

        // Chaque en-tête est réécrit : un navigateur applique l'intersection de TOUTES les politiques reçues, donc une
        // seule valeur oubliée bloquerait Matomo (ou, pour Report-Only, fausserait les rapports).
        $entetes = $event->getResponse()->headers;
        foreach (['Content-Security-Policy', 'Content-Security-Policy-Report-Only'] as $nom) {
            $valeurs = $entetes->all($nom);
            if ([] === $valeurs) {
                continue;
            }
            $entetes->set($nom, array_map(static fn (?string $valeur): string => self::completer((string) $valeur, $origine), $valeurs));
        }
    }

    /**
     * Ajoute `$origine` à chacune des directives de `self::DIRECTIVES` présentes dans `$politique`.
     */
    public static function completer(string $politique, string $origine): string
    {
        $directives = array_map('trim', explode(';', $politique));
        foreach ($directives as $indice => $directive) {
            $mots = preg_split('/\s+/', $directive) ?: [];
            if (\in_array($mots[0] ?? '', self::DIRECTIVES, true) && !\in_array($origine, $mots, true)) {
                $directives[$indice] = $directive.' '.$origine;
            }
        }

        return implode('; ', array_filter($directives, static fn (string $d): bool => '' !== $d));
    }
}
