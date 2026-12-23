<?php

namespace App\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\Routing\Attribute\Route;

class HomeController extends AbstractController
{
    #[Route('/', name: 'app_home')]
    public function index(): RedirectResponse
    {
        // Connecté : direction le tableau de bord du rôle ; sinon la connexion.
        return $this->redirectToRoute(null !== $this->getUser() ? 'app_dashboard' : 'app_login');
    }
}
