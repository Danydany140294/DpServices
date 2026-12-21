<?php

namespace App\Controller;

use App\Entity\Notification;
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
}
