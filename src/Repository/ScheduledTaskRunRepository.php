<?php

namespace App\Repository;

use App\Entity\ScheduledTaskRun;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<ScheduledTaskRun> */
class ScheduledTaskRunRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ScheduledTaskRun::class);
    }

    public function findLast(string $command): ?ScheduledTaskRun
    {
        return $this->findOneBy(['command' => $command], ['id' => 'DESC']);
    }

    public function findLastFinished(string $command): ?ScheduledTaskRun
    {
        return $this->createQueryBuilder('r')
            ->where('r.command = :c')->andWhere('r.status IN (:s)')
            ->setParameter('c', $command)
            ->setParameter('s', [ScheduledTaskRun::STATUS_SUCCESS, ScheduledTaskRun::STATUS_FAILURE, ScheduledTaskRun::STATUS_NOT_CONFIGURED])
            ->orderBy('r.id', 'DESC')->setMaxResults(1)
            ->getQuery()->getOneOrNullResult();
    }

    /**
     * Échecs consécutifs les plus récents (on s'arrête au premier succès ; les
     * passages ignorés pour chevauchement ne comptent pas).
     *
     * @return list<ScheduledTaskRun>
     */
    public function findCurrentFailureStreak(string $command, int $max = 50): array
    {
        $runs = $this->createQueryBuilder('r')
            ->where('r.command = :c')->andWhere('r.status IN (:s)')
            ->setParameter('c', $command)
            ->setParameter('s', [ScheduledTaskRun::STATUS_SUCCESS, ScheduledTaskRun::STATUS_FAILURE, ScheduledTaskRun::STATUS_NOT_CONFIGURED])
            ->orderBy('r.id', 'DESC')->setMaxResults($max)
            ->getQuery()->getResult();
        $streak = [];
        foreach ($runs as $run) {
            if (ScheduledTaskRun::STATUS_FAILURE !== $run->getStatus()) {
                break; // une réussite ou un « non configuré » termine la série
            }
            $streak[] = $run;
        }

        return $streak;
    }

    public function purgeBefore(\DateTimeImmutable $limit): int
    {
        return $this->createQueryBuilder('r')->delete()
            ->where('r.startedAt < :l')->setParameter('l', $limit)
            ->getQuery()->execute();
    }
}
