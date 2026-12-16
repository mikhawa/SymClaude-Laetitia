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
        if (!$this->mesure->estActive() || !$event->isMainRequest()) {
            return;
        }

        $reponse = $event->getResponse();
        $politique = $reponse->headers->get('Content-Security-Policy');
        if (null === $politique || '' === $politique) {
            return;
        }

        $reponse->headers->set('Content-Security-Policy', self::completer($politique, $this->mesure->origine()));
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
