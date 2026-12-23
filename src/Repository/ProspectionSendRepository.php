<?php

namespace App\Repository;

use App\Entity\ProspectionSend;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<ProspectionSend>
 */
class ProspectionSendRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ProspectionSend::class);
    }

    /**
     * Envois du jour (réels ou simulés) sur un canal, pour le plafond quotidien.
     */
    public function countToday(string $channel): int
    {
        return (int) $this->createQueryBuilder('s')
            ->select('COUNT(s.id)')
            ->where('s.channel = :c')
            ->andWhere('s.status IN (:st)')
            ->andWhere('s.createdAt >= :today')
            ->setParameter('c', $channel)
            ->setParameter('st', [ProspectionSend::STATUS_SENT, ProspectionSend::STATUS_SIMULATED, ProspectionSend::STATUS_PENDING])
            ->setParameter('today', new \DateTimeImmutable('today'))
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * @return ProspectionSend[]
     */
    public function findRecent(int $limit = 100): array
    {
        return $this->findBy([], ['createdAt' => 'DESC', 'id' => 'DESC'], $limit);
    }
}
