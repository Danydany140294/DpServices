<?php

namespace App\EventSubscriber;

use App\Service\AppMode;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Mailer\Event\MessageEvent;
use Symfony\Component\Mime\Email;

/**
 * Décision 2 : en démo (ou en simulation), aucun e-mail ne part, même si un
 * vrai MAILER_DSN est configuré. Le message est rejeté avant le transport.
 *
 * En APP_ENV=test le transport est déjà null://null : on laisse passer le
 * message jusqu'au transport nul pour que les tests puissent l'inspecter.
 */
final class SimulatedMailerSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private readonly AppMode $appMode,
        private readonly LoggerInterface $logger,
        #[Autowire('%kernel.environment%')]
        private readonly string $environment,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        // Priorité basse : s'exécute après les écouteurs qui complètent le message.
        return [MessageEvent::class => ['onMessage', -100]];
    }

    public function onMessage(MessageEvent $event): void
    {
        if (!$this->appMode->isExternalSimulated() || $this->environment === 'test' || $event->isQueued()) {
            return;
        }

        $message = $event->getMessage();
        $this->logger->info('E-mail simulé (aucun envoi réel)', [
            'subject' => $message instanceof Email ? $message->getSubject() : null,
        ]);
        $event->reject();
    }
}
