<?php

namespace App\Tests\Functional\Mission;

use App\Entity\CleaningRequest;
use App\Tests\Support\AppWebTestCase;

/** Session 3, point 19 : heure de fin affichée après « Terminer » ; barre de progression cohérente avec « Fin à valider ». */
final class AgentProgressTest extends AppWebTestCase
{
    public function testEndTimeAndProgressAfterCompletion(): void
    {
        $agent = $this->createUser('ROLE_CLEANER');
        $owner = $this->createUser('ROLE_OWNER');
        $done = $this->createMission($this->createProperty($owner), $agent, CleaningRequest::STATUS_VALIDATED, new \DateTime('today'));
        $this->createMission($this->createProperty($owner), $agent, CleaningRequest::STATUS_VALIDATED, new \DateTime('today'));
        $this->login($agent);
        $this->client->request('POST', '/cleaner/'.$done->getId().'/start', ['_token' => $this->csrf('cleaner_start'.$done->getId())]);
        $this->client->request('POST', '/cleaner/'.$done->getId().'/complete', ['_token' => $this->csrf('cleaner_complete'.$done->getId())]);
        $finished = $this->reload($done)->getFinishedAt();
        self::assertNotNull($finished);

        $crawler = $this->client->request('GET', '/cleaner');
        $label = $crawler->filter('.missions-count-card__progress-label')->text();
        self::assertStringContainsString('1 / 2', $label);
        self::assertStringContainsString('fin à valider', $label);
        self::assertStringContainsString('width: 50%', (string) $crawler->filter('.missions-count-card__progress-fill')->attr('style'));
        self::assertStringContainsString('Terminée à '.$finished->setTimezone(new \DateTimeZone('Europe/Paris'))->format('H:i'), $crawler->filter('[data-mission-id="'.$done->getId().'"]')->last()->text());
    }
}
