<?php

namespace App\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/acquisition')]
#[IsGranted('ROLE_ADMIN')]
class AcquisitionController extends AbstractController
{
    /**
     * Q1 a « Le jour d'abord » (28/12/2026) : remplace l'ancien tableau de bord. « À faire aujourd'hui » en haut,
     * chaque ligne avec sa raison et UNE action ; 4 chiffres des 30 derniers jours et les accès rapides en dessous.
     */
    #[Route('', name: 'app_acquisition')]
    public function index(\App\Service\Acquisition\AFaireAujourdhui $aFaire, \App\Service\Acquisition\ChiffresAcquisition $chiffres, \Psr\Log\LoggerInterface $logger): Response
    {
        try {
            $lignes = $aFaire->lignes();
            $c = $chiffres->calculer(null, null);
            $erreur = false;
        } catch (\Throwable $e) {
            // État « erreur » : la page s'affiche quand même, avec un message clair (rien n'est perdu).
            $logger->error('Accueil de l’acquisition : liste non chargée', ['exception' => $e]);
            [$lignes, $c, $erreur] = [[], null, true];
        }

        return $this->render('acquisition/index.html.twig', ['lignes' => $lignes, 'chiffres' => $c, 'erreur' => $erreur]);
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

    /** Ancien tableau de bord, remplacé par l'accueil (Q1) : l'adresse mène à l'accueil. */
    #[Route('/dashboard', name: 'app_acquisition_dashboard')]
    public function dashboard(): Response
    {
        return $this->redirectToRoute('app_acquisition', [], Response::HTTP_MOVED_PERMANENTLY);
    }
}
