<?php

namespace App\DataFixtures;

use App\Service\Tarif\TarifCatalog;
use Doctrine\Bundle\FixturesBundle\Fixture;
use Doctrine\Bundle\FixturesBundle\FixtureGroupInterface;
use Doctrine\Persistence\ObjectManager;

/** Grille de référence (session 4, point B8 : même source que app:tarifs:install). */
class TarifPrestationFixtures extends Fixture implements FixtureGroupInterface
{
    public static function getGroups(): array
    {
        return ['tarifs'];
    }

    public function load(ObjectManager $manager): void
    {
        foreach (TarifCatalog::entities() as $tarif) {
            $manager->persist($tarif);
        }
        $manager->flush();
    }
}
