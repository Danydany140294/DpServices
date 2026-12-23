<?php

namespace App\Service\Google;

use App\Entity\CleaningService;
use App\Repository\CleaningServiceRepository;
use App\Service\Company\CompanySettingsProvider;

/**
 * Session 4, point B5 : prestation donnée aux missions créées depuis Google.
 * 1. celle choisie dans Paramètres ; 2. sinon l'ancienne règle (prestation nommée
 * exactement « Ménage Standard  T1/T2 ») ; 3. sinon aucune : la synchronisation
 * continue, les nouveaux événements attendent et l'admin voit un message.
 */
final class DefaultServiceResolver
{
    public const LEGACY_NAME = 'Ménage Standard  T1/T2';

    public function __construct(
        private readonly CompanySettingsProvider $company,
        private readonly CleaningServiceRepository $services,
    ) {
    }

    public function resolve(): ?CleaningService
    {
        return $this->company->get()->getDefaultService()
            ?? $this->services->findOneBy(['name' => self::LEGACY_NAME]);
    }
}
