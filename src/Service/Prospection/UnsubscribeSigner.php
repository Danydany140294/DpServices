<?php

namespace App\Service\Prospection;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Signature courte (HMAC-SHA256 tronqué à 16 caractères) des liens de
 * désinscription : assez courte pour un SMS, impossible à deviner pour
 * désinscrire quelqu'un d'autre.
 */
final class UnsubscribeSigner
{
    public function __construct(
        #[Autowire('%kernel.secret%')]
        private readonly string $secret,
    ) {
    }

    public function sign(int $sendId): string
    {
        return substr(hash_hmac('sha256', 'unsubscribe|'.$sendId, $this->secret), 0, 16);
    }

    public function check(int $sendId, string $signature): bool
    {
        return hash_equals($this->sign($sendId), $signature);
    }
}
