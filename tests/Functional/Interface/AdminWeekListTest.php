<?php

namespace App\Tests\Functional\Interface;

use App\Tests\Support\AppWebTestCase;

/**
 * Lot 2 (dernière retouche) : sur téléphone, l'aperçu de la semaine du tableau de bord est une liste simple
 * par jour (jours en toutes lettres, heure, logement et prestation lisibles), à la place de la petite grille.
 */
final class AdminWeekListTest extends AppWebTestCase
{
    public function testDashboardHasOneListEntryPerDayWithTheMissions(): void
    {
        $admin = $this->createUser('ROLE_ADMIN');
        $owner = $this->createUser('ROLE_OWNER');
        $property = $this->createProperty($owner, ['name' => 'Villa Liste Test']);
        $this->createMission($property, null, 'VALIDATED', new \DateTime('today'));

        $this->login($admin);
        $crawler = $this->client->request('GET', '/admin');
        self::assertResponseIsSuccessful();

        $jours = $crawler->filter('.dash-cal-liste > .dash-cal-liste__jour');
        self::assertCount(7, $jours);
        self::assertMatchesRegularExpression('/^Lundi \d+/', trim($jours->first()->filter('h4')->text()));
        self::assertCount(1, $crawler->filter('.dash-cal-liste .is-aujourdhui'));
        $aujourdhui = $crawler->filter('.dash-cal-liste .is-aujourdhui')->text();
        self::assertStringContainsString('Villa Liste Test', $aujourdhui);
        self::assertStringContainsString('10:00', $aujourdhui);
    }
}
