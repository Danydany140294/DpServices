<?php

namespace App\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/** LOT 9.3 c : guide pas à pas pour installer l'application sur iPhone et Android (page publique, sans donnée). */
class GuideController extends AbstractController
{
    #[Route('/installer', name: 'app_install_guide', methods: ['GET'])]
    public function install(): Response
    {
        return $this->render('guide/installer.html.twig');
    }
}
