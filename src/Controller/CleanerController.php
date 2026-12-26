<?php

namespace App\Controller;

use App\Entity\CleaningRequest;
use App\Entity\Notification;
use App\Repository\CleaningRequestRepository;
use App\Repository\MissionChecklistItemRepository;
use App\Repository\MissionPhotoRepository;
use App\Repository\NotificationRepository;
use App\Security\MissionVoter;
use App\Service\Mission\FinishCheck;
use App\Service\Mission\MissionWorkflow;
use App\Service\NotificationService;
use App\Service\Time\LocalTime;
use Doctrine\ORM\EntityManagerInterface;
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

    /**
     * LOT 3 : accueil « journée en un coup d'œil ». Mission du moment juste après le bonjour,
     * puis le reste de la journée (urgentes en tête), « À venir », terminées repliées.
     */
    #[Route('', name: 'app_cleaner')]
    public function index(CleaningRequestRepository $repo, LocalTime $time, MissionChecklistItemRepository $items, MissionPhotoRepository $photos, \App\Service\Interface\Bandeau $bandeau): Response
    {
        $user = $this->appUser();
        // « Aujourd'hui » à l'heure du secteur de l'agent.
        $zone = $time->zoneForUser($user);
        $today = $time->todayForQuery($zone);
        $missions = $repo->findUpcomingForCleaner($user, $today);
        $todayKey = $today->format('Y-m-d');

        $todayMissions = array_values(array_filter($missions, fn (CleaningRequest $m) => $m->getScheduledDate()?->format('Y-m-d') === $todayKey));
        $done = array_values(array_filter($todayMissions, fn (CleaningRequest $m) => \in_array($m->getStatus(), [CleaningRequest::STATUS_AWAITING_VALIDATION, CleaningRequest::STATUS_COMPLETED], true)));
        $open = array_values(array_filter($todayMissions, fn (CleaningRequest $m) => !\in_array($m, $done, true)));
        // Urgentes d'abord, puis commencées, puis par heure.
        usort($open, fn (CleaningRequest $a, CleaningRequest $b) => [$b->isUrgent(), null !== $b->getStartedAt(), $a->getScheduledTime()?->format('H:i')] <=> [$a->isUrgent(), null !== $a->getStartedAt(), $b->getScheduledTime()?->format('H:i')]);
        // Mission du moment : celle commencée, sinon la première validée à faire.
        $current = null;
        foreach ($open as $m) {
            if (null !== $m->getStartedAt() && CleaningRequest::STATUS_VALIDATED === $m->getStatus()) {
                $current = $m;
                break;
            }
        }
        if (null === $current) {
            foreach ($open as $m) {
                if (CleaningRequest::STATUS_VALIDATED === $m->getStatus()) {
                    $current = $m;
                    break;
                }
            }
        }
        $rest = array_values(array_filter($open, fn (CleaningRequest $m) => $m !== $current));
        $upcoming = array_values(array_filter($missions, fn (CleaningRequest $m) => $m->getScheduledDate()?->format('Y-m-d') > $todayKey && CleaningRequest::STATUS_VALIDATED === $m->getStatus()));

        // À venir : groupé par jour (les 5 prochains jours qui ont des missions).
        $days = [];
        foreach ($upcoming as $m) {
            $days[$m->getScheduledDate()->format('Y-m-d')][] = $m;
        }
        $days = \array_slice($days, 0, 5, true);

        $ids = array_map(fn (CleaningRequest $m) => (int) $m->getId(), $todayMissions);
        $minutes = 0;
        foreach ($done as $m) {
            $minutes += (int) $m->getRealMinutes();
        }

        // A4 : bandeau partagé. Avancement du jour et prochaine mission ; photo du logement en cours ou du prochain.
        $next = $upcoming[0] ?? null;
        $cible = $current ?? ($rest[0] ?? null) ?? $next;
        $nbFait = \count($done);
        $heure = fn (CleaningRequest $m) => $m->getScheduledTime()?->format('H:i').' · '.$m->getProperty()?->getName();
        if (null !== $current && null !== $current->getStartedAt()) {
            $info = ['titre' => 'En cours : '.$heure($current), 'texte' => $nbFait.($nbFait > 1 ? ' missions faites' : ' mission faite').' sur '.\count($todayMissions)];
        } elseif (null !== $current) {
            $info = ['titre' => 'Prochaine : '.$heure($current), 'texte' => $nbFait.($nbFait > 1 ? ' missions faites' : ' mission faite').' sur '.\count($todayMissions)];
        } elseif ([] !== $todayMissions && [] === $open) {
            $info = ['titre' => 'Journée terminée', 'texte' => $nbFait.' mission'.($nbFait > 1 ? 's' : '').' faite'.($nbFait > 1 ? 's' : '').' aujourd’hui', 'icone' => 'coche'];
        } elseif (null !== $next) {
            $info = ['titre' => 'Aucune mission aujourd’hui', 'texte' => 'Prochaine : '.$next->getScheduledDate()?->format('d/m').' à '.$heure($next), 'icone' => 'calendrier'];
        } else {
            $info = ['titre' => 'Aucune mission prévue', 'texte' => 'Les nouvelles missions apparaîtront ici.', 'icone' => 'calendrier'];
        }

        return $this->render('cleaner/index.html.twig', [
            'bandeau' => $bandeau->pour($user, $cible?->getProperty(), $info, [] !== $todayMissions ? ['fait' => $nbFait, 'total' => \count($todayMissions)] : null),
            'missions' => $missions,
            'today' => $today,
            'todayMissions' => $todayMissions,
            'todayMissionsCount' => \count($todayMissions),
            'current' => $current,
            'rest' => $rest,
            'done' => $done,
            'days' => $days,
            'nextMission' => $upcoming[0] ?? null,
            'counts' => $items->countsFor($ids),
            'minutesDone' => $minutes,
            'overdueMissions' => $repo->findOverdueForCleaner($user, $today),
            'dayFinished' => [] !== $todayMissions && [] === $open,
        ]);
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

        // LOT 3 : on enchaîne sur la checklist (ou les photos s'il n'y a pas de checklist).
        return $this->redirectToRoute('app_cleaner_checklist', ['id' => $mission->getId()]);
    }

    /**
     * LOT 3 : s'il reste des tâches non cochées ou s'il manque des photos, l'agent DOIT dire pourquoi
     * (règle vérifiée ici, côté serveur). Jamais bloquant : avec une raison, la fin part « à valider »
     * et l'admin voit la raison avant de valider.
     */
    #[Route('/{id}/complete', name: 'app_cleaner_complete', methods: ['POST'])]
    public function complete(LocalTime $time, CleaningRequest $mission, Request $request, MissionWorkflow $workflow, FinishCheck $finish, EntityManagerInterface $em, NotificationService $notifications): Response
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

        try {
            $why = $finish->checkReason($mission, $request->request->get('finish_reason') ? (string) $request->request->get('finish_reason') : null, (string) $request->request->get('finish_note', ''));
        } catch (\InvalidArgumentException $e) {
            $this->addFlash('error', $e->getMessage());

            return $this->redirectToRoute('app_cleaner_finish', ['id' => $mission->getId()]);
        }
        $state = $finish->evaluate($mission);
        $mission->setFinishReason($why['reason'])->setFinishNote($why['note']);
        $em->flush();

        // Décision 11 : la mission attend la validation de l'administrateur.
        $workflow->agentComplete($mission, $this->appUser());
        if (null !== $why['reason']) {
            $notifications->notifyAdmins(
                Notification::TYPE_FINISH_WITH_REASON,
                sprintf('%s : %s. Raison : %s%s', (string) $mission->getProperty()?->getName(), FinishCheck::summary($state), FinishCheck::reasonLabel($why['reason']), null !== $why['note'] ? ' — '.$why['note'] : ''),
                $this->generateUrl('app_request_control', ['id' => $mission->getId()]),
                $this->appUser(),
            );
        }
        $this->addFlash('success', 'Ménage envoyé. L\'équipe vérifie la fin de mission.');
        // A5 (A3 b) : petits points dorés sur l'accueil, seulement juste après la fin d'une mission.
        $this->addFlash('mission_finie', '1');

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
