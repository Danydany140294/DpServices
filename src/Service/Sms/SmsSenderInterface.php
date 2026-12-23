<?php

namespace App\Service\Sms;

interface SmsSenderInterface
{
    /**
     * Envoie un SMS. $phone doit être au format international (+33…).
     * $marketing : SMS de prospection (type « marketing » chez Brevo) ; sinon transactionnel (missions).
     *
     * @throws \RuntimeException en cas d'échec d'envoi
     */
    public function send(string $phone, string $message, bool $marketing = false): void;
}
