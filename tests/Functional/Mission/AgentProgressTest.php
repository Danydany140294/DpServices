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
        $this->client->request('POST', '/cleaner/'.$done->getId().'/complete', ['_token' => $this->csrf('cleaner_complete'.$done->getId()), 'finish_reason' => 'no_network']);
        $finished = $this->reload($done)->getFinishedAt();
        self::assertNotNull($finished);

        $crawler = $this->client->request('GET', '/cleaner');
        // LOT 3 (accueil 3) : anneau « 1/2 » et compteurs ; la mission envoyée compte comme faite (fin à valider).
        $anneau = $crawler->filter('.agent-jour .anneau');
        self::assertSame('1/2', trim($anneau->text()));
        self::assertStringContainsString('--p: 50', (string) $anneau->attr('style'));
        self::assertStringContainsString('1 finie', str_replace("\u{a0}", ' ', $crawler->filter('.agent-compteurs')->text()));
        self::assertStringContainsString('Fin à valider', $crawler->filter('[data-mission-id="'.$done->getId().'"]')->last()->text());
        self::assertStringContainsString('Terminée à '.$finished->setTimezone(new \DateTimeZone('Europe/Paris'))->format('H:i'), $crawler->filter('[data-mission-id="'.$done->getId().'"]')->last()->text());
    }
}
