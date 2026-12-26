<?php

namespace App\Repository;

use App\Entity\CleaningRequest;
use App\Entity\MissionPhoto;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<MissionPhoto> */
class MissionPhotoRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, MissionPhoto::class);
    }

    /** @return list<MissionPhoto> */
    public function forMission(CleaningRequest $m): array
    {
        return $this->findBy(['mission' => $m], ['createdAt' => 'ASC', 'id' => 'ASC']);
    }

    public function countFor(CleaningRequest $m): int
    {
        return $this->count(['mission' => $m]);
    }

    public function findByClientId(CleaningRequest $m, string $clientId): ?MissionPhoto
    {
        return $this->findOneBy(['mission' => $m, 'clientId' => $clientId]);
    }
}
