<?php

namespace App\Repository;

use App\Entity\GoogleUnmatchedEvent;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<GoogleUnmatchedEvent>
 */
class GoogleUnmatchedEventRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, GoogleUnmatchedEvent::class);
    }

    /**
     * @return GoogleUnmatchedEvent[]
     */
    public function findForDiagnostic(int $limit = 100): array
    {
        return $this->createQueryBuilder('u')
            ->orderBy('u.startsAt', 'ASC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }
}
