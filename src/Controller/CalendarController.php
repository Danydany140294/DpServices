<?php

namespace App\Controller;

use App\Entity\CleaningRequest;
use App\Repository\CleaningRequestRepository;
use App\Repository\LeadRepository;
use App\Repository\UserRepository;
use App\Security\MissionVoter;
use App\Service\Color\ReadableTextColor;
use App\Service\Google\CalendarGatewayInterface;
use App\Service\GoogleSyncService;
use App\Service\Mission\MissionWorkflow;
use App\Service\Mission\OverlapDetector;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

class CalendarController extends AbstractController
{
    use AppUserTrait;
    use CsrfGuardTrait;
    /** Secteurs des logements (mêmes valeurs que le formulaire de logement). */
    private const SECTORS = ['montpellier' => 'Montpellier', 'nimes' => 'Nîmes'];

    #[Route('/calendar', name: 'app_calendar')]
    #[IsGranted('ROLE_USER')]
    public function index(UserRepository $userRepository, \App\Repository\PropertyRepository $propertyRepository): Response
    {
        // Les listes nominatives (filtres) ne sont envoyées qu'à l'admin :
        // un propriétaire ne doit jamais voir les noms des autres clients ni des agents.
        $isAdmin = $this->isGranted('ROLE_ADMIN');
        $cleaners = $isAdmin ? $userRepository->findByRole('ROLE_CLEANER') : [];
        $owners = $isAdmin ? $userRepository->findByRole('ROLE_OWNER') : [];

        if ($this->isGranted('ROLE_CLEANER') && !$isAdmin) {
            return $this->render('calendar/cleaner.html.twig', [
                'today' => new \DateTime('today'),
            ]);
        }

        return $this->render('calendar/index.html.twig', [
            'cleaners' => $cleaners,
            'owners' => $owners,
            // Session 3, point 34 : filtres logement, statut, secteur (admin seulement).
            'filterProperties' => $isAdmin ? $propertyRepository->findBy([], ['name' => 'ASC']) : [],
            'filterStatuses' => $isAdmin ? array_diff_key(CleaningRequest::STATUS_LABELS, [CleaningRequest::STATUS_CANCELLED => true]) : [],
            'filterSectors' => $isAdmin ? self::SECTORS : [],
        ]);
    }

