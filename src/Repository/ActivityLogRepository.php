<?php

namespace App\Repository;

use App\Entity\ActivityLog;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<ActivityLog>
 */
class ActivityLogRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ActivityLog::class);
    }

    //    /**
    //     * @return ActivityLog[] Returns an array of ActivityLog objects
    //     */
    //    public function findByExampleField($value): array
    //    {
    //        return $this->createQueryBuilder('a')
    //            ->andWhere('a.exampleField = :val')
    //            ->setParameter('val', $value)
    //            ->orderBy('a.id', 'ASC')
    //            ->setMaxResults(10)
    //            ->getQuery()
    //            ->getResult()
    //        ;
    //    }

    //    public function findOneBySomeField($value): ?ActivityLog
    //    {
    //        return $this->createQueryBuilder('a')
    //            ->andWhere('a.exampleField = :val')
    //            ->setParameter('val', $value)
    //            ->getQuery()
    //            ->getOneOrNullResult()
    //        ;
    //    }

    /**
     * Session 3, point 29 : personnes ayant au moins une ligne d'historique (filtre « Personne »).
     *
     * @return list<\App\Entity\User>
     */
    public function findAuthors(): array
    {
        return $this->getEntityManager()->createQueryBuilder()
            ->select('u')->from(\App\Entity\User::class, 'u')
            ->where('u.id IN (SELECT IDENTITY(l2.author) FROM '.ActivityLog::class.' l2)')
            ->orderBy('u.lastname')->addOrderBy('u.firstname')
            ->getQuery()->getResult();
    }
}
