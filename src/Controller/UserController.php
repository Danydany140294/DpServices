<?php

namespace App\Controller;

use App\Entity\User;
use App\Form\UserType;
use App\Repository\UserRepository;
use App\Service\ActivityLogService;
use App\Service\EmailService;
use App\Service\UserDeactivationService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/admin/users')]
#[IsGranted('ROLE_ADMIN')]
class UserController extends AbstractController
{
    #[Route('', name: 'app_users')]
    public function index(UserRepository $userRepository): Response
    {
        return $this->render('user/index.html.twig', [
            'owners' => $userRepository->findByRole('ROLE_OWNER'),
            'cleaners' => $userRepository->findByRole('ROLE_CLEANER'),
        ]);
    }

    #[Route('/new', name: 'app_user_new')]
    public function new(Request $request, EntityManagerInterface $em, UserPasswordHasherInterface $hasher, ActivityLogService $activityLogger, EmailService $emailSvc): Response
    {
        $user = new User();
        $form = $this->createForm(UserType::class, $user, ['is_new' => true]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $plainPassword = $form->get('plainPassword')->getData();
            $user->setPassword($hasher->hashPassword($user, $plainPassword));
            $em->persist($user);
            $em->flush();
            $activityLogger->log('Utilisateur créé', $user->getFirstname() . ' ' . $user->getLastname() . ' (' . $user->getEmail() . ')');

            try {
                $emailSvc->sendWelcome($user->getEmail(), $user->getFirstname(), $plainPassword);
                $this->addFlash('success', 'Utilisateur créé avec succès. Un email de bienvenue a été envoyé.');
            } catch (\Throwable $e) {
                $this->addFlash('success', 'Utilisateur créé avec succès.');
            }

            return $this->redirectToRoute('app_users');
        }

        return $this->render('user/new.html.twig', ['form' => $form->createView()]);
    }

    #[Route('/{id}/edit', name: 'app_user_edit')]
    public function edit(User $user, Request $request, EntityManagerInterface $em, UserPasswordHasherInterface $hasher, ActivityLogService $activityLogger): Response
    {
        $form = $this->createForm(UserType::class, $user, ['is_new' => false]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            if ($form->get('plainPassword')->getData()) {
                $user->setPassword($hasher->hashPassword($user, $form->get('plainPassword')->getData()));
            }
            $em->flush();
            $activityLogger->log('Utilisateur modifié', $user->getFirstname() . ' ' . $user->getLastname());
            $this->addFlash('success', 'Utilisateur modifié avec succès.');
            return $this->redirectToRoute('app_users');
        }

        return $this->render('user/edit.html.twig', ['form' => $form->createView(), 'user' => $user]);
    }

    #[Route('/{id}/toggle', name: 'app_user_toggle', methods: ['POST'])]
    public function toggle(User $user, Request $request, UserDeactivationService $deactivation): Response
    {
        if (!$this->isCsrfTokenValid('toggle'.$user->getId(), (string) $request->request->get('_token'))) {
            $this->addFlash('error', 'Jeton de sécurité invalide.');

            return $this->redirectToRoute('app_users');
        }

        if ($user === $this->getUser()) {
            $this->addFlash('error', 'Vous ne pouvez pas désactiver votre propre compte.');

            return $this->redirectToRoute('app_users');
        }

        if ($user->isActive()) {
            $count = $deactivation->deactivate($user);
            $this->addFlash('success', sprintf('Compte désactivé. %d mission(s) à venir repassée(s) en « non assignée ».', $count));
        } else {
            $deactivation->activate($user);
            $this->addFlash('success', 'Compte réactivé.');
        }

        return $this->redirectToRoute('app_users');
    }

    #[Route('/{id}/delete', name: 'app_user_delete', methods: ['POST'])]
    public function delete(User $user, Request $request, EntityManagerInterface $em, ActivityLogService $activityLogger): Response
    {
        if ($this->isCsrfTokenValid('delete' . $user->getId(), $request->request->get('_token'))) {
            $name = $user->getFirstname() . ' ' . $user->getLastname();
            $em->remove($user);
            $em->flush();
            $activityLogger->log('Utilisateur supprimé', $name);
            $this->addFlash('success', 'Utilisateur supprimé.');
        }
        return $this->redirectToRoute('app_users');
    }
}