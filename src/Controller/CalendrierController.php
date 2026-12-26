<?php

namespace App\Controller;

use App\Entity\CleaningRequest;
use App\Entity\Sector;
use App\Repository\PropertyRepository;
use App\Repository\SectorRepository;
use App\Repository\UserRepository;
use App\Security\MissionVoter;
use App\Service\Calendar\CalendarBuilder;
use App\Service\GoogleSyncService;
use App\Service\Mission\MissionWorkflow;
use App\Service\Mission\OverlapDetector;
use App\Service\Time\LocalTime;
use App\Service\Time\MissionTime;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * LOT 4 : calendrier des trois rôles, rendu par le serveur.
 *
 * Droits : chaque rôle ne reçoit que ce qu'il a le droit de voir (CalendarBuilder filtre dans la
 * requête ; la fenêtre d'une mission passe par MissionVoter::VIEW). Le déplacement est réservé à
 * l'admin, permis seulement si MissionWorkflow l'autorise, et demande une confirmation.
 */
final class CalendrierController extends AbstractController
{
    use AppUserTrait;
    use CsrfGuardTrait;

    public function __construct(
        private readonly CalendarBuilder $builder,
        private readonly LocalTime $localTime,
        private readonly MissionWorkflow $workflow,
        private readonly EntityManagerInterface $em,
    ) {
    }

    #[Route('/calendar', name: 'app_calendar', methods: ['GET'])]
    #[IsGranted('ROLE_USER')]
    public function index(Request $request, UserRepository $users, PropertyRepository $properties, SectorRepository $sectors): Response
    {
        $moi = $this->appUser();
        $role = $this->role();
        $admin = 'admin' === $role;
        $filtres = $admin ? array_filter([
            'agent' => $request->query->getInt('agent') ?: null,
            'proprio' => $request->query->getInt('proprio') ?: null,
            'logement' => $request->query->getInt('logement') ?: null,
            'statut' => mb_substr($request->query->getString('statut'), 0, 40) ?: null,
            'secteur' => mb_substr($request->query->getString('secteur'), 0, 80) ?: null,
        ]) : [];
        $vue = 'semaine' === $request->query->getString('vue') ? 'semaine' : 'mois';
        $cal = $this->builder->build($moi, $admin, $request->query->getString('date') ?: null, $filtres);

        // Paramètres gardés dans tous les liens de la page (vue, filtres, mode « Déplacer »).
        $lien = array_filter(['vue' => 'semaine' === $vue ? 'semaine' : null] + $filtres);

        $deplacement = null;
        if ($admin && ($idDep = $request->query->getInt('deplacer')) > 0) {
            $m = $this->em->getRepository(CleaningRequest::class)->find($idDep);
            if ($m instanceof CleaningRequest && $this->isGranted(MissionVoter::VIEW, $m) && $this->workflow->can(MissionWorkflow::RESCHEDULE, $m, $moi)) {
                $deplacement = $this->descriptionDeplacement($m);
                $lien['deplacer'] = $m->getId();
            } else {
                $this->addFlash('error', 'Cette mission ne peut pas être déplacée (terminée, à valider ou annulée).');
            }
        }

        $fenetre = null;
        if (($idFen = $request->query->getInt('mission')) > 0) {
            $m = $this->em->getRepository(CleaningRequest::class)->find($idFen);
            if ($m instanceof CleaningRequest && $this->isGranted(MissionVoter::VIEW, $m)) {
                $fenetre = $this->donneesFenetre($m);
            }
        }

        return $this->render('calendrier/page.html.twig', [
            'cal' => $cal,
            'role' => $role,
            'vue' => $vue,
            'lien' => $lien,
            'filtres' => $filtres + ['agent' => null, 'proprio' => null, 'logement' => null, 'statut' => null, 'secteur' => null],
            'filtresActifs' => count($filtres),
            'agents' => $admin ? $users->findByRole('ROLE_CLEANER') : [],
            'proprios' => $admin ? $users->findByRole('ROLE_OWNER') : [],
            'logements' => $admin ? $properties->findBy([], ['name' => 'ASC']) : [],
            'statuts' => $admin ? array_diff_key(CleaningRequest::STATUS_LABELS, [CleaningRequest::STATUS_CANCELLED => true, CleaningRequest::STATUS_PENDING_MODIFICATION => true]) : [],
            'secteurs' => $admin ? $this->secteurs($sectors, $properties) : [],
            'seuil' => CalendarBuilder::SEUIL_CHARGE,
            'deplacement' => $deplacement,
            'fenetre' => $fenetre,
        ]);
    }

