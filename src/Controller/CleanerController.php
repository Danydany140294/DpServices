<?php

namespace App\Controller;

use App\Entity\CleaningRequest;
use App\Repository\CleaningRequestRepository;
use App\Repository\NotificationRepository;
use App\Security\MissionVoter;
use App\Service\Mission\MissionWorkflow;
use App\Service\Time\LocalTime;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/cleaner')]
#[IsGranted('ROLE_CLEANER')]
class CleanerController extends AbstractController
{
    use AppUserTrait;

    #[Route('', name: 'app_cleaner')]
    public function index(CleaningRequestRepository $repo, LocalTime $time): Response
    {
        $user = $this->getUser();
        // Lot 2 : « aujourd'hui » à l'heure du secteur de l'agent.
        $today = $time->todayForQuery($time->zoneForUser($this->appUser()));
        $missions = $repo->findUpcomingForCleaner($user, $today);

        // Nombre de missions prévues aujourd'hui (toutes statuts confondus,
        // hors annulées si tu as ce statut — à ajuster si besoin)
        $todayMissionsCount = 0;
        foreach ($missions as $mission) {
            if ($mission->getScheduledDate()->format('Y-m-d') === $today->format('Y-m-d')) {
                ++$todayMissionsCount;
            }
        }

        // Prochaine mission : la première mission VALIDÉE à venir (ni terminée,
        // ni en attente de validation, ni simple proposition non validée).
        $nextMission = null;
        foreach ($missions as $mission) {
            if (CleaningRequest::STATUS_VALIDATED === $mission->getStatus()) {
                $nextMission = $mission;
                break;
            }
        }

        return $this->render('cleaner/index.html.twig', [
            'missions' => $missions,
            'today' => $today,
            'todayMissionsCount' => $todayMissionsCount,
            'nextMission' => $nextMission,
            'overdueMissions' => $repo->findOverdueForCleaner($user, $today),
        ]);
    }

    /** Session 3, point 27 : fiche d'une mission, en lecture seule, pour l'agent assigné. */
    #[Route('/mission/{id}', name: 'app_cleaner_mission', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function mission(CleaningRequest $mission): Response
    {
        $this->denyAccessUnlessGranted(MissionVoter::VIEW, $mission);

        $response = $this->render('cleaner/mission.html.twig', ['mission' => $mission]);
        // Les codes d'accès peuvent y figurer (le jour de la mission) : pas de cache.
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    /** Partie 2 e : « Commencer » enregistre l'heure réelle de début (heure du serveur). */
    #[Route('/{id}/start', name: 'app_cleaner_start', methods: ['POST'])]
    public function start(CleaningRequest $mission, Request $request, MissionWorkflow $workflow): Response
    {
        $this->denyAccessUnlessGranted(MissionVoter::COMPLETE, $mission);

        if (!$this->isCsrfTokenValid('cleaner_start'.$mission->getId(), (string) $request->request->get('_token'))) {
            $this->addFlash('error', 'Jeton de sécurité invalide, veuillez réessayer.');

            return $this->redirectToRoute('app_cleaner');
        }

        if (!$workflow->can(MissionWorkflow::AGENT_START, $mission, $this->appUser())) {
            $this->addFlash('error', 'Cette mission ne peut pas être commencée (déjà commencée, pas encore le jour prévu, ou plus validée).');

            return $this->redirectToRoute('app_cleaner');
        }

        $workflow->agentStart($mission, $this->appUser());
        $this->addFlash('success', 'Début enregistré à '.$mission->getStartedAt()?->format('H:i').'.');

        return $this->redirectToRoute('app_cleaner');
    }

    #[Route('/{id}/complete', name: 'app_cleaner_complete', methods: ['POST'])]
    public function complete(LocalTime $time, CleaningRequest $mission, Request $request, MissionWorkflow $workflow): Response
    {
        // Un agent n'agit que sur les missions qui lui sont assignées.
        $this->denyAccessUnlessGranted(MissionVoter::COMPLETE, $mission);

        if (!$this->isCsrfTokenValid('cleaner_complete'.$mission->getId(), (string) $request->request->get('_token'))) {
            $this->addFlash('error', 'Jeton de sécurité invalide, veuillez réessayer.');

            return $this->redirectToRoute('app_cleaner');
        }

        if (!$workflow->can(MissionWorkflow::AGENT_COMPLETE, $mission, $this->appUser())) {
            $this->addFlash('error', $mission->getScheduledDate()?->format('Y-m-d') > $time->todayString($time->zoneForMission($mission))
                ? sprintf('Cette mission est prévue le %s : vous pourrez la terminer ce jour-là, pas avant le jour prévu.', $mission->getScheduledDate()->format('d/m/Y'))
                : 'Cette mission ne peut pas être terminée (elle n\'est pas validée ou est déjà close).');

            return $this->redirectToRoute('app_cleaner');
        }

        // Décision 11 : la mission attend la validation de l'administrateur.
        $workflow->agentComplete($mission, $this->appUser());
        $this->addFlash('success', 'Mission envoyée pour validation à l\'administrateur.');

        return $this->redirectToRoute('app_cleaner');
    }

    #[Route('/history', name: 'app_cleaner_history')]
    public function history(CleaningRequestRepository $repo, LocalTime $time): Response
    {
        $missions = $repo->findCompletedForCleaner($this->getUser());

        return $this->render('cleaner/history.html.twig', [
            'missions' => $missions,
            'today' => $time->todayForQuery($time->zoneForUser($this->appUser())),
        ]);
    }

    #[Route('/messages', name: 'app_cleaner_messages')]
    public function messages(NotificationRepository $notifications): Response
    {
        // Décision 8 : l'agent voit ses propres notifications, sans messagerie.
        return $this->render('cleaner/messages.html.twig', [
            'notifications' => $notifications->findRecentFor($this->getUser()),
        ]);
    }

    #[Route('/profile', name: 'app_cleaner_profile')]
    public function profile(LocalTime $time): Response
    {
        return $this->render('cleaner/profile.html.twig', [
            'user' => $this->getUser(),

            'today' => $time->todayForQuery($time->zoneForUser($this->appUser())),
        ]);
    }
}
