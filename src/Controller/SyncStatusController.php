<?php

namespace App\Controller;

use App\Entity\SyncLog;
use App\Repository\CleaningRequestRepository;
use App\Repository\GoogleUnmatchedEventRepository;
use App\Repository\SyncLogRepository;
use App\Service\Google\GoogleAuthState;
use App\Service\GoogleSyncService;
use App\Service\Monitoring\ScheduledTaskMonitor;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/admin/sync-status')]
#[IsGranted('ROLE_ADMIN')]
class SyncStatusController extends AbstractController
{
    #[Route('', name: 'app_sync_status')]
    public function index(SyncLogRepository $syncLogRepository, GoogleUnmatchedEventRepository $unmatched, CleaningRequestRepository $missions, GoogleAuthState $authState, ScheduledTaskMonitor $tasks, \App\Service\Google\DefaultServiceResolver $defaultService): Response
    {
        $lastSuccessful = $syncLogRepository->findLastSuccessful();
        $errorsLast24h = $syncLogRepository->countErrorsSince(new \DateTime('-24 hours'));
        $recentLogs = $syncLogRepository->findRecent(50);

        return $this->render('sync_status/index.html.twig', [
            'defaultServiceMissing' => null === $defaultService->resolve(), // session 4, point B5
            'lastSuccessful' => $lastSuccessful,
            'googleAuthRevoked' => $authState->isRevoked() ? $syncLogRepository->findLastByAction(SyncLog::ACTION_AUTH_REVOKED) : null,
            'reconnectSteps' => GoogleAuthState::RECONNECT_STEPS,
            'tasks' => $tasks->overview(),
            'errorsLast24h' => $errorsLast24h,
            'recentLogs' => $recentLogs,
            'unmatched' => $unmatched->findForDiagnostic(),
            'pendingPushes' => $missions->findBy(['syncStatus' => GoogleSyncService::SYNC_ERROR], ['scheduledDate' => 'ASC'], 100),
        ]);
    }
}
