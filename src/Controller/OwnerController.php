<?php

namespace App\Controller;

use App\Entity\CleaningRequest;
use App\Repository\MissionPhotoRepository;
use App\Repository\PropertyRepository;
use App\Security\MissionVoter;
use App\Service\Interface\Bandeau;
use App\Service\Mission\MissionPhotoPolicy;
use App\Service\Owner\OwnerHome;
use App\Service\Owner\OwnerReady;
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
    public function index(OwnerHome $home, OwnerReady $ready, Bandeau $bandeau): Response
    {
        $user = $this->getUser();
        if (!$user instanceof \App\Entity\User) {
            throw $this->createAccessDeniedException();
        }

        // LOT 5, choix 5.1 B : seulement les logements du propriétaire connecté (voir OwnerHome).
        $accueil = $home->build($user);
        $prets = $ready->prets($user);

        // A4 : l'information utile du bandeau. Ménage en cours, sinon le prochain, sinon « Votre logement est prêt ».
        $info = null;
        $logement = null;
        foreach ($accueil['diapos'] as $d) {
            $m = $d['m'];
            if (!$m instanceof CleaningRequest || CleaningRequest::STATUS_PENDING === $m->getStatus() || CleaningRequest::STATUS_PENDING_MODIFICATION === $m->getStatus()) {
                continue;
            }
            $enCours = null !== $m->getStartedAt() && CleaningRequest::STATUS_VALIDATED === $m->getStatus();
            $logement = $m->getProperty();
            $info = [
                'titre' => ($enCours ? 'Ménage en cours' : (CleaningRequest::STATUS_AWAITING_VALIDATION === $m->getStatus() ? 'Contrôle en cours' : 'Prochain ménage')).' · '.$logement?->getName(),
                'texte' => $enCours ? null : $d['quand']['texte'].($d['quand']['autre'] ? ' ('.$d['quand']['autre'].')' : ''),
                'icone' => $enCours ? 'balai' : 'calendrier',
                'lien' => $this->generateUrl('app_owner_mission', ['id' => $m->getId()]),
                'lien_texte' => 'Suivre ce ménage',
            ];
            break;
        }
        if (null === $info && [] !== $prets) {
            $info = ['titre' => \count($prets) > 1 ? 'Vos logements sont prêts' : 'Votre logement est prêt', 'texte' => null, 'icone' => 'maison-coche'];
        }
        if (null === $info && $accueil['aValider'] > 0) {
            $info = ['titre' => $accueil['aValider'].' demande'.($accueil['aValider'] > 1 ? 's' : '').' en attente de confirmation', 'texte' => null, 'icone' => 'sablier'];
        }

        return $this->render('owner/accueil.html.twig', [
            'accueil' => $accueil,
            'prets' => $prets,
            'bandeau' => $bandeau->pour($user, $logement, $info),
        ]);
    }

    /**
     * A3 : l'ouverture « Votre logement est prêt » a été montrée (bouton « Plus tard », ou dès l'affichage).
     * Seulement ses ménages terminés ; jeton CSRF obligatoire.
     */
    #[Route('/pret/vu', name: 'app_owner_ready_seen', methods: ['POST'])]
    public function readySeen(Request $request, OwnerReady $ready): Response
    {
        $user = $this->getUser();
        if (!$user instanceof \App\Entity\User || !$this->isCsrfTokenValid('pret_vu', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $ids = array_values(array_filter(array_map('intval', (array) $request->request->all('ids')), fn (int $id) => $id > 0));
        $ready->marquerMontre($user, \array_slice($ids, 0, 50));

        return $request->isXmlHttpRequest() ? new Response(null, 204) : $this->redirectToRoute('app_owner');
    }

    /** LOT 5 : suivi d'un ménage (5.2 B) et photos après la validation par l'admin (5.3 A). */
    #[Route('/missions/{id}', name: 'app_owner_mission', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function mission(CleaningRequest $m, OwnerHome $home, LocalTime $time, MissionPhotoRepository $photos, MissionPhotoPolicy $policy, OwnerReady $ready): Response
    {
        $user = $this->getUser();
        if (!$user instanceof \App\Entity\User || $m->getProperty()?->getOwner()?->getId() !== $user->getId()) {
            throw $this->createAccessDeniedException();
        }
        $this->denyAccessUnlessGranted(MissionVoter::VIEW, $m);
        // A3 : ouvrir le suivi d'un ménage prêt = photos vues (la carte dorée de l'accueil disparaît).
        if ($policy->canView($user, $m)) {
            $ready->marquerPhotosVues($user, $m);
        }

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
