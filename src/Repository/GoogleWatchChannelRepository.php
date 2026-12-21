<?php

namespace App\Repository;

use App\Entity\GoogleWatchChannel;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<GoogleWatchChannel>
 */
class GoogleWatchChannelRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, GoogleWatchChannel::class);
    }

    public function findCurrent(): ?GoogleWatchChannel
    {
        return $this->createQueryBuilder('c')
            ->where('c.active = true')
            ->orderBy('c.expiresAt', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * @return GoogleWatchChannel[]
     */
    public function findActive(): array
    {
        return $this->findBy(['active' => true]);
    }
}
