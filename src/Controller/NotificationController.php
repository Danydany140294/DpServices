<?php

namespace App\Controller;

use App\Entity\Notification;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

class NotificationController extends AbstractController
{
    use CsrfGuardTrait;

    #[Route('/notifications/{id}/read', name: 'app_notification_read', methods: ['POST'])]
    public function read(Notification $notification, Request $request, EntityManagerInterface $em): RedirectResponse
    {
        $this->denyUnlessCsrf('notification_read'.$notification->getId(), $request);

        if ($notification->getRecipient() !== $this->getUser()) {
            throw $this->createAccessDeniedException();
        }

        $notification->setIsRead(true);
        $em->flush();

        return $this->redirect($notification->getLink() ?: $this->generateUrl('app_admin'));
    }

    /** LOT 3 : « Tout marquer comme lu », pour les 3 rôles, seulement sur SES notifications. */
    #[Route('/notifications/read-all', name: 'app_notifications_read_all', methods: ['POST'])]
    public function readAll(Request $request, EntityManagerInterface $em): RedirectResponse
    {
        $this->denyUnlessCsrf('notifications_read_all', $request);
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException();
        }
        $em->createQueryBuilder()->update(Notification::class, 'n')
            ->set('n.isRead', ':vrai')
            ->where('n.recipient = :moi')->andWhere('n.isRead = :faux')
            ->setParameter('vrai', true)->setParameter('faux', false)->setParameter('moi', $user)
            ->getQuery()->execute();
        $this->addFlash('success', 'Toutes vos notifications sont marquées comme lues.');
        $retour = (string) $request->request->get('retour', '');

        return $this->redirect(str_starts_with($retour, '/') && !str_starts_with($retour, '//') ? $retour : $this->generateUrl('app_dashboard'));
    }
}
