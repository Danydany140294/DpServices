<?php

namespace App\Controller;

use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** LOT 9.4 b : masquer la carte « Bien démarrer », puis la retrouver depuis le profil. Chacun ne touche qu'à sa propre carte. */
#[IsGranted('ROLE_USER')]
class BienDemarrerController extends AbstractController
{
    #[Route('/bien-demarrer/masquer', name: 'app_guide_hide', methods: ['POST'])]
    public function hide(Request $request, EntityManagerInterface $em): Response
    {
        return $this->changer($request, $em, true);
    }

    #[Route('/bien-demarrer/afficher', name: 'app_guide_show', methods: ['POST'])]
    public function show(Request $request, EntityManagerInterface $em): Response
    {
        return $this->changer($request, $em, false);
    }

    private function changer(Request $request, EntityManagerInterface $em, bool $masque): Response
    {
        $user = $this->getUser();
        if (!$user instanceof User || !$this->isCsrfTokenValid('bien_demarrer', (string) $request->request->get('_token'))) {
            $this->addFlash('error', 'La page a expiré : réessayez.');

            return $this->redirectToRoute('app_dashboard');
        }
        $user->setGuideMasque($masque);
        $em->flush();
        if (!$masque) {
            $this->addFlash('success', 'La carte « Bien démarrer » est de retour sur votre accueil.');
        }

        return $this->redirectToRoute('app_dashboard');
    }
}
