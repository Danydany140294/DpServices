<?php

namespace App\Controller;

use App\Entity\CleaningRequest;
use App\Repository\MissionPhotoRepository;
use App\Repository\PropertyRepository;
use App\Security\MissionVoter;
use App\Service\Mission\MissionPhotoPolicy;
use App\Service\Owner\OwnerHome;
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
    public function index(OwnerHome $home): Response
    {
        $user = $this->getUser();
        if (!$user instanceof \App\Entity\User) {
            throw $this->createAccessDeniedException();
        }

        // LOT 5, choix 5.1 B : seulement les logements du propriétaire connecté (voir OwnerHome).
        return $this->render('owner/accueil.html.twig', ['accueil' => $home->build($user)]);
    }

    /** LOT 5 : suivi d'un ménage (5.2 B) et photos après la validation par l'admin (5.3 A). */
    #[Route('/missions/{id}', name: 'app_owner_mission', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function mission(CleaningRequest $m, OwnerHome $home, LocalTime $time, MissionPhotoRepository $photos, MissionPhotoPolicy $policy): Response
    {
        $user = $this->getUser();
        if (!$user instanceof \App\Entity\User || $m->getProperty()?->getOwner()?->getId() !== $user->getId()) {
            throw $this->createAccessDeniedException();
        }
        $this->denyAccessUnlessGranted(MissionVoter::VIEW, $m);

        return $this->render('owner/mission.html.twig', [
            'm' => $m,
            'quand' => $home->quand($m, $time->zoneForUser($user)),
            'etapes' => $home->etapes($m, $user),
            // Les photos ne sont lues que si la règle LOT 3 le permet (mission terminée, validée par l'admin).
            'photos' => $policy->canView($user, $m) ? $photos->forMission($m) : [],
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
    public function myRequests(Request $request, \App\Repository\MissionListQuery $lists, \Knp\Component\Pager\PaginatorInterface $paginator, PropertyRepository $propertyRepo, LocalTime $time): Response
    {
        $user = $this->getUser();
        if (!$user instanceof \App\Entity\User) {
            throw $this->createAccessDeniedException();
        }

        // Session 3, point 12 : seulement ses logements, même ordre que la liste de l'admin.
        // LOT 5, choix 5.5 A : filtre par logement (un logement d'un autre propriétaire ne donne rien).
        $logements = $propertyRepo->findBy(['owner' => $user], ['name' => 'ASC']);
        $logement = $request->query->getInt('logement') ?: null;

        return $this->render('owner/requests.html.twig', $this->missionList($request, $lists, $paginator, array_filter(['logement' => $logement]), $user) + ['logements' => $logements, 'logement' => $logement, 'aujourdhui' => $time->today($time->zoneForUser($user))->format('Y-m-d')]);
    }
}
