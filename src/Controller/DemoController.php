<?php

namespace App\Controller;

use App\Entity\User;
use App\Service\Demo\DemoSite;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Partie 4 : sur la démonstration seulement, entrer en un clic dans un des trois rôles, et robots.txt
 * qui interdit l'indexation. Sur le vrai site (DemoSite inactif), ces adresses n'existent pas (404).
 */
final class DemoController extends AbstractController
{
    use CsrfGuardTrait;

    public const ROLES = ['admin' => 'admin', 'proprietaire' => 'proprietaire1', 'agent' => 'menage1'];

    #[Route('/demo/entrer/{role}', name: 'app_demo_entrer', requirements: ['role' => 'admin|proprietaire|agent'], methods: ['POST'])]
    public function entrer(string $role, Request $request, DemoSite $demo, EntityManagerInterface $em, Security $security): Response
    {
        if (!$demo->actif()) {
            throw $this->createNotFoundException();
        }
        $this->denyUnlessCsrf('demo_entrer', $request);
        $user = $em->getRepository(User::class)->findOneBy(['email' => self::ROLES[$role].'@'.$demo->domaine()]);
        if (!$user instanceof User || !$user->isActive()) {
            $this->addFlash('error', 'Ce compte de démonstration est indisponible : la démo est peut-être en cours de remise à zéro. Réessayez dans une minute.');

            return $this->redirectToRoute('app_login');
        }
        $security->login($user, 'form_login', 'main');

        return $this->redirect('/dashboard');
    }

    #[Route('/robots.txt', name: 'app_robots', methods: ['GET'])]
    public function robots(DemoSite $demo): Response
    {
        if (!$demo->actif()) {
            throw $this->createNotFoundException();
        }

        return new Response("User-agent: *\nDisallow: /\n", 200, ['Content-Type' => 'text/plain; charset=UTF-8']);
    }
}
