<?php

namespace App\Controller;

use App\Entity\Lead;
use App\Service\Acquisition\Doublons;
use App\Service\Acquisition\FusionProspects;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * SUITE B4 : doublons d'un prospect et fusion manuelle avec aperçu. En JSON tant que l'écran n'est pas choisi ;
 * la fusion elle-même (POST, jeton CSRF) renvoie sur la fiche gardée.
 */
#[Route('/acquisition/leads/{id}', requirements: ['id' => '\d+'])]
#[IsGranted('ROLE_ADMIN')]
class LeadFusionController extends AbstractController
{
    use CsrfGuardTrait;

    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    #[Route('/doublons', name: 'app_lead_doublons', methods: ['GET'])]
    public function doublons(Lead $lead, Doublons $doublons): JsonResponse
    {
        return $this->json($doublons->pourLead($lead));
    }

    #[Route('/fusion/{autre}', name: 'app_lead_fusion_apercu', requirements: ['autre' => '\d+'], methods: ['GET'])]
    public function apercu(Lead $lead, int $autre, FusionProspects $fusion): JsonResponse
    {
        $autreLead = $this->autre($lead, $autre);

        return $this->json($fusion->apercu($lead, $autreLead) + [
            'csrf' => $this->container->get('security.csrf.token_manager')->getToken('lead_fusion'.$lead->getId().'-'.$autre)->getValue(),
        ]);
    }

    #[Route('/fusion/{autre}', name: 'app_lead_fusion', requirements: ['autre' => '\d+'], methods: ['POST'])]
    public function fusionner(Lead $lead, int $autre, Request $request, FusionProspects $fusion): Response
    {
        $this->denyUnlessCsrf('lead_fusion'.$lead->getId().'-'.$autre, $request);
        $autreLead = $this->autre($lead, $autre);
        $nom = $autreLead->getCompanyName();
        $fusion->fusionner($lead, $autreLead);
        $this->addFlash('success', sprintf('« %s » a été fusionné dans cette fiche : rien n’a été perdu.', $nom));

        return $this->redirectToRoute('app_lead_show', ['id' => $lead->getId()]);
    }

    private function autre(Lead $lead, int $autre): Lead
    {
        $autreLead = $this->em->find(Lead::class, $autre);
        if (!$autreLead instanceof Lead || $autreLead->getId() === $lead->getId()) {
            throw $this->createNotFoundException('Choisissez deux prospects différents.');
        }

        return $autreLead;
    }
}
