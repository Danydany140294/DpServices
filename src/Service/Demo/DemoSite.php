<?php

namespace App\Service\Demo;

use App\Entity\User;
use App\Service\AppMode;
use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Partie 4 (27/12/2026) : le site de démonstration, même code que le vrai site.
 *
 * Les protections et facilités propres à la démo (connexion en un clic, comptes intouchables, photos
 * refusées, pages jamais indexées) ne s'activent QUE si deux conditions sont réunies : DEMO_MODE=1 ET
 * une base dont le nom contient « demo » (même double garde-fou que app:demo:reset). Une erreur de
 * réglage simple sur le vrai site ne peut donc pas les activer.
 */
final class DemoSite
{
    private ?bool $actif = null;

    public function __construct(
        private readonly AppMode $appMode,
        private readonly Connection $connection,
        #[Autowire('%kernel.environment%')]
        private readonly string $environment,
        #[Autowire('%env(default::DEMO_EMAIL_DOMAIN)%')]
        private readonly ?string $emailDomain = null,
    ) {
    }

    public function actif(): bool
    {
        if (null === $this->actif) {
            $this->actif = $this->appMode->isDemo()
                && ('test' === $this->environment || str_contains(strtolower((string) $this->connection->getDatabase()), 'demo'));
        }

        return $this->actif;
    }

    public function domaine(): string
    {
        $d = strtolower(trim((string) $this->emailDomain));

        return '' === $d || !DemoDataSeeder::isValidDomain($d) ? DemoDataSeeder::DEFAULT_DOMAIN : $d;
    }

    /** Un des comptes créés par la remise à zéro (admin@, proprietaireN@, menageN@ du domaine de démo). */
    public function estCompteDemo(?User $u): bool
    {
        return null !== $u && str_ends_with(strtolower((string) $u->getEmail()), '@'.$this->domaine());
    }
}
