<?php

namespace App\Service\Sms;

interface SmsSenderInterface
{
    /**
     * Envoie un SMS. $phone doit être au format international (+33…).
     *
     * @throws \RuntimeException en cas d'échec d'envoi
     */
    public function send(string $phone, string $message): void;
}
