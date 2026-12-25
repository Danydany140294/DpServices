<?php

namespace App\Service\Property;

use App\Entity\CleaningRequest;
use App\Entity\Property;
use App\Entity\User;
use App\Service\Time\LocalTime;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Partie 2 c : qui peut LIRE les codes d'accès d'un logement.
 *  - administrateur actif : toujours ;
 *  - propriétaire du logement : toujours ;
 *  - agent : seulement s'il a, sur ce logement, une mission validée (ou dont la
 *    fin attend la validation) datée d'AUJOURD'HUI (session 3, point 5 : décision
 *    du gérant, le jour de la mission seulement ; avant : de la veille au lendemain).
 *  - tout autre compte : jamais.
 */
final class AccessCodePolicy
{
    public const DAYS_AROUND = 0;

    public function __construct(private readonly EntityManagerInterface $em, private readonly LocalTime $time)
    {
    }

    public function canSee(?User $user, Property $property): bool
    {
        if (null === $user || !$user->isActive()) {
            return false;
        }
        $roles = $user->getRoles();
        if (in_array('ROLE_ADMIN', $roles, true)) {
            return true;
        }
        if (in_array('ROLE_OWNER', $roles, true) && $property->getOwner()?->getId() === $user->getId()) {
            return true;
        }
        if (!in_array('ROLE_CLEANER', $roles, true)) {
            return false;
        }
        // « Aujourd'hui » à l'heure locale du logement (lot 2 : fuseau de son secteur).
        $today = $this->time->today($this->time->zoneForProperty($property));
        $count = (int) $this->em->createQueryBuilder()
            ->select('COUNT(m.id)')
            ->from(CleaningRequest::class, 'm')
            ->where('m.property = :p')
            ->andWhere('m.assignedCleaner = :u')
            ->andWhere('m.status IN (:statuses)')
            ->andWhere('m.scheduledDate BETWEEN :from AND :to')
            ->setParameter('p', $property)
            ->setParameter('u', $user)
            ->setParameter('statuses', [CleaningRequest::STATUS_VALIDATED, CleaningRequest::STATUS_AWAITING_VALIDATION])
            ->setParameter('from', $today->modify('-'.self::DAYS_AROUND.' day')->format('Y-m-d'))
            ->setParameter('to', $today->modify('+'.self::DAYS_AROUND.' day')->format('Y-m-d'))
            ->getQuery()->getSingleScalarResult();

        return $count > 0;
    }
}
