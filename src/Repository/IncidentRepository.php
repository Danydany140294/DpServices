<?php

namespace App\Repository;

use App\Entity\Incident;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<Incident> */
class IncidentRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Incident::class);
    }

    /** @return list<Incident> non résolus d'abord, puis les plus récents */
    public function findForAdmin(?string $status): array
    {
        $qb = $this->createQueryBuilder('i')
            ->addSelect('m', 'p')
            ->join('i.mission', 'm')
            ->join('m.property', 'p')
            ->addOrderBy("CASE WHEN i.status = 'resolved' THEN 1 ELSE 0 END", 'ASC')
            ->addOrderBy('i.createdAt', 'DESC')
            ->setMaxResults(200);
        if (null !== $status && isset(Incident::STATUSES[$status])) {
            $qb->andWhere('i.status = :s')->setParameter('s', $status);
        }

        return $qb->getQuery()->getResult();
    }

    public function countUnresolved(): int
    {
        return (int) $this->createQueryBuilder('i')->select('COUNT(i.id)')
            ->andWhere('i.status <> :r')->setParameter('r', Incident::STATUS_RESOLVED)
            ->getQuery()->getSingleScalarResult();
    }

    /** @return list<Incident> */
    public function findForMission(int $missionId): array
    {
        return $this->findBy(['mission' => $missionId], ['createdAt' => 'DESC']);
    }
}
