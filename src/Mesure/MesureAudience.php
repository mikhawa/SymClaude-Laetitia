<?php

declare(strict_types=1);

namespace App\Mesure;

use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Configuration de la mesure d'audience Matomo (hébergé par le CF2M), active seulement en préproduction Dokploy.
 *
 * Le suivi n'est actif que si `MATOMO_URL` et `MATOMO_SITE_ID` sont tous deux renseignés ET valides (voir .env).
 * Une valeur invalide désactive le suivi et journalise un avertissement, au lieu de faire échouer le démarrage :
 * une faute de frappe dans l'onglet « Environment » de Dokploy ne doit pas mettre la boutique hors ligne, et le
 * repli (aucune mesure, CSP inchangée) est le plus protecteur pour les visiteurs.
 */
final class MesureAudience
{
    /**
     * `https://` + nom d'hôte (lettres, chiffres, tirets, points) + port facultatif + chemin facultatif, fin par `/`.
     * Ni identifiants, ni paramètres, ni fragment. `\z` : jamais `$` (accepte un saut de ligne final).
     */
    private const MOTIF_URL = '#\Ahttps://[a-z0-9](?:[a-z0-9.-]*[a-z0-9])?(?::\d{1,5})?(?:/[A-Za-z0-9._~-]+)*/\z#i';

    private const MOTIF_IDENTIFIANT = '#\A[1-9]\d{0,8}\z#';

    private readonly ?string $url;
    private readonly ?int $identifiantSite;

    public function __construct(
        #[Autowire('%app.mesure.url%')]
        string $url,
        #[Autowire('%app.mesure.site_id%')]
        string $identifiantSite,
        private readonly LoggerInterface $logger,
    ) {
        $url = trim($url);
        $identifiantSite = trim($identifiantSite);

        if ('' === $url && '' === $identifiantSite) {
            $this->url = null;
            $this->identifiantSite = null;

            return;
        }

        if (1 !== preg_match(self::MOTIF_URL, $url) || 1 !== preg_match(self::MOTIF_IDENTIFIANT, $identifiantSite)) {
            $this->logger->warning('Mesure d\'audience désactivée : MATOMO_URL (https:// absolue finissant par « / ») ou MATOMO_SITE_ID (entier positif) absent ou invalide.');
            $this->url = null;
            $this->identifiantSite = null;

            return;
        }

        $this->url = $url;
        $this->identifiantSite = (int) $identifiantSite;
    }

    public function estActive(): bool
    {
        return null !== $this->url;
    }

    /** URL de base de Matomo (`https://…/`), ou chaîne vide si le suivi est inactif. */
    public function url(): string
    {
        return $this->url ?? '';
    }

    public function identifiantSite(): int
    {
        return $this->identifiantSite ?? 0;
    }

    /**
     * Origine CSP de Matomo (schéma, hôte et port, sans chemin), ou chaîne vide si le suivi est inactif.
     */
    public function origine(): string
    {
        if (null === $this->url) {
            return '';
        }
        $parties = parse_url($this->url);
        if (!\is_array($parties) || !isset($parties['scheme'], $parties['host'])) {
            return '';
        }

        return $parties['scheme'].'://'.$parties['host'].(isset($parties['port']) ? ':'.$parties['port'] : '');
    }
}
