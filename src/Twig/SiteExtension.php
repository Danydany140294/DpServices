<?php

namespace App\Twig;

use App\Service\Company\CompanySettingsProvider;
use App\Service\Site\SitePhotoLibrary;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Lot 2 : photos d'ambiance (Paramètres) et moyen de contact pour la connexion,
 * les états vides et les pages d'erreur. Ces fonctions ne font jamais échouer une page :
 * si la base de données est coupée, le contact est simplement absent.
 */
final class SiteExtension extends AbstractExtension
{
    public function __construct(
        private readonly SitePhotoLibrary $photos,
        private readonly CompanySettingsProvider $company,
    ) {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('site_photos', $this->photos->shuffled(...)),
            new TwigFunction('site_photo', $this->photos->random(...)),
            new TwigFunction('site_contact', $this->contact(...)),
        ];
    }

    /** @return array{href: string, libelle: string}|null « Nous contacter », seulement si un téléphone ou un e-mail est rempli */
    public function contact(): ?array
    {
        try {
            $settings = $this->company->get();
            $phone = trim((string) $settings->getPhone());
            $email = trim((string) $settings->getEmail());
        } catch (\Throwable) {
            return null;
        }
        if ('' !== $phone) {
            return ['href' => 'tel:'.preg_replace('/[^0-9+]/', '', $phone), 'libelle' => 'Nous contacter'];
        }
        if ('' !== $email && false !== filter_var($email, \FILTER_VALIDATE_EMAIL)) {
            return ['href' => 'mailto:'.$email, 'libelle' => 'Nous contacter'];
        }

        return null;
    }
}