    #[Route('/api/calendar/events', name: 'app_calendar_events')]
    #[IsGranted('ROLE_USER')]
    public function events(
        CleaningRequestRepository $repo,
        LeadRepository $leadRepo,
        CalendarGatewayInterface $googleCalendarService,
        Request $request,
    ): JsonResponse {
        $isAdmin = $this->isGranted('ROLE_ADMIN');
        // Les filtres par agent / propriétaire sont réservés à l'admin.
        $cleanerId = $isAdmin ? $request->query->get('cleaner') : null;
        $ownerId = $isAdmin ? $request->query->get('owner') : null;
        // Session 3, point 34 : logement, statut, secteur (admin seulement ; ignorés pour les autres rôles).
        $propertyId = $isAdmin ? $request->query->getInt('property') : 0;
        $statusFilter = $isAdmin ? $request->query->getString('status') : '';
        $sectorFilter = $isAdmin ? $request->query->getString('sector') : '';
        // Ces filtres portent sur les missions : les événements Google bruts et les relances de prospects sont alors masqués.
        $missionOnly = $propertyId > 0 || '' !== $statusFilter || '' !== $sectorFilter;

        $events = [];

        // Chargé une seule fois, réutilisé par les deux boucles (Google + missions locales).
        $requests = $repo->findAll();

        /* ─────────────────────────────
         * GOOGLE CALENDAR (ADMIN UNIQUEMENT)
         * Les événements Google « bruts » ne sont jamais montrés aux
         * propriétaires ni aux agents : l'ancien filtrage par prénom dans le
         * titre faisait voir à une cliente les rendez-vous d'une homonyme.
         * ───────────────────────────── */
        if ($isAdmin && !$missionOnly) {
            try {
                // Tout googleEventId déjà rattaché à une mission locale ne doit
                // JAMAIS être réaffiché comme événement Google "brut".
                $knownGoogleEventIds = array_flip(array_filter(
                    array_map(
                        fn ($r) => $r->getGoogleEventId(),
                        $requests
                    )
                ));

                $timeMin = new \DateTime('-30 days');
                $timeMax = new \DateTime('+90 days');
                $googleEvents = $googleCalendarService->listEvents($timeMin, $timeMax);

                foreach ($googleEvents as $gEvent) {
                    if (isset($knownGoogleEventIds[$gEvent->getId()]) || 'cancelled' === $gEvent->getStatus() || \App\Service\Google\GoogleEventTitle::isCancelled($gEvent->getSummary())) {
                        continue;
                    }

                    $start = $gEvent->getStart();
                    $startDateTime = $start->getDateTime() ?? $start->getDate();

                    if (!$startDateTime) {
                        continue;
                    }

                    $end = $gEvent->getEnd();
                    $endDateTime = $end ? ($end->getDateTime() ?? $end->getDate()) : null;

                    $events[] = [
                        'id' => 'gcal_'.$gEvent->getId(),
                        'title' => $gEvent->getSummary() ?: '(Sans titre)',
                        'start' => $startDateTime,
                        'end' => $endDateTime,

                        'backgroundColor' => $this->googleColorToHex($gEvent->getColorId()),
                        'borderColor' => $this->googleColorToHex($gEvent->getColorId()),
                        'textColor' => ReadableTextColor::on($this->googleColorToHex($gEvent->getColorId())),

                        'classNames' => ['fc-mission-event', 'fc-status-pending'],
                        'extendedProps' => [
                            'source' => 'google',
                            'description' => $gEvent->getDescription(),
                        ],
                    ];
                }
            } catch (\Throwable $e) {
                // ignore Google errors
            }
        }

        /* ─────────────────────────────
         * SYMFONY CLEANING REQUESTS
         * ───────────────────────────── */
        foreach ($requests as $req) {
            // Les missions annulées ne doivent plus apparaître dans le calendrier.
            if ($req->isCancelled()) {
                continue;
            }

            if ($this->isGranted('ROLE_OWNER') && !$this->isGranted('ROLE_ADMIN')) {
                if ($req->getProperty()->getOwner()->getId() !== $this->getUser()->getId()) {
                    continue;
                }
            }

            if ($this->isGranted('ROLE_CLEANER') && !$this->isGranted('ROLE_ADMIN')) {
                if (!$req->getAssignedCleaner()
                    || $req->getAssignedCleaner()->getId() !== $this->getUser()->getId()) {
                    continue;
                }
            }

            if ($cleanerId && (!$req->getAssignedCleaner() || $req->getAssignedCleaner()->getId() != $cleanerId)) {
                continue;
            }

            if ($ownerId && $req->getProperty()->getOwner()->getId() != $ownerId) {
                continue;
            }
            if ($propertyId > 0 && $req->getProperty()->getId() !== $propertyId) {
                continue;
            }
            if ('' !== $statusFilter && $req->getStatus() !== $statusFilter) {
                continue;
            }
            if ('' !== $sectorFilter && $req->getProperty()->getSector() !== $sectorFilter) {
                continue;
            }

            $color = $req->getProperty()->getColor();

            $events[] = [
                'id' => 'cr_'.$req->getId(),
                'title' => $req->getProperty()->getName(),
                'start' => $req->getScheduledDate()->format('Y-m-d').'T'.$req->getScheduledTime()->format('H:i:s'),

                'backgroundColor' => $color,
                'borderColor' => $color,
                'textColor' => ReadableTextColor::on($color),

                'classNames' => [
                    'fc-mission-event',
                    'fc-status-'.strtolower($req->getStatus()),
                ],

                'extendedProps' => [
                    'status' => $req->getStatus(),
                    'statusLabel' => $req->getStatusLabel(),
                    'service' => $req->getService()->getName(),
                    'cleaner' => $req->getAssignedCleaner()
                        ? $req->getAssignedCleaner()->getFirstname().' '.$req->getAssignedCleaner()->getLastname()
                        : 'Non assigné',
                ],
            ];
        }

        /* ─────────────────────────────
         * LEADS (ADMIN ONLY)
         * ───────────────────────────── */
        if ($this->isGranted('ROLE_ADMIN') && !$missionOnly) {
            $leadsToFollow = $leadRepo->findBy(['status' => 'TO_FOLLOW_UP']);

            foreach ($leadsToFollow as $lead) {
                if (!$lead->getNextFollowUp()) {
                    continue;
                }

                $events[] = [
                    'id' => 'lead_'.$lead->getId(),
                    'title' => '📞 Relancer : '.$lead->getCompanyName(),
                    'start' => $lead->getNextFollowUp()->format('Y-m-d'),

                    'backgroundColor' => '#7c3aed',
                    'borderColor' => '#7c3aed',

                    'extendedProps' => [
                        'type' => 'prospection',
                        'city' => $lead->getCity(),
                    ],
                ];
            }
        }

        return $this->json($events);
    }

