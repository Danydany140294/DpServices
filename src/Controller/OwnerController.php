<?php

namespace App\Controller;

use App\Repository\CleaningRequestRepository;
use App\Repository\PropertyRepository;
use App\Service\Time\LocalTime;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/owner')]
#[IsGranted('ROLE_OWNER')]
class OwnerController extends AbstractController
{
    use MissionListTrait;

    #[Route('', name: 'app_owner')]
    public function index(PropertyRepository $propertyRepo, CleaningRequestRepository $requestRepo, LocalTime $time): Response
    {
        $user = $this->getUser();
        $properties = $propertyRepo->findBy(['owner' => $user]);

        foreach ($properties as $property) {
            $this->denyAccessUnlessGranted('view', $property);
        }

        $requests = $requestRepo->findBy(['property' => $properties], ['scheduledDate' => 'ASC']);

        $pendingCount = count(array_filter($requests, fn ($r) => 'PENDING' === $r->getStatus()));

        // Lot 2 : « à venir » se juge à la date du jour du logement (fuseau de son secteur).
        $upcoming = array_filter($requests, function ($r) use ($time) {
            return 'CANCELLED' !== $r->getStatus()
                && 'COMPLETED' !== $r->getStatus()
                && null !== $r->getScheduledDate()
                && $r->getScheduledDate()->format('Y-m-d') >= $time->todayString($time->zoneForMission($r));
        });
        $upcomingCount = count($upcoming);

        usort($upcoming, fn ($a, $b) => $a->getScheduledDate() <=> $b->getScheduledDate()
            ?: $a->getScheduledTime() <=> $b->getScheduledTime());
        $nextRequest = $upcoming[0] ?? null;

        return $this->render('owner/index.html.twig', [
            'properties' => $properties,
            'requests' => $requests,
            'pendingCount' => $pendingCount,
            'upcomingCount' => $upcomingCount,
            'nextRequest' => $nextRequest,
        ]);
    }

    #[Route('/calendar', name: 'app_owner_calendar')]
    public function ownerCalendar(): Response
    {
        // LOT 4 : un seul calendrier pour les trois rôles (le serveur ne montre que les logements du propriétaire).
        return $this->redirectToRoute('app_calendar');
    }

    #[Route('/properties', name: 'app_owner_properties')]
    public function myProperties(PropertyRepository $propertyRepo): Response
    {
        $user = $this->getUser();
        $properties = $propertyRepo->findBy(['owner' => $user]);

        foreach ($properties as $property) {
            $this->denyAccessUnlessGranted('view', $property);
        }

        return $this->render('owner/properties.html.twig', [
            'properties' => $properties,
        ]);
    }

    #[Route('/requests', name: 'app_owner_requests')]
    public function myRequests(Request $request, \App\Repository\MissionListQuery $lists, \Knp\Component\Pager\PaginatorInterface $paginator): Response
    {
        $user = $this->getUser();
        if (!$user instanceof \App\Entity\User) {
            throw $this->createAccessDeniedException();
        }

        // Session 3, point 12 : seulement ses logements, même ordre que la liste de l'admin.
        return $this->render('owner/requests.html.twig', $this->missionList($request, $lists, $paginator, [], $user));
    }
}