    /** Fenêtre d'une mission (chargée par le calendrier sans recharger la page). */
    #[Route('/calendrier/fenetre/{id}', name: 'app_calendrier_fenetre', requirements: ['id' => '\d+'], methods: ['GET'])]
    #[IsGranted('ROLE_USER')]
    public function fenetre(CleaningRequest $mission, Request $request): Response
    {
        $this->denyAccessUnlessGranted(MissionVoter::VIEW, $mission);
        $date = (string) $request->query->get('date', $mission->getScheduledDate()?->format('Y-m-d'));
        $lien = array_filter(['vue' => 'semaine' === $request->query->getString('vue') ? 'semaine' : null]);

        $response = $this->render('calendrier/_fenetre.html.twig', $this->donneesFenetre($mission) + ['role' => $this->role(), 'date' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) ? $date : '', 'lien' => $lien]);
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    /**
     * Déplacer une mission (admin) : 1re étape « Vérifier » (résumé, rien ne change), 2e étape
     * « Confirmer » (changement enregistré, agent et propriétaire prévenus, Google mis à jour).
     * Le jour et l'heure sont ceux du logement.
     */
    #[Route('/calendrier/deplacer/{id}', name: 'app_calendrier_deplacer', requirements: ['id' => '\d+'], methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function deplacer(CleaningRequest $mission, Request $request, OverlapDetector $overlaps): Response
    {
        $this->denyUnlessCsrf('calendrier_deplacer'.$mission->getId(), $request);
        $workflow = $this->workflow;
        $retour = fn (string $date) => $this->redirectToRoute('app_calendar', ['date' => $date]);
        $ancienne = $mission->getScheduledDate()?->format('Y-m-d') ?? '';

        if (!$workflow->can(MissionWorkflow::RESCHEDULE, $mission, $this->appUser())) {
            $this->addFlash('error', 'Une mission terminée, à valider ou annulée ne peut pas être déplacée.');

            return $retour($ancienne);
        }

        $date = $request->request->getString('date');
        $heure = $request->request->getString('heure');
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d H:i', $date.' '.$heure, $this->localTime->zoneForMission($mission));
        if (false === $d || $d->format('Y-m-d H:i') !== $date.' '.$heure) {
            $this->addFlash('error', 'Jour ou heure invalide : choisissez-les de nouveau.');

            return $this->redirectToRoute('app_calendar', ['date' => $ancienne, 'deplacer' => $mission->getId()]);
        }
        if ($d->format('Y-m-d H:i') === $mission->getScheduledAt($this->localTime->zoneForMission($mission))?->format('Y-m-d H:i')) {
            $this->addFlash('info', 'Même jour et même heure : rien à changer.');

            return $retour($ancienne);
        }

        if ('1' !== $request->request->getString('confirme')) {
            // Étape 1 : résumé. Un essai (copie jamais enregistrée) dit si l'agent a déjà une mission sur ce créneau.
            $essai = clone $mission;
            $essai->setScheduledDate(new \DateTime($d->format('Y-m-d')));
            $essai->setScheduledTime(new \DateTime($d->format('H:i:s')));
            $conflits = $overlaps->overlapsFor($essai);
            $alerte = [] === $conflits ? null : sprintf('%s a déjà %s sur ce créneau : %s.',
                $mission->getAssignedCleaner()?->getFirstname() ?: 'L\'agent',
                count($conflits) > 1 ? count($conflits).' missions' : 'une mission',
                implode(', ', array_map(fn (CleaningRequest $o) => sprintf('%s à %s', $o->getProperty()?->getName(), $o->getScheduledTime()?->format('H:i')), $conflits)));

            return $this->render('calendrier/confirmer_deplacement.html.twig', [
                'm' => $mission,
                'avant' => $this->descriptionDeplacement($mission),
                'apres' => ['quand' => $this->builder->dateLongue($d), 'heure' => $d->format('H:i'), 'date' => $d->format('Y-m-d'), 'autre' => MissionTime::pourLecteur($d, $this->localTime->zoneForUser($this->appUser()))['autre']],
                'alerte' => $alerte,
            ]);
        }

        $before = $workflow->snapshot($mission);
        $mission->setScheduledDate(new \DateTime($d->format('Y-m-d')));
        $mission->setScheduledTime(new \DateTime($d->format('H:i:s')));
        $workflow->rescheduled($mission, $this->appUser(), $before);

        $this->addFlash('success', sprintf('Mission déplacée au %s à %s. L\'agent et le propriétaire sont prévenus.', $this->builder->dateLongue($d), $d->format('H:i')));
        if (null !== ($alerte = $overlaps->warningFor($mission))) {
            $this->addFlash('warning', $alerte);
        }
        if (GoogleSyncService::SYNC_OK !== $mission->getSyncStatus()) {
            $this->addFlash('warning', 'Google Agenda n\'a pas pu être mis à jour : nouvel essai automatique.');
        }

        return $this->redirectToRoute('app_calendar', ['date' => $d->format('Y-m-d'), 'mission' => $mission->getId()]);
    }

