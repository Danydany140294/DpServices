<?php

namespace App\Repository;

use App\Entity\CleaningRequest;
use App\Entity\MissionChecklistItem;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<MissionChecklistItem> */
class MissionChecklistItemRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, MissionChecklistItem::class);
    }

    /** @return list<MissionChecklistItem> */
    public function forMission(CleaningRequest $m): array
    {
        return $this->findBy(['mission' => $m], ['position' => 'ASC', 'id' => 'ASC']);
    }

    /**
     * @param list<int> $missionIds
     *
     * @return array<int, array{total: int, done: int}> compte des tâches par mission (accueil de l'agent)
     */
    public function countsFor(array $missionIds): array
    {
        if ([] === $missionIds) {
            return [];
        }
        $rows = $this->createQueryBuilder('i')
            ->select('IDENTITY(i.mission) AS mission', 'COUNT(i.id) AS total', 'SUM(CASE WHEN i.done = true THEN 1 ELSE 0 END) AS done')
            ->andWhere('i.mission IN (:ids)')->setParameter('ids', $missionIds)
            ->groupBy('i.mission')
            ->getQuery()->getArrayResult();
        $out = [];
        foreach ($rows as $r) {
            $out[(int) $r['mission']] = ['total' => (int) $r['total'], 'done' => (int) $r['done']];
        }

        return $out;
    }
}
