<?php

namespace App\Service\Google;

use App\Service\AppMode;
use App\Service\GoogleCalendarService;

final class CalendarGatewayFactory
{
    public function __construct(
        private readonly AppMode $appMode,
        private readonly GoogleCalendarService $real,
        private readonly SimulatedCalendarGateway $simulated,
    ) {
    }

    public function create(): CalendarGatewayInterface
    {
        return $this->appMode->isExternalSimulated() ? $this->simulated : $this->real;
    }
}
