<?php

namespace App\Twig;

use App\Entity\CompanySettings;
use App\Service\Company\CompanySettingsProvider;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/** Session 3 : coordonnées de l'entreprise (page Paramètres) dans les gabarits. */
final class CompanyExtension extends AbstractExtension
{
    public function __construct(private readonly CompanySettingsProvider $provider)
    {
    }

    public function getFunctions(): array
    {
        return [new TwigFunction('company_settings', fn (): CompanySettings => $this->provider->get())];
    }
}
