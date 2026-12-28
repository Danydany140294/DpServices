<?php

namespace App\Controller;

use App\Service\Site\EtatMiseEnLigne;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** SUITE E : ce qui est prêt et ce qui manque sur le vrai site « en attente » (JSON, pour l'écran à venir). */
#[IsGranted('ROLE_ADMIN')]
final class MiseEnLigneController extends AbstractController
{
    #[Route('/admin/mise-en-ligne.json', name: 'app_admin_mise_en_ligne', methods: ['GET'])]
    public function etat(EtatMiseEnLigne $etat): JsonResponse
    {
        $reponse = $this->json($etat->etat());
        $reponse->headers->set('Cache-Control', 'no-store');

        return $reponse;
    }
}
