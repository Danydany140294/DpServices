<?php

namespace App\Service;

use App\Entity\CleaningRequest;
use App\Entity\Notification;
use App\Entity\User;
use App\Repository\CleaningRequestRepository;
use App\Repository\UserRepository;
use App\Service\Time\LocalTime;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Décision 10 : désactiver un compte coupe ses accès, et ses missions à venir
 * non terminées repassent « non assignées » ; l'admin est prévenu.
 */
final class UserDeactivationService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly CleaningRequestRepository $missions,
        private readonly UserRepository $users,
        private readonly NotificationService $notifications,
        private readonly ActivityLogService $activityLog,
        private readonly LocalTime $localTime,
    ) {
    }

    /**
     * @return int nombre de missions désassignées
     */
    public function deactivate(User $user): int
    {
        $user->setActive(false);

        $upcoming = $this->missions->createQueryBuilder('m')
            ->where('m.assignedCleaner = :user')
            ->andWhere('m.scheduledDate >= :today')
            ->andWhere('m.status NOT IN (:closed)')
            ->setParameter('user', $user)
            ->setParameter('today', $this->localTime->earliestTodayForQuery())
            ->setParameter('closed', [CleaningRequest::STATUS_COMPLETED, CleaningRequest::STATUS_CANCELLED, CleaningRequest::STATUS_AWAITING_VALIDATION])
            ->getQuery()
            ->getResult();
        // Lot 2 : « à venir » se juge à l'heure du logement de chaque mission.
        $upcoming = array_values(array_filter($upcoming, fn (CleaningRequest $m) => !$this->localTime->isPastDayForProperty($m->getScheduledDate(), $m->getProperty())));

        foreach ($upcoming as $mission) {
            $mission->setAssignedCleaner(null);
            $mission->setAssignedAt(null);
            $mission->setOpenedAt(null);
            $mission->setReminderSentAt(null);
        }
        $this->em->flush();

        $name = trim($user->getFirstname().' '.$user->getLastname());
        $this->activityLog->log('Utilisateur désactivé', sprintf('%s — %d mission(s) désassignée(s)', $name, count($upcoming)), 'Utilisateur n° '.$user->getId(), [['field' => 'Actif', 'old' => 'oui', 'new' => 'non']]);

        // Session 3, point 10 (décision) : propriétaire désactivé : ses missions à venir ne
        // sont PAS annulées ; l'admin est prévenu et les retrouve dans « À traiter ».
        $ownerMissions = in_array('ROLE_OWNER', $user->getRoles(), true) ? $this->missions->countUpcomingForOwner($user, new \DateTime('today')) : 0;

        foreach ($this->users->findByRole('ROLE_ADMIN') as $admin) {
            if ($admin->getId() === $user->getId() || !$admin->isActive()) {
                continue;
            }
            if (count($upcoming) > 0 || 0 === $ownerMissions) {
                $this->notifications->notify(
                    $admin,
                    Notification::TYPE_USER_DEACTIVATED,
                    sprintf('%s a été désactivé(e) : %d mission(s) à venir à réassigner.', $name, count($upcoming)),
                    '/admin/requests'
                );
            }
            if ($ownerMissions > 0) {
                $this->notifications->notify(
                    $admin,
                    Notification::TYPE_USER_DEACTIVATED,
                    sprintf('Propriétaire %s désactivé(e) : %d mission(s) à venir sur ses logements, rien n\'est annulé. À vérifier.', $name, $ownerMissions),
                    '/admin/requests?inactiveOwner=1'
                );
            }
        }

        return count($upcoming);
    }

    public function activate(User $user): void
    {
        $user->setActive(true);
        $this->em->flush();
        $this->activityLog->log('Utilisateur activé', trim($user->getFirstname().' '.$user->getLastname()), 'Utilisateur n° '.$user->getId(), [['field' => 'Actif', 'old' => 'non', 'new' => 'oui']]);
    }
}
