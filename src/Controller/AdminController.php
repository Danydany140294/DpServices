<?php

namespace App\Controller;

use App\Entity\CleaningRequest;
use App\Entity\User;
use App\Repository\ActivityLogRepository;
use App\Repository\CleaningRequestRepository;
use App\Repository\IncidentRepository;
use App\Repository\NotificationRepository;
use App\Repository\PropertyRepository;
use App\Service\Admin\AdminToday;
use App\Service\Admin\AgentProposal;
use App\Service\Google\DefaultServiceResolver;
use App\Service\Monitoring\ScheduledTaskMonitor;
use App\Service\Time\LocalTime;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * LOT 6, choix 6.1 C : tout le tableau de bord tient sur un écran d'ordinateur.
 * « Aujourd'hui » (6.2 B), « À valider » avec l'agent proposé (6.3 B), « À traiter », et des accès courts
 * vers ce qui n'est plus affiché en entier (messages, historique, statuts, semaine dans le calendrier).
 * Chaque bloc est limité en base : le nombre de requêtes ne grandit pas avec le nombre de missions.
 */
#[Route('/admin')]
#[IsGranted('ROLE_ADMIN')]
class AdminController extends AbstractController
{
    public const NB_A_VALIDER = 4;

    #[Route('', name: 'app_admin')]
    public function index(
        CleaningRequestRepository $requestRepo,
        PropertyRepository $propertyRepo,
        ActivityLogRepository $logRepo,
        ScheduledTaskMonitor $taskMonitor,
        IncidentRepository $incidentRepo,
        NotificationRepository $notificationRepo,
        DefaultServiceResolver $defaultService,
        AdminToday $todayBuilder,
        AgentProposal $proposals,
        LocalTime $time,
    ): Response {
        $admin = $this->getUser();
        if (!$admin instanceof User) {
            throw $this->createAccessDeniedException();
        }
        $today = new \DateTime('today');

        $parStatut = [];
        foreach ([CleaningRequest::STATUS_PENDING, CleaningRequest::STATUS_PENDING_MODIFICATION, CleaningRequest::STATUS_VALIDATED, CleaningRequest::STATUS_AWAITING_VALIDATION, CleaningRequest::STATUS_COMPLETED, CleaningRequest::STATUS_CANCELLED] as $s) {
            $parStatut[$s] = $requestRepo->count(['status' => $s]);
        }

        // Demandes à valider : les plus proches en premier.
        $demandes = $requestRepo->createQueryBuilder('r')
            ->addSelect('p', 's')
            ->join('r.property', 'p')
            ->leftJoin('r.service', 's')
            ->andWhere('r.status = :st')->setParameter('st', CleaningRequest::STATUS_PENDING)
            ->orderBy('r.scheduledDate', 'ASC')->addOrderBy('r.scheduledTime', 'ASC')->addOrderBy('r.id', 'ASC')
            ->setMaxResults(self::NB_A_VALIDER)
            ->getQuery()->getResult();

        $fins = $requestRepo->createQueryBuilder('r')
            ->addSelect('p')
            ->join('r.property', 'p')
            ->andWhere('r.status = :st')->setParameter('st', CleaningRequest::STATUS_AWAITING_VALIDATION)
            ->orderBy('r.scheduledDate', 'ASC')
            ->setMaxResults(3)
            ->getQuery()->getResult();

        $jour = $todayBuilder->build($admin);
        $zoneAdmin = $time->zoneForUser($admin);

        return $this->render('admin/index.html.twig', [
            'defaultServiceMissing' => null === $defaultService->resolve(),
            'messagesRecents' => $notificationRepo->findRecentFor($admin, 3),
            'logsRecents' => $logRepo->findBy([], ['createdAt' => 'DESC'], 3),
            'parStatut' => $parStatut,
            'pendingRequests' => $parStatut[CleaningRequest::STATUS_PENDING],
            'demandesAValider' => $demandes,
            'propositions' => $proposals->pourPlusieurs($demandes),
            'regleProposition' => AgentProposal::REGLE,
            'finsAValider' => $fins,
            'nbFinsAValider' => $parStatut[CleaningRequest::STATUS_AWAITING_VALIDATION],
            'aujourdhui' => $jour,
            'dateDuJour' => $time->today($zoneAdmin),
            'missionsOubliees' => $requestRepo->countOverdue($today),
            'demandesPassees' => $requestRepo->countPastPending($today),
            'missionsProprietaireInactif' => $requestRepo->countUpcomingForInactiveOwners($today),
            'missionsSansAgent' => $requestRepo->countUpcomingWithoutAgent($today),
            'tachesEnEchec' => $taskMonitor->countFailing(),
            'problemesOuverts' => $incidentRepo->countUnresolved(),
            'logementsSansAdresse' => $propertyRepo->countWithoutAddress(),
        ]);
    }
}
