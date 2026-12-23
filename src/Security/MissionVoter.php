<?php

namespace App\Security;

use App\Entity\CleaningRequest;
use App\Entity\User;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * Qui peut voir / agir sur une mission :
 * - admin : tout ;
 * - propriétaire : voir les missions de SES logements ;
 * - agent : voir et agir uniquement sur les missions qui lui sont assignées.
 *
 * @extends Voter<string, CleaningRequest>
 */
final class MissionVoter extends Voter
{
    public const VIEW = 'MISSION_VIEW';
    public const COMPLETE = 'MISSION_COMPLETE';

    protected function supports(string $attribute, mixed $subject): bool
    {
        return in_array($attribute, [self::VIEW, self::COMPLETE], true) && $subject instanceof CleaningRequest;
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $user = $token->getUser();
        if (!$user instanceof User) {
            return false;
        }

        $roles = $user->getRoles();
        $isAdmin = in_array('ROLE_ADMIN', $roles, true);
        $isAssignedCleaner = in_array('ROLE_CLEANER', $roles, true)
            && null !== $subject->getAssignedCleaner()
            && $subject->getAssignedCleaner()->getId() === $user->getId();

        return match ($attribute) {
            self::VIEW => $isAdmin
                || $isAssignedCleaner
                || (in_array('ROLE_OWNER', $roles, true) && $subject->getProperty()?->getOwner()?->getId() === $user->getId()),
            // L'état de la mission (validée, pas annulée…) est vérifié dans le
            // contrôleur pour pouvoir afficher un message clair.
            self::COMPLETE => $isAssignedCleaner,
            default => false,
        };
    }
}