    /**
     * Secteurs proposés dans le filtre : ceux des Paramètres et ceux déjà écrits sur les logements.
     *
     * @return array<string, string> valeur normalisée => libellé
     */
    private function secteurs(SectorRepository $sectors, PropertyRepository $properties): array
    {
        $liste = [];
        foreach ($sectors->findAllOrdered() as $s) {
            $liste[Sector::normalize($s->getName())] = $s->getName();
        }
        foreach ($properties->createQueryBuilder('p')->select('DISTINCT p.sector')->where('p.sector IS NOT NULL')->getQuery()->getSingleColumnResult() as $v) {
            $liste[Sector::normalize((string) $v)] ??= ucfirst((string) $v);
        }
        unset($liste['']);
        asort($liste);

        return $liste;
    }

    private function role(): string
    {
        return match (true) {
            $this->isGranted('ROLE_ADMIN') => 'admin',
            $this->isGranted('ROLE_CLEANER') => 'agent',
            default => 'proprio',
        };
    }

    /** @return array<string, mixed> */
    private function donneesFenetre(CleaningRequest $m): array
    {
        $zone = $this->localTime->zoneForMission($m);
        $debut = $m->getScheduledAt($zone) ?? $this->localTime->now($zone);
        $duree = max(30, (int) ($m->getService()?->getDuration() ?: CalendarBuilder::DUREE_DEFAUT));
        $h = MissionTime::pourLecteur($debut, $this->localTime->zoneForUser($this->appUser()));

        return [
            'm' => $m,
            'i' => ['heure' => $h['heure'], 'autre' => $h['autre'], 'heureFin' => $debut->modify('+'.$duree.' minutes')->format('H:i')],
            'quand' => $this->builder->dateLongue($debut),
        ];
    }

    /** @return array<string, mixed> */
    private function descriptionDeplacement(CleaningRequest $m): array
    {
        $zone = $this->localTime->zoneForMission($m);
        $d = $m->getScheduledAt($zone) ?? $this->localTime->now($zone);

        return ['m' => $m, 'quand' => $this->builder->dateLongue($d), 'heure' => $d->format('H:i'), 'date' => $d->format('Y-m-d'), 'zone' => LocalTime::zoneLabel($zone)];
    }
}
