<?php

namespace App\Twig;

use App\EventSubscriber\DemoGuardSubscriber;
use App\Service\Demo\DemoSite;
use Symfony\Component\HttpFoundation\RequestStack;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Partie 4 : demo_site() vrai seulement sur la vraie démonstration (DEMO_MODE=1 et base « demo »).
 * Lot 11, partie 5 : demo_lecture_seule() vrai sur une page qui se consulte sans s'enregistrer en démo.
 */
final class DemoExtension extends AbstractExtension
{
    public function __construct(private readonly DemoSite $demo, private readonly RequestStack $requests)
    {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('demo_site', $this->demo->actif(...)),
            new TwigFunction('demo_lecture_seule', $this->lectureSeule(...)),
        ];
    }

    public function lectureSeule(): bool
    {
        $route = (string) $this->requests->getMainRequest()?->attributes->get('_route');

        return '' !== $route && \array_key_exists($route, DemoGuardSubscriber::ROUTES_LECTURE) && $this->demo->actif();
    }
}
