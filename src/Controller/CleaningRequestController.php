<?php

namespace App\Controller;

use App\Entity\CleaningRequest;
use App\Form\CleaningRequestType;
use App\Repository\CleaningRequestRepository;
use App\Repository\MissionPhotoRepository;
use App\Repository\UserRepository;
use App\Service\ActivityLogService;
use App\Service\Mission\FinishCheck;
use App\Service\Mission\MissionWorkflow;
use App\Service\Mission\OverlapDetector;
use App\Service\Time\LocalTime;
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
    use MissionListTrait;
    use AppUserTrait;
    use CsrfGuardTrait;

    public function __construct(
        private ActivityLogService $logger,
        private \App\Service\GoogleSyncService $googleSyncService,
        private MissionWorkflow $workflow,
    ) {
    }

    #[Route('', name: 'app_requests')]
    public function index(\App\Repository\MissionListQuery $lists, Request $request, \Knp\Component\Pager\PaginatorInterface $paginator, CleaningRequestRepository $repo): Response
    {
        $status = $request->query->get('status');
        $date = $request->query->get('date');
        $overdue = $request->query->getBoolean('overdue');
        // Session 3, point 12 : tri en base (aujourd'hui, à venir, passées), onglets, mise en évidence.
        $filters = [
            'status' => is_string($status) ? $status : null,
            'date' => is_string($date) ? $date : null,
            'overdue' => $overdue,
            'unassigned' => $request->query->getBoolean('unassigned'),
            'pastPending' => $request->query->getBoolean('pastPending'),
            'inactiveOwner' => $request->query->getBoolean('inactiveOwner'),
        ];

        return $this->render('cleaning_request/index.html.twig', $this->missionList($request, $lists, $paginator, $filters) + [
            'currentStatus' => $status,
            'currentDate' => $date,
            'overdue' => $overdue,
            // Session 3, point 26 : le bouton n'apparaît que s'il y a quelque chose à examiner.
            'pendingModificationsCount' => $repo->count(['needsConfirmation' => true]),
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
        EntityManagerInterface $em,
    ): Response {
        if (!$this->isCsrfTokenValid('accept'.$cleaningRequest->getId(), $request->request->get('_token'))) {
            $this->addFlash('error', 'Token de sécurité invalide.');

            return $this->redirectToRoute('app_requests_pending');
        }
        if (!$this->hasPendingModification($cleaningRequest)) {
            $this->addFlash('error', sprintf('Aucune modification en attente sur cette mission (« %s »).', $cleaningRequest->getStatusLabel()));

            return $this->redirectToRoute('app_requests_pending');
        }
        $before = $this->workflow->snapshot($cleaningRequest);
        $wasPending = CleaningRequest::STATUS_PENDING === $cleaningRequest->getStatus();

        if (null !== $cleaningRequest->getPendingScheduledDate()) {
            $cleaningRequest->setScheduledDate($cleaningRequest->getPendingScheduledDate());
        }
        if (null !== $cleaningRequest->getPendingScheduledTime()) {
            $cleaningRequest->setScheduledTime($cleaningRequest->getPendingScheduledTime());
        }
        if (null !== $cleaningRequest->getPendingComment()) {
            $cleaningRequest->setComment($cleaningRequest->getPendingComment());
        }

        $cleaningRequest->setPendingScheduledDate(null);
        $cleaningRequest->setPendingScheduledTime(null);
        $cleaningRequest->setPendingComment(null);
        $cleaningRequest->setNeedsConfirmation(false);
        // Une demande encore en attente le reste ; une mission validée le redevient.
        $cleaningRequest->setStatus($wasPending ? CleaningRequest::STATUS_PENDING : CleaningRequest::STATUS_VALIDATED);

        $em->flush();
        // Agent et propriétaire prévenus du changement, Google remis à jour (règles communes).
        $this->workflow->rescheduled($cleaningRequest, $this->appUser(), $before);

        $this->logger->log('Modification Google acceptée', $cleaningRequest->getProperty()->getName().' — '.$cleaningRequest->getScheduledDate()->format('d/m/Y'));
        $this->addFlash('success', 'Modification acceptée.');

        return $this->redirectToRoute('app_requests_pending');
    }

    #[Route('/{id}/reject-modification', name: 'app_request_reject_modification', methods: ['POST'])]
    public function rejectModification(
        CleaningRequest $cleaningRequest,
        Request $request,
        EntityManagerInterface $em,
    ): Response {
        if (!$this->isCsrfTokenValid('reject'.$cleaningRequest->getId(), $request->request->get('_token'))) {
            $this->addFlash('error', 'Token de sécurité invalide.');

            return $this->redirectToRoute('app_requests_pending');
        }
        if (!$this->hasPendingModification($cleaningRequest)) {
            $this->addFlash('error', sprintf('Aucune modification en attente sur cette mission (« %s »).', $cleaningRequest->getStatusLabel()));

            return $this->redirectToRoute('app_requests_pending');
        }
        $wasPending = CleaningRequest::STATUS_PENDING === $cleaningRequest->getStatus();

        $cleaningRequest->setPendingScheduledDate(null);
        $cleaningRequest->setPendingScheduledTime(null);
        $cleaningRequest->setPendingComment(null);
        $cleaningRequest->setNeedsConfirmation(false);
        $cleaningRequest->setStatus($wasPending ? CleaningRequest::STATUS_PENDING : CleaningRequest::STATUS_VALIDATED);

        $em->flush();
        // Remet l'événement Google à l'état actuel de la mission.
        $this->googleSyncService->syncMissionToGoogle($cleaningRequest);

        $this->logger->log('Modification Google refusée', $cleaningRequest->getProperty()->getName().' — '.$cleaningRequest->getScheduledDate()->format('d/m/Y'));
        $this->addFlash('success', 'Modification refusée, Google Agenda remis à jour.');

        return $this->redirectToRoute('app_requests_pending');
    }

    /**
     * Ancienne file « modification Google à confirmer » : seulement pour une mission
     * qui a vraiment une modification en attente et n'est ni terminée, ni à valider,
     * ni annulée (avant : une requête forgée remettait « validée » une mission close).
     */
    private function hasPendingModification(CleaningRequest $m): bool
    {
        $open = in_array($m->getStatus(), [CleaningRequest::STATUS_PENDING, CleaningRequest::STATUS_VALIDATED, CleaningRequest::STATUS_PENDING_MODIFICATION], true);

        return $open && ($m->isNeedsConfirmation() || CleaningRequest::STATUS_PENDING_MODIFICATION === $m->getStatus());
    }

    #[Route('/new', name: 'app_request_new')]
    public function new(Request $request, EntityManagerInterface $em, UserRepository $userRepository, OverlapDetector $overlaps): Response
    {
        $cleaningRequest = new CleaningRequest();
        $cleaningRequest->setStatus(CleaningRequest::STATUS_PENDING);
        $form = $this->createForm(CleaningRequestType::class, $cleaningRequest, ['cleaners' => $userRepository->findActiveCleaners()]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $em->persist($cleaningRequest);
            $em->flush();
            $this->workflow->adminCreated($cleaningRequest, $this->appUser());

            $this->addFlash('success', 'Demande créée. Validez-la pour prévenir l\'agent et le propriétaire.');
            $this->rememberHighlight($request, $cleaningRequest->getId());
            if ($warning = $overlaps->warningFor($cleaningRequest)) {
                $this->addFlash('warning', $warning);
            }

            return $this->redirectToRoute('app_requests');
        }

        return $this->render('cleaning_request/new.html.twig', ['form' => $form]);
    }

    /**
     * Valider une demande en attente, ou modifier (date, heure, agent…) une
     * mission validée. Refusé pour une mission terminée, à valider ou annulée.
     */
    #[Route('/{id}/validate', name: 'app_request_validate')]
    public function validate(CleaningRequest $cleaningRequest, Request $request, UserRepository $userRepository, OverlapDetector $overlaps): Response
    {
        $action = CleaningRequest::STATUS_PENDING === $cleaningRequest->getStatus() ? MissionWorkflow::VALIDATE : MissionWorkflow::RESCHEDULE;
        if (!$this->workflow->can($action, $cleaningRequest, $this->appUser())) {
            $this->addFlash('error', sprintf('Une mission « %s » ne peut plus être modifiée.', $cleaningRequest->getStatusLabel()));

            return $this->backToList($request, 'app_requests');
        }

        $before = $this->workflow->snapshot($cleaningRequest);
        $form = $this->createForm(CleaningRequestType::class, $cleaningRequest, ['cleaners' => $userRepository->findActiveCleaners($cleaningRequest->getAssignedCleaner())]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            if (MissionWorkflow::VALIDATE === $action) {
                $this->workflow->validate($cleaningRequest, $this->appUser(), $before);
                $this->addFlash('success', 'Demande validée.');
                // Session 3, point 8 : permis, mais signalé jusqu'à ce qu'un agent soit assigné.
                if (null === $cleaningRequest->getAssignedCleaner()) {
                    $this->addFlash('warning', 'Demande validée sans agent : elle reste dans « À traiter » du tableau de bord tant qu\'aucun agent n\'est assigné.');
                }
            } else {
                $this->workflow->rescheduled($cleaningRequest, $this->appUser(), $before);
                $this->addFlash('success', 'Mission modifiée. Les personnes concernées sont prévenues.');
            }
            // Partie 2 d : avertir d'un chevauchement, sans bloquer.
            if ($warning = $overlaps->warningFor($cleaningRequest)) {
                $this->addFlash('warning', $warning);
            }
            $this->rememberHighlight($request, $cleaningRequest->getId());

            return $this->backToList($request, 'app_requests', recomputePage: true);
        }

        return $this->render('cleaning_request/validate.html.twig', [
            'form' => $form,
            'cleaningRequest' => $cleaningRequest,
            'isValidation' => MissionWorkflow::VALIDATE === $action,
            'back_params' => self::listBackParams($request),
        ]);
    }

    /** Partie 2 e : l'admin consulte et corrige les heures réelles (motif obligatoire, tracé). */
    #[Route('/{id}/times', name: 'app_request_times', methods: ['GET', 'POST'])]
    public function times(CleaningRequest $cleaningRequest, Request $request, LocalTime $time): Response
    {
        // Lot 2 : heures saisies et affichées à l'heure locale du logement.
        $zone = $time->zoneForMission($cleaningRequest);
        if (!$this->workflow->can(MissionWorkflow::CORRECT_TIMES, $cleaningRequest, $this->appUser())) {
            $this->addFlash('error', sprintf('Les heures d\'une mission « %s » ne se corrigent pas.', $cleaningRequest->getStatusLabel()));

            return $this->backToList($request, 'app_requests');
        }

        $error = null;
        if ($request->isMethod('POST')) {
            $this->denyUnlessCsrf('request_times'.$cleaningRequest->getId(), $request);
            try {
                $this->workflow->correctTimes(
                    $cleaningRequest,
                    $this->appUser(),
                    $this->parseLocal((string) $request->request->get('started_at'), $zone),
                    $this->parseLocal((string) $request->request->get('finished_at'), $zone),
                    (string) $request->request->get('reason'),
                );
                $this->addFlash('success', 'Heures enregistrées. La correction est notée dans l\'historique.');

                return $this->backToList($request, 'app_requests');
            } catch (\InvalidArgumentException $e) {
                $error = $e->getMessage();
            }
        }

        return $this->render('cleaning_request/times.html.twig', [
            'cleaningRequest' => $cleaningRequest,
            'error' => $error,
            'back_params' => self::listBackParams($request),
            'fuseau' => $zone->getName(),
        ], new Response(null, null === $error ? 200 : 422));
    }

    /** Champ « datetime-local » (heure locale du logement) ; vide = aucune heure. */
    private function parseLocal(string $value, \DateTimeZone $zone): ?\DateTimeImmutable
    {
        $value = trim($value);
        if ('' === $value) {
            return null;
        }
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $value, $zone);
        if (false === $d || $d->format('Y-m-d\TH:i') !== $value) {
            throw new \InvalidArgumentException('Heure invalide.');
        }

        return $d;
    }

    /**
     * LOT 3 : contrôle avant de valider la fin : raison donnée par l'agent, checklist cochée ou non,
     * photos de fin. Les boutons « Valider la fin » et « Renvoyer à l'agent » restent ceux du workflow.
     */
    #[Route('/{id}/controle', name: 'app_request_control', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function control(CleaningRequest $cleaningRequest, Request $request, FinishCheck $finish, MissionPhotoRepository $photos): Response
    {
        $response = $this->render('cleaning_request/control.html.twig', [
            'mission' => $cleaningRequest,
            'state' => $finish->evaluate($cleaningRequest),
            'photos' => $photos->forMission($cleaningRequest),
            'reason' => FinishCheck::reasonLabel($cleaningRequest->getFinishReason()),
            'back_params' => self::listBackParams($request),
        ]);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    /**
     * LOT 6, choix 6.3 B : valider une demande en attente avec l'agent proposé par le tableau de bord.
     * Le serveur revérifie tout : droits du workflow, agent actif, et chevauchement au moment même.
     * Si l'agent n'est plus libre, rien n'est validé : on ouvre le formulaire habituel pour choisir.
     */
    #[Route('/{id}/valider-avec/{agent}', name: 'app_request_validate_proposed', requirements: ['id' => '\d+', 'agent' => '\d+'], methods: ['POST'])]
    public function validateProposed(CleaningRequest $cleaningRequest, int $agent, Request $request, UserRepository $users, OverlapDetector $overlaps): Response
    {
        $this->denyUnlessCsrf('valider_propose'.$cleaningRequest->getId(), $request);
        if (CleaningRequest::STATUS_PENDING !== $cleaningRequest->getStatus() || !$this->workflow->can(MissionWorkflow::VALIDATE, $cleaningRequest, $this->appUser())) {
            $this->addFlash('error', sprintf('Une demande « %s » ne se valide plus ici.', $cleaningRequest->getStatusLabel()));

            return $this->redirectToRoute('app_admin');
        }
        $choisi = $users->find($agent);
        if (null === $choisi || !$choisi->isActive() || !in_array('ROLE_CLEANER', $choisi->getRoles(), true)) {
            $this->addFlash('error', 'Cet agent n’est pas disponible. Choisissez un agent dans le formulaire.');

            return $this->redirectToRoute('app_request_validate', ['id' => $cleaningRequest->getId()]);
        }

        $before = $this->workflow->snapshot($cleaningRequest);
        $cleaningRequest->setAssignedCleaner($choisi);
        if ([] !== $overlaps->overlapsFor($cleaningRequest)) {
            $cleaningRequest->setAssignedCleaner($before['cleaner']);
            $this->addFlash('error', sprintf('%s n’est plus libre sur ce créneau : rien n’a été validé. Choisissez un autre agent.', $choisi->getFirstname() ?: 'Cet agent'));

            return $this->redirectToRoute('app_request_validate', ['id' => $cleaningRequest->getId()]);
        }
        $this->workflow->validate($cleaningRequest, $this->appUser(), $before);
        $this->addFlash('success', sprintf('Demande validée avec %s.', $choisi->getFirstname() ?: 'l’agent'));

        return $this->redirectToRoute('app_admin');
    }

    /** « Valider la fin » (mission à valider) ou « Marquer terminée » (mission validée). */
    #[Route('/{id}/complete', name: 'app_request_complete', methods: ['POST'])]
    public function complete(CleaningRequest $cleaningRequest, Request $request): Response
    {
        $this->denyUnlessCsrf('complete'.$cleaningRequest->getId(), $request);
        $action = CleaningRequest::STATUS_AWAITING_VALIDATION === $cleaningRequest->getStatus() ? MissionWorkflow::VALIDATE_COMPLETION : MissionWorkflow::ADMIN_COMPLETE;
        if (!$this->workflow->can($action, $cleaningRequest, $this->appUser())) {
            $this->addFlash('error', sprintf('Une mission « %s » ne peut pas être terminée.', $cleaningRequest->getStatusLabel()));

            return $this->backToList($request, 'app_requests');
        }
        $this->workflow->complete($cleaningRequest, $this->appUser());
        $this->addFlash('success', 'Mission terminée. Le propriétaire est prévenu.');

        return $this->backToList($request, 'app_requests');
    }

    #[Route('/{id}/cancel', name: 'app_request_cancel', methods: ['POST'])]
    public function cancel(CleaningRequest $cleaningRequest, Request $request): Response
    {
        $this->denyUnlessCsrf('cancel'.$cleaningRequest->getId(), $request);
        if (!$this->workflow->can(MissionWorkflow::ADMIN_CANCEL, $cleaningRequest, $this->appUser())) {
            $this->addFlash('error', sprintf('Une mission « %s » ne peut pas être annulée.', $cleaningRequest->getStatusLabel()));

            return $this->backToList($request, 'app_requests');
        }
        $this->workflow->cancel($cleaningRequest, $this->appUser());
        $this->addFlash('success', 'Mission annulée. L\'agent et le propriétaire sont prévenus.');

        return $this->backToList($request, 'app_requests');
    }

    /**
     * Décision 11 : l'administrateur renvoie la mission à l'agent (statut
     * « validée ») avec un motif facultatif.
     */
    #[Route('/{id}/reject-completion', name: 'app_request_reject_completion', methods: ['POST'])]
    public function rejectCompletion(CleaningRequest $cleaningRequest, Request $request): Response
    {
        $this->denyUnlessCsrf('reject_completion'.$cleaningRequest->getId(), $request);
        if (!$this->workflow->can(MissionWorkflow::REJECT_COMPLETION, $cleaningRequest, $this->appUser())) {
            $this->addFlash('error', 'Cette mission n\'attend pas de validation.');

            return $this->backToList($request, 'app_requests');
        }
        $this->workflow->rejectCompletion($cleaningRequest, $this->appUser(), mb_substr(trim((string) $request->request->get('reason', '')), 0, 500));
        $this->addFlash('success', 'Mission renvoyée à l\'agent.');

        return $this->backToList($request, 'app_requests');
    }
}
