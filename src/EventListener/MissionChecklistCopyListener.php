<?php

namespace App\EventListener;

use App\Entity\CleaningRequest;
use App\Entity\MissionChecklistItem;
use App\Service\Checklist\ChecklistParser;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;

/**
 * LOT 3 : la checklist est copiée dans la mission au moment où elle devient « validée »
 * (modèle de la prestation, puis tâches propres au logement, rangées par pièce).
 * Une seule fois : checklistCopiedAt est posé même si le modèle est vide, si bien que
 * changer le modèle plus tard ne modifie jamais une mission déjà validée ou commencée.
 * Aucune règle de statut ici : MissionWorkflow reste le seul à décider des passages.
 */
#[AsDoctrineListener(event: Events::onFlush)]
final class MissionChecklistCopyListener
{
    public function onFlush(OnFlushEventArgs $args): void
    {
        $em = $args->getObjectManager();
        $uow = $em->getUnitOfWork();
        $candidates = [];
        foreach ($uow->getScheduledEntityInsertions() as $entity) {
            if ($entity instanceof CleaningRequest) {
                $candidates[] = $entity;
            }
        }
        foreach ($uow->getScheduledEntityUpdates() as $entity) {
            if ($entity instanceof CleaningRequest && \array_key_exists('status', $uow->getEntityChangeSet($entity))) {
                $candidates[] = $entity;
            }
        }

        $itemMeta = $em->getClassMetadata(MissionChecklistItem::class);
        $missionMeta = $em->getClassMetadata(CleaningRequest::class);
        foreach ($candidates as $mission) {
            if (CleaningRequest::STATUS_VALIDATED !== $mission->getStatus() || null !== $mission->getChecklistCopiedAt()) {
                continue;
            }
            $tasks = array_merge(
                ChecklistParser::parse($mission->getService()?->getChecklistTemplate()),
                ChecklistParser::parse($mission->getProperty()?->getChecklistExtra()),
            );
            $position = 0;
            foreach (ChecklistParser::groupByRoom($tasks) as $t) {
                $item = new MissionChecklistItem($mission, $t['room'], $t['label'], ++$position);
                $em->persist($item);
                $uow->computeChangeSet($itemMeta, $item);
            }
            $mission->setChecklistCopiedAt(new \DateTimeImmutable());
            $uow->recomputeSingleEntityChangeSet($missionMeta, $mission);
        }
    }
}
