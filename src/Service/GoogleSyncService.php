<?php

namespace App\Service;

use App\Entity\CleaningRequest;
use App\Entity\CleaningService;
use App\Entity\GoogleUnmatchedEvent;
use App\Entity\Notification;
use App\Entity\SyncLog;
use App\Repository\CleaningRequestRepository;
use App\Repository\GoogleUnmatchedEventRepository;
use App\Service\Google\CalendarGatewayInterface;
use App\Service\Google\GoogleAuthRevokedException;
use App\Service\Google\GoogleAuthState;
use App\Service\Google\GoogleEventTime;
use App\Service\Google\GoogleEventTitle;
use App\Service\Google\PropertyMatcher;
use App\Service\Time\LocalTime;
use Doctrine\ORM\EntityManagerInterface;
use Google\Service\Calendar\Event as GoogleEvent;
use Psr\Log\LoggerInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Synchronisation bidirectionnelle Google Agenda <-> missions.
 *
 * Application -> Google (décision 3) : création, validation, déplacement (date
 * ET heure) et annulation sont envoyés à Google par syncMissionToGoogle().
 * Annulation (décision B16) : l'événement est conservé, titre « ANNULÉ - … » ;
 * il n'est jamais réimporté ni ne réactive la mission. En
 * cas d'échec (Google indisponible, délai dépassé), la mission est marquée
 * « error » et renvoyée au passage suivant de la synchronisation.
 *
 * Google -> application :
 *  - un déplacement fait dans Google est appliqué directement, sans validation ;
 *    l'admin est notifié avec l'ancienne et la nouvelle valeur, l'agent aussi,
 *    et c'est journalisé (SyncLog) ;
 *  - si les deux côtés ont changé, la modification la plus récente l'emporte ;
 *  - une mission terminée ou en attente de validation n'est jamais modifiée ;
 *  - un événement supprimé dans Google (statut « cancelled ») annule la mission,
 *    qui n'est jamais supprimée ; l'admin est notifié (décision 4). L'absence
 *    d'un événement dans une liste n'est PAS une suppression : seul Google qui
 *    confirme (statut cancelled, ou 404/410 sur l'événement lui-même) compte ;
 *  - un nouvel événement ne devient une mission que si son logement est
 *    identifié sans ambiguïté (décision 12) ; sinon il est « non associé ».
 */
class GoogleSyncService
{
    /** Ancienne règle, gardée en secours (session 4, point B5 : choix dans Paramètres). */
    public const DEFAULT_SERVICE_NAME = Google\DefaultServiceResolver::LEGACY_NAME;
    public const SYNC_OK = 'synced';
    public const SYNC_ERROR = 'error';

    /** Nombre maximal de vérifications individuelles d'événements absents de la liste. */
    private const MAX_INDIVIDUAL_CHECKS = 50;
    private const MAX_RETRIES_PER_RUN = 50;
    public const LOCK_KEY = 727001;

    public function __construct(
        private readonly CalendarGatewayInterface $googleCalendarService,
        private readonly SectorAssignmentService $sectorAssignmentService,
        private readonly CleaningRequestRepository $cleaningRequestRepository,
        private readonly Google\DefaultServiceResolver $defaultServiceResolver,
        private readonly GoogleUnmatchedEventRepository $unmatchedRepository,
        private readonly PropertyMatcher $propertyMatcher,
        private readonly EntityManagerInterface $entityManager,
        private readonly LoggerInterface $logger,
        private readonly NotificationService $notificationService,
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly GoogleAuthState $authState,
        private readonly LocalTime $localTime,
    ) {
    }

    // ------------------------------------------------------------------
    //  Application -> Google
    // ------------------------------------------------------------------

    /**
     * À appeler après toute création / validation / modification d'horaire /
     * annulation faite dans l'application. Ne lève jamais d'exception.
     */
    public function syncMissionToGoogle(CleaningRequest $mission): bool
    {
        $mission->setLocalChangedAt(new \DateTimeImmutable());

        return $this->pushMission($mission);
    }

    private function pushMission(CleaningRequest $mission): bool
    {
        $eventId = $mission->getGoogleEventId();
        try {
            if (CleaningRequest::STATUS_CANCELLED === $mission->getStatus()) {
                if (empty($eventId)) {
                    $mission->setSyncStatus(self::SYNC_OK);
                } else {
                    // Décision B16 : l'événement est conservé, titre préfixé « ANNULÉ - ».
                    // S'il a été supprimé dans Google, on n'y touche plus (une mise à jour
                    // le ferait réapparaître).
                    $existing = $this->googleCalendarService->getEvent($eventId);
                    if (null === $existing || 'cancelled' === $existing->getStatus()) {
                        $this->markSynced($mission);
                    } else {
                        $this->googleCalendarService->updateGoogleEvent($mission);
                        $this->markSynced($mission);
                        $this->log($mission, SyncLog::ACTION_UPDATE, SyncLog::SOURCE_APP, sprintf('Mission #%d annulée dans l\'application : événement Google conservé, titre « %s »', $mission->getId(), GoogleEventTitle::for($mission)));
                    }
                }
            } elseif (empty($eventId)) {
                if (null === $mission->getId()) {
                    $this->entityManager->persist($mission);
                    $this->entityManager->flush();
                }
                $mission->setGoogleEventId($this->googleCalendarService->createGoogleEvent($mission));
                $mission->setSyncSource(SyncLog::SOURCE_APP);
                $this->markSynced($mission);
                $this->log($mission, SyncLog::ACTION_CREATE, SyncLog::SOURCE_APP, sprintf('Événement Google créé pour la mission #%d', $mission->getId()));
            } else {
                $this->googleCalendarService->updateGoogleEvent($mission);
                $this->markSynced($mission);
                $this->log($mission, SyncLog::ACTION_UPDATE, SyncLog::SOURCE_APP, sprintf('Événement Google mis à jour pour la mission #%d (%s)', $mission->getId(), GoogleEventTime::format(GoogleEventTime::missionStart($mission, $this->localTime->zoneForMission($mission)))));
            }
            $ok = true;
        } catch (\Throwable $e) {
            if ($e instanceof GoogleAuthRevokedException) {
                $this->authState->recordRevoked($e);
            }
            $mission->setSyncStatus(self::SYNC_ERROR);
            $this->log($mission, SyncLog::ACTION_ERROR, SyncLog::SOURCE_APP, sprintf('Envoi vers Google impossible pour la mission #%d (nouvel essai au prochain passage) : %s', $mission->getId(), mb_substr($e->getMessage(), 0, 300)));
            $this->logger->warning('GoogleSyncService: envoi vers Google en échec', ['mission' => $mission->getId(), 'exception' => $e->getMessage()]);
            $ok = false;
        }
        $this->entityManager->flush();

        return $ok;
    }

    /** Compatibilité avec les anciens appels. */
    public function pushCreate(CleaningRequest $mission): void
    {
        $this->syncMissionToGoogle($mission);
    }

    public function revertGoogleEvent(CleaningRequest $mission): void
    {
        $this->syncMissionToGoogle($mission);
    }

    // ------------------------------------------------------------------
    //  Google -> application
    // ------------------------------------------------------------------

    /**
     * @return array{created: int, updated: int, cancelled: int, unmatched: int, skipped: int, retried: int, errors: int, locked: bool, noDefaultService: bool}
     */
    public function pullFromGoogle(?\DateTimeInterface $timeMin = null, ?\DateTimeInterface $timeMax = null): array
    {
        $stats = ['created' => 0, 'updated' => 0, 'cancelled' => 0, 'unmatched' => 0, 'skipped' => 0, 'retried' => 0, 'errors' => 0, 'locked' => false, 'noDefaultService' => false];

        if (!$this->acquireLock()) {
            $stats['locked'] = true;
            $this->logger->info('GoogleSyncService: synchronisation déjà en cours, passage ignoré');

            return $stats;
        }

        try {
            // Session 4, point B5 : plus d'erreur toutes les 15 minutes si aucune prestation
            // par défaut : les événements existants restent suivis, les nouveaux attendent.
            $defaultService = $this->defaultServiceResolver->resolve();
            $stats['noDefaultService'] = null === $defaultService;

            $timeMin ??= new \DateTimeImmutable('-1 day');
            // Une erreur ici (réseau, délai, quota, page manquante) remonte AVANT
            // toute modification : une liste incomplète ne doit rien déclencher.
            $events = $this->googleCalendarService->listEvents($timeMin, $timeMax);
            $this->authState->markRecoveredIfNeeded();

            $seen = [];
            foreach ($events as $event) {
                $seen[(string) $event->getId()] = true;
                try {
                    $this->processEvent($event, $defaultService, $stats);
                } catch (\Throwable $e) {
                    ++$stats['errors'];
                    $this->log(null, SyncLog::ACTION_ERROR, SyncLog::SOURCE_GOOGLE, sprintf('Événement %s non traité : %s', $event->getId(), mb_substr($e->getMessage(), 0, 300)));
                    $this->logger->error('GoogleSyncService: erreur de traitement', ['google_event_id' => $event->getId(), 'exception' => $e->getMessage()]);
                }
                $this->entityManager->flush();
            }

            $this->checkMissingKnownMissions($timeMin, $timeMax, $seen, $stats);
            $this->retryFailedPushes($stats);
            $this->entityManager->flush();
        } catch (GoogleAuthRevokedException $e) {
            // Rien n'a été modifié (l'erreur arrive à la lecture de la liste) :
            // on note la panne une seule fois et on s'arrête.
            $this->authState->recordRevoked($e);
            throw $e;
        } finally {
            $this->releaseLock();
        }

        return $stats;
    }

    /**
     * @param array<string, int|bool> $stats
     */
    private function processEvent(GoogleEvent $event, ?CleaningService $defaultService, array &$stats): void
    {
        $eventId = (string) $event->getId();
        $mission = $this->cleaningRequestRepository->findOneBy(['googleEventId' => $eventId]);

        if (null === $mission) {
            $mission = $this->findMissionByPrivateTag($event);
            if (null !== $mission) {
                $mission->setGoogleEventId($eventId);
            }
        }

        if ('cancelled' === $event->getStatus()) {
            $this->removeUnmatched($eventId);
            if (null !== $mission && $this->handleCancellation($mission)) {
                ++$stats['cancelled'];
            } else {
                ++$stats['skipped'];
            }

            return;
        }

        if (null !== $mission) {
            $this->removeUnmatched($eventId);
            if ($this->reconcile($mission, $event)) {
                ++$stats['updated'];
            } else {
                ++$stats['skipped'];
            }

            return;
        }

        // Événement marqué « ANNULÉ - » sans mission connue : jamais réimporté.
        if (GoogleEventTitle::isCancelled($event->getSummary())) {
            $this->removeUnmatched($eventId);
            ++$stats['skipped'];

            return;
        }

        // Lot 2 : lu d'abord en heure de Paris (rapprochement), puis ramené au fuseau du logement reconnu.
        $start = GoogleEventTime::startInParis($event);
        if (null === $start) {
            $this->recordUnmatched($event, null, 'Événement « journée entière » ou sans heure : non transformé en mission');
            ++$stats['unmatched'];

            return;
        }

        if (null === $defaultService) {
            $this->recordUnmatched($event, $start, 'Aucune prestation par défaut : choisissez-la dans Paramètres (prestation des missions venues de Google)');
            ++$stats['unmatched'];

            return;
        }

        $match = $this->propertyMatcher->match((string) $event->getSummary());
        if (null === $match['property']) {
            $this->recordUnmatched($event, $start, $match['reason']);
            ++$stats['unmatched'];

            return;
        }

        $start = GoogleEventTime::start($event, $this->localTime->zoneForProperty($match['property'])) ?? $start;

        $mission = new CleaningRequest();
        $mission->setProperty($match['property']);
        $mission->setService($defaultService);
        $mission->setScheduledDate(new \DateTime($start->format('Y-m-d')));
        $mission->setScheduledTime(new \DateTime($start->format('H:i:s')));
        $mission->setComment($event->getDescription());
        $mission->setStatus(CleaningRequest::STATUS_PENDING);
        $mission->setGoogleEventId($eventId);
        $mission->setSyncSource(SyncLog::SOURCE_GOOGLE);
        $this->markSynced($mission);

        $cleaner = $this->sectorAssignmentService->findCleanerForProperty($match['property']);
        if (null !== $cleaner && $cleaner->isActive()) {
            $mission->setAssignedCleaner($cleaner);
            $mission->setAssignedAt(new \DateTime());
        }

        $this->entityManager->persist($mission);
        $this->removeUnmatched($eventId);
        $this->log($mission, SyncLog::ACTION_CREATE, SyncLog::SOURCE_GOOGLE, sprintf('Mission créée depuis l\'événement « %s » (%s, %s)', $event->getSummary(), $match['reason'], $start->format('d/m/Y H:i')));

        if (null !== $mission->getAssignedCleaner()) {
            $this->entityManager->flush();
            $this->notificationService->notifyMissionAssigned($mission->getAssignedCleaner(), $mission, $this->urlGenerator->generate('app_calendar'));
        }
        ++$stats['created'];
    }

    /**
     * Rapproche une mission connue de son événement Google. Retourne vrai si la
     * mission a été modifiée par Google.
     */
    private function reconcile(CleaningRequest $mission, GoogleEvent $event): bool
    {
        // Lot 2 : les deux heures dans le fuseau du logement (10 h à La Réunion reste 10 h à La Réunion).
        $zone = $this->localTime->zoneForMission($mission);
        $googleStart = GoogleEventTime::start($event, $zone);
        $appStart = GoogleEventTime::missionStart($mission, $zone);
        $googleUpdated = GoogleEventTime::updatedAt($event);
        $pendingLocal = self::SYNC_ERROR === $mission->getSyncStatus();

        // Mission annulée dans l'app dont la suppression n'a pas encore pu partir.
        if (CleaningRequest::STATUS_CANCELLED === $mission->getStatus()) {
            if ($pendingLocal) {
                $this->pushMission($mission);
            }

            return false;
        }

        if (null === $googleStart || (null !== $appStart && $googleStart->format('Y-m-d H:i') === $appStart->format('Y-m-d H:i'))) {
            if ($pendingLocal) {
                $this->pushMission($mission); // statut, commentaire… restés en attente
            } elseif (self::SYNC_OK !== $mission->getSyncStatus()) {
                $this->markSynced($mission);
            }

            return false;
        }

        // Horaires différents : qui a raison ?
        $googleIsNewer = $this->googleIsNewer($mission, $googleUpdated, $pendingLocal);

        if (in_array($mission->getStatus(), [CleaningRequest::STATUS_COMPLETED, CleaningRequest::STATUS_AWAITING_VALIDATION], true)) {
            if ($googleIsNewer) {
                $this->log($mission, SyncLog::ACTION_UPDATE, SyncLog::SOURCE_GOOGLE, sprintf('Déplacement Google ignoré pour la mission #%d (terminée ou en attente de validation) : %s → %s', $mission->getId(), GoogleEventTime::format($appStart), GoogleEventTime::format($googleStart)));
                $this->notificationService->notifyAdmins(Notification::TYPE_GOOGLE_CHANGE, sprintf('Google : %s déplacé au %s, mais la mission est terminée ou en attente de validation : elle n\'a pas été modifiée.', $mission->getProperty()->getName(), GoogleEventTime::format($googleStart)), '/admin/requests');
                $mission->setLastSyncAt(new \DateTime());
            }

            return false;
        }

        if (!$googleIsNewer) {
            // L'application a la modification la plus récente : on la renvoie à Google.
            $this->pushMission($mission);

            return false;
        }

        // Google l'emporte : application directe (décision 3).
        $mission->setScheduledDate(new \DateTime($googleStart->format('Y-m-d')));
        $mission->setScheduledTime(new \DateTime($googleStart->format('H:i:s')));
        if ($mission->isNeedsConfirmation() || CleaningRequest::STATUS_PENDING_MODIFICATION === $mission->getStatus()) {
            $mission->setNeedsConfirmation(false);
            $mission->setPendingScheduledDate(null);
            $mission->setPendingScheduledTime(null);
            $mission->setPendingComment(null);
            if (CleaningRequest::STATUS_PENDING_MODIFICATION === $mission->getStatus()) {
                $mission->setStatus(CleaningRequest::STATUS_VALIDATED);
            }
        }
        $this->markSynced($mission);

        $change = sprintf('%s : %s → %s', $mission->getProperty()->getName(), GoogleEventTime::format($appStart), GoogleEventTime::format($googleStart));
        $this->log($mission, SyncLog::ACTION_UPDATE, SyncLog::SOURCE_GOOGLE, sprintf('Mission #%d déplacée dans Google et mise à jour : %s', $mission->getId(), $change));
        $this->notificationService->notifyAdmins(Notification::TYPE_GOOGLE_CHANGE, 'Modifié dans Google Agenda — '.$change, '/admin/requests');
        if (null !== ($agent = $mission->getAssignedCleaner()) && $agent->isActive()) {
            $this->notificationService->notify($agent, Notification::TYPE_GOOGLE_CHANGE, 'Mission déplacée — '.$change, '/cleaner');
        }

        return true;
    }

    private function googleIsNewer(CleaningRequest $mission, ?\DateTimeImmutable $googleUpdated, bool $pendingLocal): bool
    {
        if (null === $googleUpdated) {
            return !$pendingLocal;
        }
        if ($pendingLocal) {
            $local = $mission->getLocalChangedAt();

            return null === $local || $googleUpdated > $local;
        }
        $lastSync = $mission->getLastSyncAt();

        return null === $lastSync || $googleUpdated > \DateTimeImmutable::createFromMutable($lastSync);
    }

    /**
     * Décision 4 : événement supprimé dans Google → mission annulée (jamais supprimée).
     */
    private function handleCancellation(CleaningRequest $mission): bool
    {
        if (CleaningRequest::STATUS_CANCELLED === $mission->getStatus()) {
            if (self::SYNC_OK !== $mission->getSyncStatus()) {
                $this->markSynced($mission);
            }

            return false;
        }

        if (in_array($mission->getStatus(), [CleaningRequest::STATUS_COMPLETED, CleaningRequest::STATUS_AWAITING_VALIDATION], true)) {
            if (null === $mission->getLastSyncAt() || $mission->getLastSyncAt() < new \DateTime('-1 hour')) {
                $this->log($mission, SyncLog::ACTION_DELETE, SyncLog::SOURCE_GOOGLE, sprintf('Événement supprimé dans Google, mission #%d conservée (terminée ou en attente de validation)', $mission->getId()));
                $this->notificationService->notifyAdmins(Notification::TYPE_GOOGLE_CHANGE, sprintf('Google : l\'événement de %s du %s a été supprimé, mais la mission est terminée ou en attente de validation : elle est conservée.', $mission->getProperty()->getName(), GoogleEventTime::format(GoogleEventTime::missionStart($mission, $this->localTime->zoneForMission($mission)))), '/admin/requests');
                $mission->setLastSyncAt(new \DateTime());
            }

            return false;
        }

        $mission->setStatus(CleaningRequest::STATUS_CANCELLED);
        $mission->setNeedsConfirmation(false);
        $this->markSynced($mission);
        $label = sprintf('%s du %s', $mission->getProperty()->getName(), GoogleEventTime::format(GoogleEventTime::missionStart($mission, $this->localTime->zoneForMission($mission))));
        $this->log($mission, SyncLog::ACTION_DELETE, SyncLog::SOURCE_GOOGLE, sprintf('Événement supprimé dans Google : mission #%d annulée (%s)', $mission->getId(), $label));
        $this->notificationService->notifyAdmins(Notification::TYPE_GOOGLE_CHANGE, 'Supprimé dans Google Agenda — mission annulée : '.$label, '/admin/requests');
        if (null !== ($agent = $mission->getAssignedCleaner()) && $agent->isActive()) {
            $this->notificationService->notifyMissionCancelled($agent, $mission);
        }

        return true;
    }

    /**
     * Missions connues absentes de la liste : on interroge Google événement par
     * événement. Seule une réponse explicite (introuvable, ou « cancelled »)
     * vaut suppression ; une erreur ne change rien.
     *
     * @param array<string, true>     $seen
     * @param array<string, int|bool> $stats
     */
    private function checkMissingKnownMissions(\DateTimeInterface $timeMin, ?\DateTimeInterface $timeMax, array $seen, array &$stats): void
    {
        $qb = $this->cleaningRequestRepository->createQueryBuilder('cr')
            ->where('cr.googleEventId IS NOT NULL')
            ->andWhere('cr.status NOT IN (:closed)')
            ->andWhere('cr.scheduledDate >= :from')
            ->setParameter('closed', [CleaningRequest::STATUS_CANCELLED, CleaningRequest::STATUS_COMPLETED])
            ->setParameter('from', new \DateTime($timeMin->format('Y-m-d')))
            ->orderBy('cr.scheduledDate', 'ASC');
        if (null !== $timeMax) {
            $qb->andWhere('cr.scheduledDate <= :to')->setParameter('to', new \DateTime($timeMax->format('Y-m-d')));
        }

        $checked = 0;
        foreach ($qb->getQuery()->getResult() as $mission) {
            if (isset($seen[(string) $mission->getGoogleEventId()])) {
                continue;
            }
            if (++$checked > self::MAX_INDIVIDUAL_CHECKS) {
                break;
            }
            try {
                $event = $this->googleCalendarService->getEvent((string) $mission->getGoogleEventId());
            } catch (\Throwable $e) {
                ++$stats['errors'];
                $this->log($mission, SyncLog::ACTION_ERROR, SyncLog::SOURCE_GOOGLE, sprintf('Vérification de l\'événement de la mission #%d impossible (aucune modification) : %s', $mission->getId(), mb_substr($e->getMessage(), 0, 300)));
                continue;
            }
            if (null === $event || 'cancelled' === $event->getStatus()) {
                if ($this->handleCancellation($mission)) {
                    ++$stats['cancelled'];
                }
            } elseif ($this->reconcile($mission, $event)) {
                ++$stats['updated'];
            }
            $this->entityManager->flush();
        }
    }

    /**
     * @param array<string, int|bool> $stats
     */
    private function retryFailedPushes(array &$stats): void
    {
        $failed = $this->cleaningRequestRepository->findBy(['syncStatus' => self::SYNC_ERROR], ['id' => 'ASC'], self::MAX_RETRIES_PER_RUN);
        foreach ($failed as $mission) {
            if ($this->pushMission($mission)) {
                ++$stats['retried'];
            }
        }
    }

    private function findMissionByPrivateTag(GoogleEvent $event): ?CleaningRequest
    {
        $private = $event->getExtendedProperties()?->getPrivate();
        $id = is_array($private) ? ($private['dpServicesMissionId'] ?? null) : null;
        if (null === $id || !ctype_digit((string) $id)) {
            return null;
        }
        $mission = $this->cleaningRequestRepository->find((int) $id);

        return (null !== $mission && empty($mission->getGoogleEventId())) ? $mission : null;
    }

    private function recordUnmatched(GoogleEvent $event, ?\DateTimeImmutable $start, string $reason): void
    {
        $eventId = (string) $event->getId();
        $entry = $this->unmatchedRepository->findOneBy(['googleEventId' => $eventId]);
        $isNew = null === $entry;
        if ($isNew) {
            $entry = new GoogleUnmatchedEvent($eventId);
            $this->entityManager->persist($entry);
        }
        $entry->refresh((string) $event->getSummary(), $start, $reason);
        if ($isNew) {
            $this->log(null, SyncLog::ACTION_ERROR, SyncLog::SOURCE_GOOGLE, sprintf('Événement « %s » non associé : %s', $event->getSummary(), $reason));
        }
    }

    private function removeUnmatched(string $eventId): void
    {
        $entry = $this->unmatchedRepository->findOneBy(['googleEventId' => $eventId]);
        if (null !== $entry) {
            $this->entityManager->remove($entry);
        }
    }

    private function markSynced(CleaningRequest $mission): void
    {
        $mission->setSyncStatus(self::SYNC_OK);
        $mission->setLastSyncAt(new \DateTime());
    }

    private function log(?CleaningRequest $mission, string $action, string $source, string $message): void
    {
        $log = new SyncLog();
        $log->setCleaningRequest($mission);
        $log->setAction($action);
        $log->setSource($source);
        $log->setMessage(mb_substr($message, 0, 1000));
        $this->entityManager->persist($log);
    }

    private function acquireLock(): bool
    {
        try {
            return (bool) $this->entityManager->getConnection()->fetchOne('SELECT pg_try_advisory_lock(?)', [self::LOCK_KEY]);
        } catch (\Throwable) {
            return true; // base sans verrou consultatif : on continue sans protection
        }
    }

    private function releaseLock(): void
    {
        try {
            $this->entityManager->getConnection()->fetchOne('SELECT pg_advisory_unlock(?)', [self::LOCK_KEY]);
        } catch (\Throwable) {
        }
    }
}
