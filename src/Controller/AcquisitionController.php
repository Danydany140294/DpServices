<?php

namespace App\Controller;

use App\Repository\LeadRepository;
use App\Service\AppMode;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/acquisition')]
#[IsGranted('ROLE_ADMIN')]
class AcquisitionController extends AbstractController
{
    #[Route('', name: 'app_acquisition')]
    public function index(): Response
    {
        return $this->render('acquisition/index.html.twig');
    }

    /**
     * SUITE B1 : « À faire aujourd'hui », en JSON pour le futur écran d'accueil de l'acquisition (le front reste
     * en maquettes tant que le gérant n'a pas choisi). Une ligne : type, prospect, raison et UNE action.
     */
    #[Route('/a-faire.json', name: 'app_acquisition_a_faire', methods: ['GET'])]
    public function aFaire(\App\Service\Acquisition\AFaireAujourdhui $aFaire): JsonResponse
    {
        return $this->json(array_map(fn (array $l): array => [
            'type' => $l['type'],
            'prospect' => ['id' => $l['lead']->getId(), 'nom' => $l['lead']->getCompanyName(), 'telephone' => $l['lead']->getPhone()],
            'devis' => $l['devis']?->getId(),
            'raison' => $l['raison'],
            'action' => ['libelle' => $l['action']['libelle'], 'url' => $this->generateUrl($l['action']['route'], $l['action']['params'])],
        ], $aFaire->lignes()));
    }

    /** SUITE B10 : chiffres utiles sur une période (?du=AAAA-MM-JJ&au=AAAA-MM-JJ, 30 derniers jours par défaut). */
    #[Route('/chiffres.json', name: 'app_acquisition_chiffres', methods: ['GET'])]
    public function chiffres(\Symfony\Component\HttpFoundation\Request $request, \App\Service\Acquisition\ChiffresAcquisition $chiffres): JsonResponse
    {
        $date = static function (?string $v): ?\DateTimeImmutable {
            $d = null !== $v ? \DateTimeImmutable::createFromFormat('!Y-m-d', $v) : false;

            return false === $d ? null : $d;
        };
        $du = $date($request->query->get('du'));
        $au = $date($request->query->get('au'));
        if (null !== $du && null !== $au && $du > $au) {
            return $this->json(['erreur' => 'La date de début doit précéder la date de fin.'], 400);
        }

        return $this->json($chiffres->calculer($du, $au));
    }

    #[Route('/dashboard', name: 'app_acquisition_dashboard')]
    public function dashboard(LeadRepository $leadRepo, EntityManagerInterface $em, AppMode $appMode): Response
    {
        $allLeads = $leadRepo->findAll();

        // Portfolio / démo : tant qu'aucun lead réel n'a été créé (par vous ou par un
        // visiteur qui teste le module), on affiche un jeu de données fictives plutôt
        // qu'un dashboard vide à 0 partout. Dès qu'un vrai lead existe, les vraies
        // statistiques reprennent la main automatiquement.
        // Décision 1 : statistiques fictives UNIQUEMENT sur l'installation de démonstration.
        $isDemoData = $appMode->isDemo() && 0 === count($allLeads);

        if ($isDemoData) {
            return $this->render('acquisition/dashboard_acquisition.html.twig', $this->getDemoStats());
        }

        $total = count($allLeads);
        $clients = count(array_filter($allLeads, fn ($l) => 'CLIENT' === $l->getStatus()));
        $qualified = count(array_filter($allLeads, fn ($l) => $l->getScore() >= 50));
        $lost = count(array_filter($allLeads, fn ($l) => 'LOST' === $l->getStatus()));

        $conversionRate = $total > 0 ? round(($clients / $total) * 100, 1) : 0;

        // J67 — CA potentiel : leads qualifiés (score >= 50, pas encore clients) × tarif moyen estimé (45€/prestation)
        $avgTarif = 45;
        $potentialLeads = count(array_filter($allLeads, fn ($l) => $l->getScore() >= 50 && 'CLIENT' !== $l->getStatus() && 'LOST' !== $l->getStatus()));
        $potentialRevenue = $potentialLeads * $avgTarif;

        $byCategory = [];
        foreach ($allLeads as $lead) {
            $catName = $lead->getCategory()?->getName() ?? 'Sans catégorie';
            $byCategory[$catName] = ($byCategory[$catName] ?? 0) + 1;
        }

        $byStatus = [];
        foreach ($allLeads as $lead) {
            $byStatus[$lead->getStatus()] = ($byStatus[$lead->getStatus()] ?? 0) + 1;
        }

        // J65 — Stats campagnes
        $activityRepo = $em->getRepository(\App\Entity\LeadActivity::class);
        $allActivities = $activityRepo->findAll();

        $emailsSent = count(array_filter($allActivities, fn ($a) => 'EMAIL' === $a->getType()));
        $smsSent = count(array_filter($allActivities, fn ($a) => 'SMS' === $a->getType()));

        $positiveResponses = count(array_filter($allActivities, fn ($a) => 'POSITIVE' === $a->getResult()));
        $totalContacted = count(array_filter($allActivities, fn ($a) => in_array($a->getType(), ['EMAIL', 'SMS', 'CALL'])));
        $responseRate = $totalContacted > 0 ? round(($positiveResponses / $totalContacted) * 100, 1) : 0;

        return $this->render('acquisition/dashboard_acquisition.html.twig', [
            'isDemoData' => false,
            'total' => $total,
            'clients' => $clients,
            'qualified' => $qualified,
            'lost' => $lost,
            'conversionRate' => $conversionRate,
            'potentialLeads' => $potentialLeads,
            'potentialRevenue' => $potentialRevenue,
            'byCategory' => $byCategory,
            'byStatus' => $byStatus,
            'emailsSent' => $emailsSent,
            'smsSent' => $smsSent,
            'responseRate' => $responseRate,
        ]);
    }

    /**
     * Jeu de données fictives, cohérent entre lui (les totaux par statut/catégorie
     * s'additionnent bien au total général), utilisé uniquement quand la base ne
     * contient aucun lead — typiquement sur l'environnement de démo du portfolio.
     */
    private function getDemoStats(): array
    {
        $total = 50;
        $clients = 9;
        $qualified = 21;
        $lost = 2;
        $potentialLeads = 14;
        $avgTarif = 45;

        return [
            'isDemoData' => true,
            'total' => $total,
            'clients' => $clients,
            'qualified' => $qualified,
            'lost' => $lost,
            'conversionRate' => round(($clients / $total) * 100, 1),
            'potentialLeads' => $potentialLeads,
            'potentialRevenue' => $potentialLeads * $avgTarif,
            'byStatus' => [
                'NEW' => 12,
                'CONTACTED' => 14,
                'DISCUSSION' => 8,
                'QUOTE_SENT' => 5,
                'CLIENT' => $clients,
                'LOST' => $lost,
                'TO_FOLLOW_UP' => 0,
            ],
            'byCategory' => [
                'Conciergerie Airbnb' => 22,
                'Ménage' => 15,
                'Jardinage' => 8,
                'Sans catégorie' => 5,
            ],
            'emailsSent' => 186,
            'smsSent' => 64,
            'responseRate' => 27.5,
        ];
    }
}
