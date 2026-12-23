<?php

namespace App\Service\Incident;

use App\Entity\CleaningRequest;
use App\Entity\Incident;
use App\Entity\Notification;
use App\Entity\User;
use App\Service\ActivityLogService;
use App\Service\NotificationService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/** Partie 2 f : signalement d'un problème par l'agent, suivi par l'admin. */
final class IncidentService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly IncidentPhotoStorage $photos,
        private readonly NotificationService $notifications,
        private readonly ActivityLogService $journal,
    ) {
    }

    /** L'agent assigné peut signaler sur sa mission, sauf si elle est annulée. */
    public function canReport(CleaningRequest $m, ?User $user): bool
    {
        return $user instanceof User && $user->isActive()
            && in_array('ROLE_CLEANER', $user->getRoles(), true)
            && $m->getAssignedCleaner()?->getId() === $user->getId()
            && CleaningRequest::STATUS_CANCELLED !== $m->getStatus()
            && CleaningRequest::STATUS_PENDING !== $m->getStatus();
    }

    public function report(CleaningRequest $m, User $agent, Incident $incident, ?UploadedFile $photo): Incident
    {
        $incident->setMission($m)->setReporter($agent)->setStatus(Incident::STATUS_OPEN);
        if (null !== $photo) {
            $incident->setPhoto($this->photos->store($photo));
        }
        $this->em->persist($incident);
        $this->em->flush();

        $this->notifications->notifyAdmins(
            Notification::TYPE_INCIDENT_REPORTED,
            sprintf('Problème signalé par %s : %s — %s, %s', $agent->getFirstname(), $incident->getTypeLabel(), $m->getProperty()?->getName() ?? 'logement', $m->getScheduledDate()?->format('d/m/Y') ?? ''),
            '/admin/incidents',
            $agent,
        );
        $this->journal->log('Problème signalé', sprintf('%s — %s (mission du %s)', $incident->getTypeLabel(), $m->getProperty()?->getName() ?? '', $m->getScheduledDate()?->format('d/m/Y') ?? ''), 'Problème n° '.$incident->getId());

        return $incident;
    }

    public function changeStatus(Incident $incident, string $status, ?string $note): void
    {
        if (!isset(Incident::STATUSES[$status])) {
            throw new \InvalidArgumentException('Statut inconnu.');
        }
        $old = $incident->getStatusLabel();
        $incident->setStatus($status);
        if (null !== $note && '' !== trim($note)) {
            $incident->setResolutionNote(mb_substr($note, 0, 2000));
        }
        $incident->setResolvedAt(Incident::STATUS_RESOLVED === $status ? new \DateTimeImmutable() : null);
        $this->em->flush();
        $this->journal->log('Suivi d\'un problème signalé', sprintf('n° %d : %s → %s', $incident->getId(), $old, $incident->getStatusLabel()), 'Problème n° '.$incident->getId(), [['field' => 'Statut', 'old' => $old, 'new' => $incident->getStatusLabel()]]);
    }
}
