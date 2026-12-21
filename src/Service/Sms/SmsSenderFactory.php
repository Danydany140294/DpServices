<?php

namespace App\Service\Sms;

use App\Service\AppMode;

final class SmsSenderFactory
{
    public function __construct(
        private readonly AppMode $appMode,
        private readonly BrevoSmsSender $brevo,
        private readonly SimulatedSmsSender $simulated,
    ) {
    }

    public function create(): SmsSenderInterface
    {
        return $this->appMode->isExternalSimulated() ? $this->simulated : $this->brevo;
    }
}
