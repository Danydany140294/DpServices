<?php

namespace App\Service;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Mode de fonctionnement de l'installation.
 *
 * - DEMO_MODE=1 : installation de démonstration (demo.dpservicessud.fr).
 *   Données inventées, remise à zéro possible, statistiques fictives
 *   autorisées, et TOUS les services externes simulés (décision 2),
 *   même si de vraies clés sont présentes dans l'environnement.
 * - EXTERNAL_SIMULATION=1 : simulation des services externes sans être en
 *   démo (tests, recette, ou « mode simulation » de la prospection).
 */
final class AppMode
{
    public function __construct(
        #[Autowire('%env(bool:DEMO_MODE)%')]
        private readonly bool $demoMode,
        #[Autowire('%env(bool:EXTERNAL_SIMULATION)%')]
        private readonly bool $externalSimulation,
    ) {
    }

    public function isDemo(): bool
    {
        return $this->demoMode;
    }

    /**
     * Vrai si aucun SMS, e-mail, appel Google ou Mistral réel ne doit partir.
     */
    public function isExternalSimulated(): bool
    {
        return $this->demoMode || $this->externalSimulation;
    }
}
