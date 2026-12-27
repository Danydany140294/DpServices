<?php

namespace App\Service\Demo;

use App\Entity\User;
use App\Service\AppMode;
use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Partie 4 (27/12/2026) : le site de démonstration, même code que le vrai site.
 *
 * Les protections et facilités propres à la démo (connexion en un clic, comptes intouchables, photos
 * refusées, pages jamais indexées) ne s'activent QUE si deux conditions sont réunies : DEMO_MODE=1 ET
 * une base dont le nom contient « demo » (même double garde-fou que app:demo:reset). Une erreur de
 * réglage simple sur le vrai site ne peut donc pas les activer.
 */
final class DemoSite implements ResetInterface
{
    public const REFUS_COMMANDE = 'Refusé : cette base est celle de la démonstration. Lancez cette commande sur le vrai site ; la démo se remet à zéro avec app:demo:reset.';

    private ?bool $actif = null;
    private ?string $generation = null;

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

    /** La génération est relue à chaque requête (une remise à zéro peut avoir eu lieu entre-temps). */
    public function reset(): void
    {
        $this->generation = null;
    }

    public function domaine(): string
    {
        $d = strtolower(trim((string) $this->emailDomain));

        return '' === $d || !DemoDataSeeder::isValidDomain($d) ? DemoDataSeeder::DEFAULT_DOMAIN : $d;
    }

    /**
     * Lot 11, partie 5 : « génération » de la démo, qui change à chaque remise à zéro (date de création du
     * compte admin de démo, recréé à chaque fois). Gardée dans la session à l'entrée : si elle a changé,
     * la visite repart du choix du rôle avec un message, au lieu de continuer sur des données remplacées.
     */
    public function generation(): ?string
    {
        if (!$this->actif()) {
            return null;
        }
        if (null === $this->generation) {
            $v = $this->connection->fetchOne('SELECT created_at FROM "user" WHERE email = ?', ['admin@'.$this->domaine()]);
            $this->generation = \is_string($v) ? $v : '';
        }

        return '' === $this->generation ? null : $this->generation;
    }

    /** Un des comptes créés par la remise à zéro (admin@, proprietaireN@, menageN@ du domaine de démo). */
    public function estCompteDemo(?User $u): bool
    {
        return null !== $u && str_ends_with(strtolower((string) $u->getEmail()), '@'.$this->domaine());
    }
}
