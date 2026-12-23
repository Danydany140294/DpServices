<?php

namespace App\Service;

use App\Entity\Lead;
use App\Service\Sms\PhoneNumberNormalizer;
use App\Service\Sms\SmsSenderInterface;

/**
 * Envoi brut d'un SMS à un prospect. Les règles de prospection (plafond,
 * opposition, type de destinataire) sont appliquées par ProspectionGuard
 * AVANT d'appeler ce service.
 */
class LeadSmsService
{
    public function __construct(
        private readonly SmsSenderInterface $smsSender,
    ) {
    }

    public function sendSms(Lead $lead, string $message): void
    {
        if (!$lead->getPhone()) {
            throw new \RuntimeException('Ce prospect n\'a pas de numéro de téléphone.');
        }

        // Prospection : SMS « marketing » (session 4, point A4).
        $this->smsSender->send(PhoneNumberNormalizer::normalize($lead->getPhone()), $message, true);
    }
}
