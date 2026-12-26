<?php

namespace App\Tests\Functional\Mission;

use App\Entity\CleaningRequest;
use App\Tests\Support\AppWebTestCase;

/** Points A3, A7, A8, A9 : accueil de l'agent. */
final class CleanerDashboardTest extends AppWebTestCase
{
    public function testOverdueValidatedMissionStaysInToFinishBlockWithButton(): void
    {
        $agent = $this->createUser('ROLE_CLEANER');
        $owner = $this->createUser('ROLE_OWNER');
        $late = $this->createMission($this->createProperty($owner, ['name' => 'Gîte Oublié']), $agent, CleaningRequest::STATUS_VALIDATED, new \DateTime('-2 days'));
        $this->createMission($this->createProperty($owner, ['name' => 'Gîte Fini']), $agent, CleaningRequest::STATUS_AWAITING_VALIDATION, new \DateTime('-3 days'));

        $this->login($agent);
        $crawler = $this->client->request('GET', '/cleaner');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'À terminer');
        self::assertSelectorTextContains('body', 'Gîte Oublié');
        self::assertStringNotContainsString('Gîte Fini', $crawler->filter('.mission-list')->text(''));
        // LOT 3 : la ligne mène à la fiche ; le bouton « Terminer » est sur l'écran Terminer de la mission.
        self::assertCount(1, $crawler->filter('#a-terminer ~ ul a[href="/cleaner/mission/'.$late->getId().'"]'));
        $fin = $this->client->request('GET', '/cleaner/mission/'.$late->getId().'/terminer');
        self::assertCount(1, $fin->filter('form[action="/cleaner/'.$late->getId().'/complete"]'));

        $this->client->request('POST', '/cleaner/'.$late->getId().'/complete', ['_token' => $this->csrf('cleaner_complete'.$late->getId()), 'finish_reason' => 'no_network']);
        self::assertSame(CleaningRequest::STATUS_AWAITING_VALIDATION, $this->reload($late)->getStatus());
        $this->client->request('GET', '/cleaner');
        self::assertSelectorTextNotContains('body', 'Gîte Oublié');
    }

    public function testNextMissionShowsDateAndSkipsAwaitingValidation(): void
    {
        $agent = $this->createUser('ROLE_CLEANER');
        $owner = $this->createUser('ROLE_OWNER');
        $this->createMission($this->createProperty($owner, ['name' => 'Logement Attente']), $agent, CleaningRequest::STATUS_AWAITING_VALIDATION, new \DateTime('today'));
        $next = new \DateTime('+3 days');
        $this->createMission($this->createProperty($owner, ['name' => 'Logement Suivant']), $agent, CleaningRequest::STATUS_VALIDATED, $next);

        $this->login($agent);
        $crawler = $this->client->request('GET', '/cleaner');
        $card = $crawler->filter('[data-a-venir]')->text('');
        self::assertStringContainsString('Logement Suivant', $card);
        self::assertStringNotContainsString('Logement Attente', $card);
        $fmt = new \IntlDateFormatter('fr_FR', \IntlDateFormatter::NONE, \IntlDateFormatter::NONE, 'Europe/Paris', null, 'd MMMM');
        self::assertStringContainsString($fmt->format($next), $card);
        self::assertStringContainsString('à 10:00', $card);
    }

    public function testMessagesLinkInMenusAndNoPhosphorIcons(): void
    {
        $agent = $this->createUser('ROLE_CLEANER');
        $this->login($agent);
        foreach (['/cleaner', '/cleaner/history', '/cleaner/messages', '/cleaner/profile', '/calendar'] as $url) {
            $crawler = $this->client->request('GET', $url);
            self::assertResponseIsSuccessful($url);
            self::assertGreaterThanOrEqual(2, $crawler->filter('a[href="/cleaner/messages"]')->count(), $url.' : lien Messages (menu ordinateur + barre du bas)');
            self::assertCount(0, $crawler->filter('i[class*="ph-"]'), $url.' : icône Phosphor non chargée');
        }
    }
}
