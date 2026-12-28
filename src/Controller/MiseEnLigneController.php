<?php

namespace App\Controller;

use App\Service\Site\EtatMiseEnLigne;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** SUITE E : ce qui est prêt et ce qui manque sur le vrai site « en attente ». Q7 b « Ce qui manque d'abord » (28/12/2026). */
#[IsGranted('ROLE_ADMIN')]
final class MiseEnLigneController extends AbstractController
{
    /** Q7 : réservé à l'administrateur ; aucune valeur secrète n'est affichée, seulement « renseignée » ou « absente ». */
    #[Route('/admin/mise-en-ligne', name: 'app_admin_mise_en_ligne_page', methods: ['GET'])]
    public function page(EtatMiseEnLigne $etat): Response
    {
        $reponse = $this->render('admin/mise_en_ligne.html.twig', ['etat' => $etat->etat()]);
        $reponse->headers->set('Cache-Control', 'no-store');

        return $reponse;
    }

    #[Route('/admin/mise-en-ligne.json', name: 'app_admin_mise_en_ligne', methods: ['GET'])]
    public function etat(EtatMiseEnLigne $etat): JsonResponse
    {
        $reponse = $this->json($etat->etat());
        $reponse->headers->set('Cache-Control', 'no-store');

        return $reponse;
    }
}
