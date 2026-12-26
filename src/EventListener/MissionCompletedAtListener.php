<?php

namespace App\EventListener;

use App\Entity\CleaningRequest;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;
use Psr\Clock\ClockInterface;

/**
 * LOT 3 : note le moment où une mission devient « terminée » (fin validée par l'admin, ou
 * terminée par l'admin), et l'efface si elle quitte cet état. Sert à effacer les photos de fin
 * 90 jours après la validation (app:mission-photos:purge). Aucune règle de statut ici :
 * MissionWorkflow reste le seul à décider des passages.
 */
#[AsDoctrineListener(event: Events::onFlush)]
final class MissionCompletedAtListener
{
    public function __construct(private readonly ClockInterface $clock)
    {
    }

    public function onFlush(OnFlushEventArgs $args): void
    {
        $em = $args->getObjectManager();
        $uow = $em->getUnitOfWork();
        $meta = $em->getClassMetadata(CleaningRequest::class);
        $entities = array_merge($uow->getScheduledEntityInsertions(), $uow->getScheduledEntityUpdates());
        foreach ($entities as $mission) {
            if (!$mission instanceof CleaningRequest) {
                continue;
            }
            $completed = CleaningRequest::STATUS_COMPLETED === $mission->getStatus();
            if ($completed && null === $mission->getCompletedAt()) {
                $mission->setCompletedAt($this->clock->now());
            } elseif (!$completed && null !== $mission->getCompletedAt()) {
                $mission->setCompletedAt(null);
            } else {
                continue;
            }
            $uow->recomputeSingleEntityChangeSet($meta, $mission);
        }
    }
}
