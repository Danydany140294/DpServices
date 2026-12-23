<?php

namespace App\Service\Google;

use App\Entity\Notification;
use App\Entity\SyncLog;
use App\Repository\SyncLogRepository;
use App\Service\NotificationService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Point E27 : état « connexion Google à refaire ».
 *
 * L'état est lu dans le journal de synchronisation : une ligne « auth_revoked »
 * plus récente que la dernière synchronisation réussie. Les administrateurs sont
 * prévenus UNE fois par panne (pas toutes les 15 minutes) ; dès qu'une
 * synchronisation réussit à nouveau, une nouvelle panne sera de nouveau signalée.
 */
final class GoogleAuthState
{
    /** @var list<string> */
    public const RECONNECT_STEPS = [
        '1. Sur le serveur : docker compose … exec php php bin/console app:google-auth (suivre le lien, se connecter avec le compte Google de l\'agenda).',
        '2. Copier le nouveau jeton dans GOOGLE_CALENDAR_REFRESH_TOKEN du fichier .env.prod.local.',
        '3. Redémarrer : sh bin/ops/deploy.sh dpservices .env.prod.local (ou « docker compose … up -d php cron »).',
        '4. Lancer app:sync-google-pull, ou attendre 15 minutes : l\'alerte disparaît dès qu\'une synchronisation réussit.',
        'Si cela revient toutes les semaines : l\'application Google est en mode « test » dans la console Google ; la passer « en production ».',
    ];

    public function __construct(
        private readonly SyncLogRepository $logs,
        private readonly EntityManagerInterface $em,
        private readonly NotificationService $notifications,
        private readonly UrlGeneratorInterface $urls,
    ) {
    }

    public function isRevoked(): bool
    {
        $revoked = $this->logs->findLastByAction(SyncLog::ACTION_AUTH_REVOKED);
        if (null === $revoked) {
            return false;
        }
        $success = $this->logs->findLastSuccessful();

        // Comparaison par identifiant (ordre d'écriture), plus sûre que l'heure à la seconde près.
        return null === $success || $success->getId() < $revoked->getId();
    }

    /** Appelé après une lecture Google réussie : met fin à l'alerte (une ligne, seulement s'il y avait une panne). */
    public function markRecoveredIfNeeded(): void
    {
        if (!$this->isRevoked()) {
            return;
        }
        $log = new SyncLog();
        $log->setAction(SyncLog::ACTION_RECOVERED);
        $log->setSource(SyncLog::SOURCE_GOOGLE);
        $log->setMessage('Connexion Google rétablie : synchronisation reprise.');
        $this->em->persist($log);
        $this->em->flush();
    }

    /** @return bool vrai si c'est une nouvelle panne (admins prévenus) */
    public function recordRevoked(GoogleAuthRevokedException $e): bool
    {
        if ($this->isRevoked()) {
            return false;
        }
        $log = new SyncLog();
        $log->setAction(SyncLog::ACTION_AUTH_REVOKED);
        $log->setSource(SyncLog::SOURCE_GOOGLE);
        $log->setMessage(mb_substr($e->getMessage(), 0, 500));
        $this->em->persist($log);
        $this->em->flush();

        $this->notifications->notifyAdmins(
            Notification::TYPE_GOOGLE_AUTH_REVOKED,
            'Google Agenda est déconnecté : la synchronisation est arrêtée. Voir « État de la synchronisation » pour la reconnexion.',
            $this->urls->generate('app_sync_status'),
        );

        return true;
    }
}
