<?php

namespace App\Repository;

use App\Entity\ProspectOpposition;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<ProspectOpposition>
 */
class ProspectOppositionRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ProspectOpposition::class);
    }

    /**
     * @param list<string> $hashes
     */
    public function anyOf(array $hashes): bool
    {
        $hashes = array_values(array_filter($hashes));
        if ([] === $hashes) {
            return false;
        }

        return (int) $this->createQueryBuilder('o')
            ->select('COUNT(o.id)')
            ->where('o.valueHash IN (:h)')
            ->setParameter('h', $hashes)
            ->getQuery()
            ->getSingleScalarResult() > 0;
    }
}
