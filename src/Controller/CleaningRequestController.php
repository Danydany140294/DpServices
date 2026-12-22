<?php

namespace App\Controller;

use App\Entity\CleaningRequest;
use App\Form\CleaningRequestType;
use App\Repository\CleaningRequestRepository;
use App\Repository\UserRepository;
use App\Service\ActivityLogService;
use App\Service\EmailService;
use App\Service\Mission\MissionWorkflow;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/admin/requests')]
#[IsGranted('ROLE_ADMIN')]
class CleaningRequestController extends AbstractController
{
    use CsrfGuardTrait;

    public function __construct(
        private ActivityLogService $logger,
        private EmailService $emailService,
        private \App\Service\GoogleSyncService $googleSyncService,
        private \App\Service\NotificationService $notificationService,
        private MissionWorkflow $workflow,
    ) {}

    #[Route('', name: 'app_requests')]
    public function index(CleaningRequestRepository $repo, Request $request, \Knp\Component\Pager\PaginatorInterface $paginator): Response
    {
        $status = $request->query->get('status');
        $date = $request->query->get('date');
        $overdue = $request->query->getBoolean('overdue');
        $query = $repo->findWithFiltersQuery($status, $date, $overdue);
        $requests = $paginator->paginate($query, $request->query->getInt('page', 1), 10);

        return $this->render('cleaning_request/index.html.twig', [
            'requests' => $requests,
            'currentStatus' => $status,
            'currentDate' => $date,
            'overdue' => $overdue,
        ]);
    }

    #[Route('/pending', name: 'app_requests_pending')]
    public function pending(CleaningRequestRepository $repo): Response
    {
        $pendingRequests = $repo->findBy(['needsConfirmation' => true]);

        return $this->render('cleaning_request/pending.html.twig', [
            'requests' => $pendingRequests,
        ]);
    }

    #[Route('/{id}/accept-modification', name: 'app_request_accept_modification', methods: ['POST'])]
    public function acceptModification(
        CleaningRequest $cleaningRequest,
        Request $request,
        EntityManagerInterface $em
    ): Response {
        if (!$this->isCsrfTokenValid('accept' . $cleaningRequest->getId(), $request->request->get('_token'))) {
            $this->addFlash('error', 'Token de sécurité invalide.');
            return $this->redirectToRoute('app_requests_pending');
        }

        if ($cleaningRequest->getPendingScheduledDate() !== null) {
            $cleaningRequest->setScheduledDate($cleaningRequest->getPendingScheduledDate());
        }
        if ($cleaningRequest->getPendingScheduledTime() !== null) {
            $cleaningRequest->setScheduledTime($cleaningRequest->getPendingScheduledTime());
        }
        if ($cleaningRequest->getPendingComment() !== null) {
            $cleaningRequest->setComment($cleaningRequest->getPendingComment());
        }

        $cleaningRequest->setPendingScheduledDate(null);
        $cleaningRequest->setPendingScheduledTime(null);
        $cleaningRequest->setPendingComment(null);
        $cleaningRequest->setNeedsConfirmation(false);
        $cleaningRequest->setStatus(CleaningRequest::STATUS_VALIDATED);
        $cleaningRequest->setSyncStatus('synced');
        $cleaningRequest->setLastSyncAt(new \DateTime());

        $em->flush();

        $this->logger->log('Modification Google acceptée', $cleaningRequest->getProperty()->getName() . ' — ' . $cleaningRequest->getScheduledDate()->format('d/m/Y'));
        $this->addFlash('success', 'Modification acceptée.');

        return $this->redirectToRoute('app_requests_pending');
    }

    #[Route('/{id}/reject-modification', name: 'app_request_reject_modification', methods: ['POST'])]
    public function rejectModification(
        CleaningRequest $cleaningRequest,
        Request $request,
        EntityManagerInterface $em
    ): Response {
        if (!$this->isCsrfTokenValid('reject' . $cleaningRequest->getId(), $request->request->get('_token'))) {
            $this->addFlash('error', 'Token de sécurité invalide.');
            return $this->redirectToRoute('app_requests_pending');
        }

        $cleaningRequest->setPendingScheduledDate(null);
        $cleaningRequest->setPendingScheduledTime(null);
        $cleaningRequest->setPendingComment(null);
        $cleaningRequest->setNeedsConfirmation(false);
        $cleaningRequest->setStatus(CleaningRequest::STATUS_VALIDATED);

        $em->flush();
        // Remet l'événement Google à l'état actuel de la mission.
        $this->googleSyncService->syncMissionToGoogle($cleaningRequest);

        $this->logger->log('Modification Google refusée', $cleaningRequest->getProperty()->getName() . ' — ' . $cleaningRequest->getScheduledDate()->format('d/m/Y'));
        $this->addFlash('success', 'Modification refusée, Google Agenda remis à jour.');

        return $this->redirectToRoute('app_requests_pending');
    }

