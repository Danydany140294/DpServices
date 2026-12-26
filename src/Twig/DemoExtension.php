<?php

namespace App\Twig;

use App\Service\Demo\DemoSite;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/** Partie 4 : demo_site() vrai seulement sur la vraie démonstration (DEMO_MODE=1 et base « demo »). */
final class DemoExtension extends AbstractExtension
{
    public function __construct(private readonly DemoSite $demo)
    {
    }

    public function getFunctions(): array
    {
        return [new TwigFunction('demo_site', $this->demo->actif(...))];
    }
}
