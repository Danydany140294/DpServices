<?php

namespace App\Service\Mission;

use App\Entity\CleaningRequest;
use App\Entity\User;

/**
 * LOT 3 : qui peut VOIR les photos de fin d'une mission.
 *  - administrateur actif : toujours ;
 *  - agent assigné à la mission (actif) : toujours ;
 *  - propriétaire du logement : seulement APRÈS la validation de la fin par l'admin (mission « terminée ») ;
 *  - tout autre compte : jamais.
 * Ajouter ou supprimer une photo : l'agent assigné, tant que la fin n'est pas envoyée
 * (même condition que « Terminer » : MissionWorkflow::AGENT_COMPLETE).
 */
final class MissionPhotoPolicy
{
    public function canView(?User $user, CleaningRequest $m): bool
    {
        if (null === $user || !$user->isActive()) {
            return false;
        }
        $roles = $user->getRoles();
        if (\in_array('ROLE_ADMIN', $roles, true)) {
            return true;
        }
        if (\in_array('ROLE_CLEANER', $roles, true) && $m->getAssignedCleaner()?->getId() === $user->getId()) {
            return true;
        }

        return \in_array('ROLE_OWNER', $roles, true)
            && $m->getProperty()?->getOwner()?->getId() === $user->getId()
            && CleaningRequest::STATUS_COMPLETED === $m->getStatus();
    }
}
