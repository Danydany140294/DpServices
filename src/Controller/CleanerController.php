<?php

namespace App\Controller;

use App\Repository\CleaningRequestRepository;
use App\Repository\NotificationRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use App\Entity\CleaningRequest;
use App\Security\MissionVoter;
use App\Entity\Notification;
use App\Service\ActivityLogService;
use App\Service\NotificationService;
use Symfony\Component\HttpFoundation\Request;

#[Route('/cleaner')]
#[IsGranted('ROLE_CLEANER')]
class CleanerController extends AbstractController
{
    #[Route('', name: 'app_cleaner')]
    public function index(CleaningRequestRepository $repo): Response
    {
        $user = $this->getUser();
        $today = new \DateTime('today');
        $missions = $repo->findUpcomingForCleaner($user, $today);

        // Nombre de missions prévues aujourd'hui (toutes statuts confondus,
        // hors annulées si tu as ce statut — à ajuster si besoin)
        $todayMissionsCount = 0;
        foreach ($missions as $mission) {
            if ($mission->getScheduledDate()->format('Y-m-d') === $today->format('Y-m-d')) {
                $todayMissionsCount++;
            }
        }

        // Prochaine mission = la première de la liste triée par date/heure,
        // en excluant celles déjà terminées
        $nextMission = null;
        foreach ($missions as $mission) {
            if ($mission->getStatus() !== 'COMPLETED') {
                $nextMission = $mission;
                break;
            }
        }

        return $this->render('cleaner/index.html.twig', [
            'missions' => $missions,
            'today' => $today,
            'todayMissionsCount' => $todayMissionsCount,
            'nextMission' => $nextMission,
        ]);
    }

    #[Route('/{id}/complete', name: 'app_cleaner_complete', methods: ['POST'])]
    public function complete(CleaningRequest $mission, Request $request, EntityManagerInterface $em, NotificationService $notifications, ActivityLogService $journal): Response
    {
        // Un agent n'agit que sur les missions qui lui sont assignées.
        $this->denyAccessUnlessGranted(MissionVoter::COMPLETE, $mission);

        if (!$this->isCsrfTokenValid('cleaner_complete'.$mission->getId(), (string) $request->request->get('_token'))) {
            $this->addFlash('error', 'Jeton de sécurité invalide, veuillez réessayer.');

            return $this->redirectToRoute('app_cleaner');
        }

        if ($mission->getStatus() !== CleaningRequest::STATUS_VALIDATED) {
            $this->addFlash('error', 'Cette mission ne peut pas être terminée (elle n\'est pas validée ou est déjà close).');

            return $this->redirectToRoute('app_cleaner');
        }

        // Décision 11 : la mission attend la validation de l'administrateur.
        $mission->setStatus(CleaningRequest::STATUS_AWAITING_VALIDATION);
        $em->flush();

        $agent = $this->getUser();
        $label = sprintf('%s — %s', $mission->getProperty()->getName(), $mission->getScheduledDate()->format('d/m/Y'));
        $notifications->notifyAdmins(
            Notification::TYPE_MISSION_AWAITING_VALIDATION,
            sprintf('%s %s a terminé la mission %s : à valider.', $agent->getFirstname(), $agent->getLastname(), $label),
            '/admin/requests?status='.CleaningRequest::STATUS_AWAITING_VALIDATION,
        );
        $journal->log('Mission terminée par l\'agent (à valider)', $label);
        $this->addFlash('success', 'Mission envoyée pour validation à l\'administrateur.');

        return $this->redirectToRoute('app_cleaner');
    }

    #[Route('/history', name: 'app_cleaner_history')]
    public function history(CleaningRequestRepository $repo): Response
    {
        $missions = $repo->findCompletedForCleaner($this->getUser());

        return $this->render('cleaner/history.html.twig', [
    'missions' => $missions,
    'today' => new \DateTime('today'),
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
    public function profile(): Response
    {
        return $this->render('cleaner/profile.html.twig', [
            'user' => $this->getUser(),
           
    'today' => new \DateTime('today'),
        ]);
    }
}