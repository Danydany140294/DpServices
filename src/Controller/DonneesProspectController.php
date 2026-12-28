<?php

namespace App\Controller;

use App\Entity\Lead;
use App\Service\Acquisition\DonneesProspects;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * SUITE B11 : RGPD des prospects. Export, effacement (avec opposition définitive au choix), et simulation de la
 * durée de conservation. L'application réelle de la conservation passe par la commande app:prospects:conservation.
 */
#[Route('/acquisition')]
#[IsGranted('ROLE_ADMIN')]
class DonneesProspectController extends AbstractController
{
    use CsrfGuardTrait;

    #[Route('/leads/{id}/donnees', name: 'app_lead_donnees_export', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function exporter(Lead $lead, DonneesProspects $donnees): JsonResponse
    {
        $r = $this->json($donnees->exporter($lead));
        $r->setEncodingOptions(JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $r->headers->set('Content-Disposition', 'attachment; filename="prospect-'.$lead->getId().'.json"');
        $r->headers->set('Cache-Control', 'no-store');

        return $r;
    }

    #[Route('/leads/{id}/effacer', name: 'app_lead_donnees_effacer', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function effacer(Lead $lead, Request $request, DonneesProspects $donnees): Response
    {
        $this->denyUnlessCsrf('lead_effacer'.$lead->getId(), $request);
        $resultat = $donnees->effacer($lead, $request->request->getBoolean('opposition'));
        $this->addFlash('success', 'supprimé' === $resultat
            ? 'Les données du prospect sont effacées.'
            : 'Le prospect avait des devis : ses coordonnées sont effacées, ses devis sont gardés sans nom.');

        return $this->redirectToRoute('app_leads');
    }

    /** Simulation : qui serait effacé avec la durée réglée (ou ?mois=N pour essayer une autre durée). Rien n'est effacé. */
    #[Route('/donnees/conservation.json', name: 'app_donnees_conservation', methods: ['GET'])]
    public function conservation(Request $request, DonneesProspects $donnees): JsonResponse
    {
        $essai = $request->query->getInt('mois');
        $mois = $essai > 0 ? max(6, min(120, $essai)) : $donnees->dureeConservationMois();

        return $this->json([
            'active' => null !== $donnees->dureeConservationMois(),
            'mois' => $mois,
            'seraient_effaces' => null === $mois ? [] : $donnees->simulerConservation($mois),
        ]);
    }
}