    #[Route('/new', name: 'app_request_new')]
    public function new(Request $request, EntityManagerInterface $em, UserRepository $userRepository): Response
    {
        $cleaningRequest = new CleaningRequest();
        $cleaningRequest->setStatus(CleaningRequest::STATUS_PENDING);
        $form = $this->createForm(CleaningRequestType::class, $cleaningRequest, ['cleaners' => $userRepository->findActiveCleaners()]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $em->persist($cleaningRequest);
            $em->flush();
            $this->workflow->adminCreated($cleaningRequest, $this->getUser());

            $this->addFlash('success', 'Demande créée. Validez-la pour prévenir l\'agent et le propriétaire.');

            return $this->redirectToRoute('app_requests');
        }

        return $this->render('cleaning_request/new.html.twig', ['form' => $form]);
    }

    /**
     * Valider une demande en attente, ou modifier (date, heure, agent…) une
     * mission validée. Refusé pour une mission terminée, à valider ou annulée.
     */
    #[Route('/{id}/validate', name: 'app_request_validate')]
    public function validate(CleaningRequest $cleaningRequest, Request $request, UserRepository $userRepository): Response
    {
        $action = CleaningRequest::STATUS_PENDING === $cleaningRequest->getStatus() ? MissionWorkflow::VALIDATE : MissionWorkflow::RESCHEDULE;
        if (!$this->workflow->can($action, $cleaningRequest, $this->getUser())) {
            $this->addFlash('error', sprintf('Une mission « %s » ne peut plus être modifiée.', $cleaningRequest->getStatusLabel()));

            return $this->redirectToRoute('app_requests');
        }

        $before = $this->workflow->snapshot($cleaningRequest);
        $form = $this->createForm(CleaningRequestType::class, $cleaningRequest, ['cleaners' => $userRepository->findActiveCleaners($cleaningRequest->getAssignedCleaner())]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            if (MissionWorkflow::VALIDATE === $action) {
                $this->workflow->validate($cleaningRequest, $this->getUser(), $before);
                $this->addFlash('success', 'Demande validée.');
            } else {
                $this->workflow->rescheduled($cleaningRequest, $this->getUser(), $before);
                $this->addFlash('success', 'Mission modifiée. Les personnes concernées sont prévenues.');
            }

            return $this->redirectToRoute('app_requests');
        }

        return $this->render('cleaning_request/validate.html.twig', [
            'form' => $form,
            'cleaningRequest' => $cleaningRequest,
            'isValidation' => MissionWorkflow::VALIDATE === $action,
        ]);
    }

    /** « Valider la fin » (mission à valider) ou « Marquer terminée » (mission validée). */
    #[Route('/{id}/complete', name: 'app_request_complete', methods: ['POST'])]
    public function complete(CleaningRequest $cleaningRequest, Request $request): Response
    {
        $this->denyUnlessCsrf('complete'.$cleaningRequest->getId(), $request);
        $action = CleaningRequest::STATUS_AWAITING_VALIDATION === $cleaningRequest->getStatus() ? MissionWorkflow::VALIDATE_COMPLETION : MissionWorkflow::ADMIN_COMPLETE;
        if (!$this->workflow->can($action, $cleaningRequest, $this->getUser())) {
            $this->addFlash('error', sprintf('Une mission « %s » ne peut pas être terminée.', $cleaningRequest->getStatusLabel()));

            return $this->redirectToRoute('app_requests');
        }
        $this->workflow->complete($cleaningRequest, $this->getUser());
        $this->addFlash('success', 'Mission terminée. Le propriétaire est prévenu.');

        return $this->redirectToRoute('app_requests');
    }

    #[Route('/{id}/cancel', name: 'app_request_cancel', methods: ['POST'])]
    public function cancel(CleaningRequest $cleaningRequest, Request $request): Response
    {
        $this->denyUnlessCsrf('cancel'.$cleaningRequest->getId(), $request);
        if (!$this->workflow->can(MissionWorkflow::ADMIN_CANCEL, $cleaningRequest, $this->getUser())) {
            $this->addFlash('error', sprintf('Une mission « %s » ne peut pas être annulée.', $cleaningRequest->getStatusLabel()));

            return $this->redirectToRoute('app_requests');
        }
        $this->workflow->cancel($cleaningRequest, $this->getUser());
        $this->addFlash('success', 'Mission annulée. L\'agent et le propriétaire sont prévenus.');

        return $this->redirectToRoute('app_requests');
    }

    /**
     * Décision 11 : l'administrateur renvoie la mission à l'agent (statut
     * « validée ») avec un motif facultatif.
     */
    #[Route('/{id}/reject-completion', name: 'app_request_reject_completion', methods: ['POST'])]
    public function rejectCompletion(CleaningRequest $cleaningRequest, Request $request): Response
    {
        $this->denyUnlessCsrf('reject_completion'.$cleaningRequest->getId(), $request);
        if (!$this->workflow->can(MissionWorkflow::REJECT_COMPLETION, $cleaningRequest, $this->getUser())) {
            $this->addFlash('error', 'Cette mission n\'attend pas de validation.');

            return $this->redirectToRoute('app_requests');
        }
        $this->workflow->rejectCompletion($cleaningRequest, $this->getUser(), mb_substr(trim((string) $request->request->get('reason', '')), 0, 500));
        $this->addFlash('success', 'Mission renvoyée à l\'agent.');

        return $this->redirectToRoute('app_requests');
    }
}
