<?php

namespace App\Service\Sms;

use Psr\Log\LoggerInterface;

/**
 * SMS simulé : rien ne part, l'envoi est seulement journalisé (sans le numéro
 * complet) et mémorisé pour les tests.
 */
final class SimulatedSmsSender implements SmsSenderInterface
{
    /** @var list<array{phone: string, message: string, marketing: bool}> */
    private array $sent = [];

    public function __construct(private readonly LoggerInterface $logger)
    {
    }

    public function send(string $phone, string $message, bool $marketing = false): void
    {
        $this->sent[] = ['phone' => $phone, 'message' => $message, 'marketing' => $marketing];
        $this->logger->info('SMS simulé (aucun envoi réel)', [
            'phone_suffix' => substr($phone, -2),
            'length' => mb_strlen($message),
        ]);
    }

    /** @return list<array{phone: string, message: string, marketing: bool}> */
    public function getSent(): array
    {
        return $this->sent;
    }

    public function reset(): void
    {
        $this->sent = [];
    }
}
