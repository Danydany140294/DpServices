<?php

namespace App;

use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;

class Kernel extends BaseKernel
{
    use MicroKernelTrait;

    /**
     * Fuseau de l'application : toutes les heures enregistrées et affichées
     * sont celles de Paris, quel que soit le php.ini de la machine (le php.ini
     * local de développement était en UTC : une notification de 21 h 23
     * s'affichait 20:23). S'applique au site, aux commandes et au cron.
     */
    public const TIMEZONE = 'Europe/Paris';

    public function __construct(string $environment, bool $debug)
    {
        date_default_timezone_set(self::TIMEZONE);
        parent::__construct($environment, $debug);
    }
}
