<?php

namespace App\EventSubscriber;

use App\Twig\PropertyAccessExtension;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/** Partie 2 c : une réponse qui contient des codes d'accès n'est jamais mise en cache. */
final class AccessCodesNoStoreSubscriber implements EventSubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::RESPONSE => ['onResponse', -10]];
    }

    public function onResponse(ResponseEvent $event): void
    {
        if ($event->getRequest()->attributes->get(PropertyAccessExtension::SHOWN_ATTRIBUTE)) {
            $event->getResponse()->headers->set('Cache-Control', 'no-store, private');
        }
    }
}
