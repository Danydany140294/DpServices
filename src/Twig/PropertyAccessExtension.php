<?php

namespace App\Twig;

use App\Entity\Property;
use App\Entity\User;
use App\Service\Property\AccessCodeCipher;
use App\Service\Property\AccessCodePolicy;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RequestStack;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Partie 2 c : property_access_codes(property) renvoie les codes en clair si
 * l'utilisateur connecté a le droit de les voir (AccessCodePolicy), sinon null.
 * Une page qui affiche des codes est marquée « no-store » (AccessCodesNoStoreSubscriber).
 */
final class PropertyAccessExtension extends AbstractExtension
{
    public const SHOWN_ATTRIBUTE = '_access_codes_shown';

    public function __construct(
        private readonly AccessCodeCipher $cipher,
        private readonly AccessCodePolicy $policy,
        private readonly Security $security,
        private readonly RequestStack $requests,
    ) {
    }

    public function getFunctions(): array
    {
        return [new TwigFunction('property_access_codes', $this->codesFor(...))];
    }

    /** @return array{codes: ?string, error: ?string}|null */
    public function codesFor(Property $property): ?array
    {
        $user = $this->security->getUser();
        if (!$user instanceof User || null === $property->getAccessCodesEncrypted() || !$this->policy->canSee($user, $property)) {
            return null;
        }
        $this->requests->getCurrentRequest()?->attributes->set(self::SHOWN_ATTRIBUTE, true);
        try {
            return ['codes' => $this->cipher->decrypt($property->getAccessCodesEncrypted()), 'error' => null];
        } catch (\RuntimeException $e) {
            return ['codes' => null, 'error' => $e->getMessage()];
        }
    }
}
