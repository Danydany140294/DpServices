<?php

namespace App\Service;

use App\Entity\CleaningRequest;
use App\Entity\Notification;
use App\Entity\User;
use App\Service\Time\LocalTime;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Service central de création des notifications in-app (J37-J39, J41).
 * Toute notification visible dans la cloche de l'interface passe par ici.
 */
class NotificationService
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly CleanerSmsService $cleanerSmsService,
        private readonly LoggerInterface $logger,
        private readonly ActivityLogService $journal,
        private readonly LocalTime $localTime,
    ) {
    }

    /** Lot 2 (fuseaux) : « 10:00 (heure de La Réunion) » pour un logement hors métropole, « 10:00 » sinon. */
    private function heure(CleaningRequest $m): string
    {
        return $m->getScheduledTime()->format('H:i').LocalTime::zoneSuffix($this->localTime->zoneForMission($m));
    }

    /**
     * Point E26 : un SMS en échec (délai, quota, erreur 500, clé absente) ne bloque
     * jamais et n'est jamais compté comme envoyé ; l'échec est tracé dans le journal
     * d'activité visible de l'admin (sans numéro ni clé : destinataire et motif court).
     */
    private function smsFailed(User $recipient, \Throwable $e): void
    {
        $this->logger->warning('NotificationService: échec envoi SMS (notification in-app envoyée malgré tout)', [
            'user_id' => $recipient->getId(),
            'exception' => $e::class,
        ]);
        try {
            $this->journal->log('Échec d\'envoi SMS', sprintf('%s %s — %s', $recipient->getFirstname(), $recipient->getLastname(), mb_substr($e->getMessage(), 0, 160)));
        } catch (\Throwable) {
            // Le journal ne doit pas faire échouer l'action en cours.
        }
    }

    public function notify(User $recipient, string $type, string $message, ?string $link = null): Notification
    {
        $notification = new Notification();
        $notification->setRecipient($recipient);
        $notification->setType($type);
        $notification->setMessage($message);
        $notification->setLink($link);

        $this->entityManager->persist($notification);
        $this->entityManager->flush();

        return $notification;
    }

    /**
     * Notifie tous les administrateurs actifs (in-app). Retourne le nombre de notifiés.
     */
    public function notifyAdmins(string $type, string $message, ?string $link = null, ?User $except = null): int
    {
        $count = 0;
        foreach ($this->entityManager->getRepository(User::class)->findAll() as $user) {
            if (!$user->isActive() || !in_array('ROLE_ADMIN', $user->getRoles(), true)) {
                continue;
            }
            if (null !== $except && $user->getId() === $except->getId()) {
                continue;
            }
            $this->notify($user, $type, $message, $link);
            ++$count;
        }

        return $count;
    }

    /**
     * Notification dans l'application, doublée d'un SMS si demandé. L'échec du SMS
     * ne bloque jamais (la notification existe déjà).
     */
    public function notifyWithSms(User $recipient, string $type, string $message, ?string $link, bool $sms): void
    {
        $this->notify($recipient, $type, $message, $link);
        if (!$sms) {
            return;
        }
        try {
            $this->cleanerSmsService->sendSms($recipient, $message);
        } catch (\Throwable $e) {
            $this->smsFailed($recipient, $e);
        }
    }

    public function notifyMissionAssigned(User $cleaner, CleaningRequest $cleaningRequest, string $calendarUrl): void
    {
        $message = sprintf(
            'Nouvelle mission : %s le %s à %s',
            $cleaningRequest->getProperty()->getName(),
            $cleaningRequest->getScheduledDate()->format('d/m/Y'),
            $this->heure($cleaningRequest)
        );

        $this->notify($cleaner, Notification::TYPE_MISSION_ASSIGNED, $message, $calendarUrl);

        try {
            $this->cleanerSmsService->sendSms($cleaner, $message);
        } catch (\Throwable $e) {
            $this->smsFailed($cleaner, $e);
        }
    }

    public function notifyMissionCancelled(User $cleaner, CleaningRequest $cleaningRequest): void
    {
        $message = sprintf(
            'Mission annulée : %s le %s à %s',
            $cleaningRequest->getProperty()->getName(),
            $cleaningRequest->getScheduledDate()->format('d/m/Y'),
            $this->heure($cleaningRequest)
        );

        $this->notify($cleaner, Notification::TYPE_MISSION_CANCELLED, $message);

        try {
            $this->cleanerSmsService->sendSms($cleaner, $message);
        } catch (\Throwable $e) {
            $this->smsFailed($cleaner, $e);
        }
    }

    public function notifyMissionReminder(User $cleaner, CleaningRequest $cleaningRequest): void
    {
        $message = sprintf(
            'Rappel : mission non consultée — %s le %s à %s',
            $cleaningRequest->getProperty()->getName(),
            $cleaningRequest->getScheduledDate()->format('d/m/Y'),
            $this->heure($cleaningRequest)
        );

        $this->notify($cleaner, Notification::TYPE_MISSION_REMINDER, $message);

        try {
            $this->cleanerSmsService->sendSms($cleaner, $message);
        } catch (\Throwable $e) {
            $this->smsFailed($cleaner, $e);
        }
    }

    /**
     * J53 : notifie le propriétaire (in-app + SMS) que sa mission de ménage
     * a été effectuée. Non-bloquant : si le propriétaire n'a pas de
     * téléphone ou si l'envoi SMS échoue, la notification in-app est
     * quand même créée et l'erreur est simplement loguée.
     */
    public function notifyMissionCompleted(User $owner, CleaningRequest $cleaningRequest): void
    {
        $message = sprintf(
            'Ménage terminé : %s le %s à %s',
            $cleaningRequest->getProperty()->getName(),
            $cleaningRequest->getScheduledDate()->format('d/m/Y'),
            $this->heure($cleaningRequest)
        );

        $this->notify($owner, Notification::TYPE_MISSION_COMPLETED, $message);

        try {
            $this->cleanerSmsService->sendSms($owner, $message);
        } catch (\Throwable $e) {
            $this->smsFailed($owner, $e);
        }
    }
}