    #[Route('/api/calendar/events/{id}/move', name: 'app_calendar_move', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function moveEvent(
        CleaningRequest $request,
        Request $httpRequest,
        EntityManagerInterface $em,
        MissionWorkflow $workflow,
        OverlapDetector $overlaps,
    ): JsonResponse {
        $this->denyUnlessCsrf('calendar_move', $httpRequest);
        $data = json_decode($httpRequest->getContent(), true);

        if (empty($data['start'])) {
            return $this->json(['success' => false, 'error' => 'Date manquante'], 400);
        }

        if (!$workflow->can(MissionWorkflow::RESCHEDULE, $request, $this->appUser())) {
            return $this->json(['success' => false, 'error' => 'Une mission terminée, à valider ou annulée ne peut pas être déplacée.'], 422);
        }

        try {
            // Le navigateur envoie une date ISO (UTC) : on la ramène à l'heure de Paris.
            $newStart = (new \DateTimeImmutable((string) $data['start']))->setTimezone(new \DateTimeZone('Europe/Paris'));
        } catch (\Exception) {
            return $this->json(['success' => false, 'error' => 'Date invalide'], 400);
        }

        $before = $workflow->snapshot($request);
        $request->setScheduledDate(new \DateTime($newStart->format('Y-m-d')));
        $request->setScheduledTime(new \DateTime($newStart->format('H:i:s')));
        // Agent et propriétaire prévenus (ancienne et nouvelle valeur), Google mis à jour.
        $workflow->rescheduled($request, $this->appUser(), $before);
        $synced = GoogleSyncService::SYNC_OK === $request->getSyncStatus();

        $warnings = array_filter([
            $overlaps->warningFor($request),
            $synced ? null : 'Déplacement enregistré, mais Google Agenda n\'a pas pu être mis à jour : nouvel essai automatique.',
        ]);

        return $this->json(['success' => true, 'warning' => [] === $warnings ? null : implode("\n\n", $warnings)]);
    }

    private function googleColorToHex(?string $colorId): string
    {
        return match ($colorId) {
            '1' => '#7986CB',
            '2' => '#33B679',
            '3' => '#8E24AA',
            '4' => '#E67C73',
            '5' => '#F6BF26',
            '6' => '#F4511E',
            '7' => '#039BE5',
            '8' => '#616161',
            '9' => '#3F51B5',
            '10' => '#0B8043',
            '11' => '#D50000',
            default => '#4285F4',
        };
    }

    /**
     * Marque la mission comme consultée par l'agent assigné (arrête la relance
     * « mission non consultée »). Pour l'admin ou le propriétaire : rien à faire.
     */
    #[Route('/api/calendar/events/{id}/open', name: 'app_calendar_open', methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    public function open(CleaningRequest $mission, Request $httpRequest, EntityManagerInterface $em): JsonResponse
    {
        $this->denyUnlessCsrf('calendar_open', $httpRequest);
        $this->denyAccessUnlessGranted(MissionVoter::VIEW, $mission);

        $user = $this->getUser();
        if ($mission->getAssignedCleaner() === $user && null === $mission->getOpenedAt()) {
            $mission->setOpenedAt(new \DateTime());
            $em->flush();
        }

        return $this->json(['success' => true]);
    }

    /**
     * Détails d'une mission pour la fenêtre du calendrier.
     */
    #[Route('/api/calendar/events/{id}/details', name: 'app_calendar_details', methods: ['GET'])]
    #[IsGranted('ROLE_USER')]
    public function details(CleaningRequest $mission, \App\Twig\PropertyAccessExtension $access): JsonResponse
    {
        $this->denyAccessUnlessGranted(MissionVoter::VIEW, $mission);
        $cleaner = $mission->getAssignedCleaner();
        // Partie 2 c : codes seulement si AccessCodePolicy l'autorise (sinon null).
        $codes = $mission->getProperty() ? $access->codesFor($mission->getProperty()) : null;

        $response = $this->json([
            'instructions' => $mission->getProperty()?->getInstructions(),
            'accessCodes' => $codes['codes'] ?? null,
            'accessCodesError' => $codes['error'] ?? null,
            'id' => $mission->getId(),
            'property' => $mission->getProperty()?->getName(),
            'service' => $mission->getService()?->getName(),
            'date' => $mission->getScheduledDate()?->format('d/m/Y'),
            'time' => $mission->getScheduledTime()?->format('H:i'),
            'status' => $mission->getStatus(),
            'statusLabel' => $mission->getStatusLabel(),
            'cleaner' => $cleaner ? trim($cleaner->getFirstname().' '.$cleaner->getLastname()) : null,
            'comment' => $mission->getComment(),
        ]);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }
}
