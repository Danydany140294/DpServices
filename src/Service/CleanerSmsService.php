<?php

namespace App\Service;

use App\Entity\User;
use App\Service\Sms\PhoneNumberNormalizer;
use App\Service\Sms\SmsSenderInterface;

/**
 * Envoi de SMS aux utilisateurs (agents, propriétaires).
 * L'envoi réel ou simulé est décidé par SmsSenderFactory (DEMO_MODE / EXTERNAL_SIMULATION).
 */
class CleanerSmsService
{
    public function __construct(
        private readonly SmsSenderInterface $smsSender,
    ) {
    }

    /**
     * Lève une exception si l'utilisateur n'a pas de téléphone : l'appelant
     * l'attrape pour que la notification in-app parte quand même.
     */
    public function sendSms(User $recipient, string $message): void
    {
        if (!$recipient->getPhone()) {
            throw new \RuntimeException('Aucun numéro de téléphone renseigné pour cet utilisateur.');
        }

        $this->smsSender->send(PhoneNumberNormalizer::normalize($recipient->getPhone()), $message);
    }
}
