<?php

namespace App\Controller;

use App\Entity\CleaningRequest;
use App\Entity\Incident;
use App\Entity\User;
use App\Form\IncidentType;
use App\Repository\CleaningRequestRepository;
use App\Repository\IncidentRepository;
use App\Service\Incident\IncidentPhotoStorage;
use App\Service\Incident\IncidentService;
use App\Service\Time\LocalTime;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Partie 2 f : signalement de problèmes par l'agent et suivi par l'admin. */
class IncidentController extends AbstractController
{
    use CsrfGuardTrait;

    /**
     * LOT 3 : onglet « Problème » de la barre du bas, assistant en 3 étapes (mission, type, détails).
     * Réutilise le signalement existant : le formulaire est envoyé à app_cleaner_incident, mêmes règles.
     * La mission du moment est présélectionnée.
     */
    #[Route('/cleaner/probleme', name: 'app_cleaner_problem', methods: ['GET'])]
    #[IsGranted('ROLE_CLEANER')]
    public function assistant(Request $request, IncidentService $incidents, CleaningRequestRepository $missions, LocalTime $time): Response
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException();
        }
        $today = $time->todayForQuery($time->zoneForUser($user));
        $list = array_merge($missions->findOverdueForCleaner($user, $today), $missions->findUpcomingForCleaner($user, $today));
        // Missions en retard, du jour et des 2 prochains jours seulement : une liste courte.
        $limite = (clone $today)->modify('+2 days')->format('Y-m-d');
        $list = \array_slice(array_values(array_filter($list, fn (CleaningRequest $m) => $incidents->canReport($m, $user) && $m->getScheduledDate()?->format('Y-m-d') <= $limite)), 0, 8);

        $todayKey = $today->format('Y-m-d');
        $selected = null;
        $wanted = $request->query->getInt('mission');
        foreach ($list as $m) {
            if ($m->getId() === $wanted) {
                $selected = $m;
            }
        }
        foreach ($selected ? [] : $list as $m) {
            if ($m->getScheduledDate()?->format('Y-m-d') === $todayKey && CleaningRequest::STATUS_VALIDATED === $m->getStatus() && null !== $m->getStartedAt()) {
                $selected = $m;
                break;
            }
        }
        foreach ($selected ? [] : $list as $m) {
            if ($m->getScheduledDate()?->format('Y-m-d') === $todayKey) {
                $selected = $m;
                break;
            }
        }
        $selected ??= $list[0] ?? null;

        return $this->render('incident/report.html.twig', [
            'form' => $selected ? $this->createForm(IncidentType::class, new Incident(), ['action' => $this->generateUrl('app_cleaner_incident', ['id' => $selected->getId()])]) : null,
            'mission' => $selected,
            'missions' => $list,
            'previous' => [],
        ]);
    }

    #[Route('/cleaner/missions/{id}/incident', name: 'app_cleaner_incident', methods: ['GET', 'POST'])]
    #[IsGranted('ROLE_CLEANER')]
    public function report(CleaningRequest $mission, Request $request, IncidentService $incidents, IncidentRepository $repo): Response
    {
        $user = $this->getUser();
        if (!$user instanceof User || !$incidents->canReport($mission, $user)) {
            throw $this->createAccessDeniedException('Vous ne pouvez signaler un problème que sur vos missions.');
        }

        $incident = new Incident();
        $form = $this->createForm(IncidentType::class, $incident);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $incidents->report($mission, $user, $incident, $form->get('photoFile')->getData());
            $this->addFlash('success', 'Problème signalé. L\'administrateur est prévenu.');

            return $this->redirectToRoute('app_cleaner');
        }

        return $this->render('incident/report.html.twig', [
            'form' => $form,
            'mission' => $mission,
            'previous' => $repo->findForMissionAndReporter((int) $mission->getId(), $user),
            'missions' => [$mission],
        ], new Response(null, $form->isSubmitted() ? 422 : 200));
    }

    #[Route('/admin/incidents', name: 'app_incidents', methods: ['GET'])]
    #[IsGranted('ROLE_ADMIN')]
    public function index(Request $request, IncidentRepository $repo): Response
    {
        $status = $request->query->getString('status') ?: null;

        return $this->render('incident/index.html.twig', [
            'incidents' => $repo->findForAdmin($status),
            'status' => $status,
            'statuses' => Incident::STATUSES,
        ]);
    }

    #[Route('/admin/incidents/{id}/status', name: 'app_incident_status', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function status(Incident $incident, Request $request, IncidentService $incidents): Response
    {
        $this->denyUnlessCsrf('incident_status'.$incident->getId(), $request);
        try {
            $incidents->changeStatus($incident, $request->request->getString('status'), $request->request->getString('note'));
            $this->addFlash('success', 'Suivi mis à jour.');
        } catch (\InvalidArgumentException $e) {
            $this->addFlash('error', $e->getMessage());
        }

        return $this->redirectToRoute('app_incidents');
    }

    /** Photo servie après contrôle : admin, ou l'agent qui l'a envoyée. Jamais d'adresse publique. */
    #[Route('/incidents/{id}/photo', name: 'app_incident_photo', methods: ['GET'])]
    #[IsGranted('ROLE_USER')]
    public function photo(Incident $incident, IncidentPhotoStorage $photos): Response
    {
        $user = $this->getUser();
        $allowed = $this->isGranted('ROLE_ADMIN') || ($user instanceof User && $incident->getReporter()?->getId() === $user->getId());
        if (!$allowed) {
            throw $this->createAccessDeniedException();
        }
        $path = null !== $incident->getPhoto() ? $photos->path($incident->getPhoto()) : null;
        if (null === $path) {
            throw $this->createNotFoundException();
        }
        $response = new BinaryFileResponse($path);
        $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_INLINE, 'probleme-'.$incident->getId().'.'.pathinfo($path, PATHINFO_EXTENSION));
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        return $response;
    }
}
