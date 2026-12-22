<?php

namespace App\Controller;

use App\Entity\ActivityLog;
use App\Entity\Notification;
use App\Entity\User;
use App\Form\UserType;
use App\Repository\UserRepository;
use App\Service\ActivityLogService;
use App\Service\AccountActivationService;
use App\Service\UserDeactivationService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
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
    public function new(Request $request, EntityManagerInterface $em, ActivityLogService $activityLogger, AccountActivationService $activation): Response
    {
        $user = new User();
        $form = $this->createForm(UserType::class, $user, ['is_new' => true]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $activation->createToken($user);
            $em->persist($user);
            $em->flush();
            $activityLogger->log('Utilisateur créé', $user->getFirstname() . ' ' . $user->getLastname() . ' (' . $user->getEmail() . ')');

            try {
                $activation->sendActivationLink($user);
                $this->addFlash('success', 'Utilisateur créé. Un lien d\'activation valable 48 h lui a été envoyé.');
            } catch (\Throwable $e) {
                $this->addFlash('error', 'Utilisateur créé, mais l\'e-mail d\'activation n\'a pas pu partir. Utilisez « Renvoyer le lien ».');
            }

            return $this->redirectToRoute('app_users');
        }

        return $this->render('user/new.html.twig', ['form' => $form]);
    }

    #[Route('/{id}/edit', name: 'app_user_edit')]
    public function edit(User $user, Request $request, EntityManagerInterface $em, ActivityLogService $activityLogger): Response
    {
        // B18 : modifier un administrateur ne lui retire jamais son rôle.
        $isAdmin = in_array('ROLE_ADMIN', $user->getRoles(), true);
        $form = $this->createForm(UserType::class, $user, ['is_new' => false, 'edit_roles' => !$isAdmin]);
        $before = self::snapshot($user);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            if ($isAdmin && !in_array('ROLE_ADMIN', $user->getRoles(), true)) {
                $user->setRoles(array_values(array_unique([...$user->getRoles(), 'ROLE_ADMIN'])));
            }
            $em->flush();
            $activityLogger->log('Utilisateur modifié', $user->getFirstname() . ' ' . $user->getLastname(), 'Utilisateur n° '.$user->getId(), ActivityLogService::diff($before, self::snapshot($user), self::LABELS));
            $this->addFlash('success', 'Utilisateur modifié avec succès.');
            return $this->redirectToRoute('app_users');
        }

        return $this->render('user/edit.html.twig', ['form' => $form, 'user' => $user]);
    }

    #[Route('/{id}/toggle', name: 'app_user_toggle', methods: ['POST'])]
    public function toggle(User $user, Request $request, UserDeactivationService $deactivation, UserRepository $users): Response
    {
        if (!$this->isCsrfTokenValid('toggle'.$user->getId(), (string) $request->request->get('_token'))) {
            $this->addFlash('error', 'Jeton de sécurité invalide.');

            return $this->redirectToRoute('app_users');
        }

        if ($user === $this->getUser()) {
            $this->addFlash('error', 'Vous ne pouvez pas désactiver votre propre compte.');

            return $this->redirectToRoute('app_users');
        }
        if ($user->isActive() && $users->isLastActiveAdmin($user)) {
            $this->addFlash('error', 'Impossible : c\'est le dernier administrateur actif.');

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
    public function delete(User $user, Request $request, EntityManagerInterface $em, ActivityLogService $activityLogger, UserRepository $users): Response
    {
        if ($this->isCsrfTokenValid('delete' . $user->getId(), $request->request->get('_token'))) {
            if ($user === $this->getUser()) {
                $this->addFlash('error', 'Vous ne pouvez pas supprimer votre propre compte.');

                return $this->redirectToRoute('app_users');
            }
            if ($users->isLastActiveAdmin($user)) {
                $this->addFlash('error', 'Impossible : c\'est le dernier administrateur actif.');

                return $this->redirectToRoute('app_users');
            }
            $properties = (int) $em->createQuery('SELECT COUNT(p.id) FROM App\Entity\Property p WHERE p.owner = :u')->setParameter('u', $user)->getSingleScalarResult();
            $missions = (int) $em->createQuery('SELECT COUNT(r.id) FROM App\Entity\CleaningRequest r WHERE r.assignedCleaner = :u')->setParameter('u', $user)->getSingleScalarResult();
            if ($properties + $missions > 0) {
                $this->addFlash('error', sprintf('Suppression impossible : ce compte a %d logement(s) et %d mission(s) dans l\'historique. Pour lui couper l\'accès, désactivez-le.', $properties, $missions));

                return $this->redirectToRoute('app_users');
            }
            $name = $user->getFirstname() . ' ' . $user->getLastname();
            // Ses notifications partent avec lui ; le journal garde l'action sans l'auteur.
            foreach ($em->getRepository(Notification::class)->findBy(['recipient' => $user]) as $notification) {
                $em->remove($notification);
            }
            foreach ($em->getRepository(ActivityLog::class)->findBy(['author' => $user]) as $log) {
                $log->setAuthor(null);
            }
            $em->remove($user);
            $em->flush();
            $activityLogger->log('Utilisateur supprimé', $name);
            $this->addFlash('success', 'Utilisateur supprimé.');
        }
        return $this->redirectToRoute('app_users');
    }

    /**
     * Décision 7 : (re)envoi d'un lien d'activation ; l'ancien lien ne fonctionne plus.
     */
    #[Route('/{id}/send-activation', name: 'app_user_send_activation', methods: ['POST'])]
    public function sendActivation(User $user, Request $request, AccountActivationService $activation): Response
    {
        if (!$this->isCsrfTokenValid('send_activation'.$user->getId(), (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Jeton CSRF invalide.');
        }
        if (!$user->isActive()) {
            $this->addFlash('error', 'Ce compte est désactivé : réactivez-le avant d\'envoyer un lien.');

            return $this->redirectToRoute('app_users');
        }
        try {
            $activation->sendActivationLink($user);
            $this->addFlash('success', sprintf('Nouveau lien d\'activation envoyé à %s (valable 48 h).', $user->getEmail()));
        } catch (\Throwable) {
            $this->addFlash('error', 'L\'e-mail n\'a pas pu être envoyé.');
        }

        return $this->redirectToRoute('app_users');
    }

    private const LABELS = ['firstname' => 'Prénom', 'lastname' => 'Nom', 'email' => 'E-mail', 'phone' => 'Téléphone', 'roles' => 'Rôle', 'sector' => 'Secteur'];

    /** Partie 2 g : champs suivis (jamais le mot de passe ni les jetons). @return array<string, ?string> */
    private static function snapshot(User $user): array
    {
        $roles = array_values(array_diff($user->getRoles(), ['ROLE_USER']));
        sort($roles);

        return [
            'firstname' => $user->getFirstname(),
            'lastname' => $user->getLastname(),
            'email' => $user->getEmail(),
            'phone' => $user->getPhone(),
            'roles' => implode(', ', $roles),
            'sector' => $user->getSector(),
        ];
    }
}
