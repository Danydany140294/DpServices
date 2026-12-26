<?php

namespace App\Tests\Functional\Security;

use App\Entity\CleaningRequest;
use App\Tests\Support\AppWebTestCase;

final class CleanerMissionAccessTest extends AppWebTestCase
{
    public function testCleanerCannotCompleteAnotherCleanersMission(): void
    {
        $agentA = $this->createUser('ROLE_CLEANER');
        $agentB = $this->createUser('ROLE_CLEANER');
        $mission = $this->createMission($this->createProperty($this->createUser('ROLE_OWNER')), $agentB, CleaningRequest::STATUS_VALIDATED, new \DateTime('today'));

        $this->login($agentA);
        $this->client->request('POST', '/cleaner/'.$mission->getId().'/complete', ['_token' => $this->csrf('cleaner_complete'.$mission->getId()), 'finish_reason' => 'no_network']);

        self::assertResponseStatusCodeSame(403);
        self::assertSame(CleaningRequest::STATUS_VALIDATED, $this->reload($mission)->getStatus());
    }

    public function testCompleteRequiresCsrfToken(): void
    {
        $agent = $this->createUser('ROLE_CLEANER');
        $mission = $this->createMission($this->createProperty($this->createUser('ROLE_OWNER')), $agent, CleaningRequest::STATUS_VALIDATED, new \DateTime('today'));

        $this->login($agent);
        $this->client->request('POST', '/cleaner/'.$mission->getId().'/complete');

        self::assertSame(CleaningRequest::STATUS_VALIDATED, $this->reload($mission)->getStatus());
    }

    public function testCancelledMissionCannotBeCompleted(): void
    {
        $agent = $this->createUser('ROLE_CLEANER');
        $mission = $this->createMission($this->createProperty($this->createUser('ROLE_OWNER')), $agent, CleaningRequest::STATUS_CANCELLED);

        $this->login($agent);
        $this->client->request('POST', '/cleaner/'.$mission->getId().'/complete', ['_token' => $this->csrf('cleaner_complete'.$mission->getId()), 'finish_reason' => 'no_network']);

        self::assertSame(CleaningRequest::STATUS_CANCELLED, $this->reload($mission)->getStatus());
    }

    public function testCleanerCanCompleteOwnValidatedMission(): void
    {
        $agent = $this->createUser('ROLE_CLEANER');
        $mission = $this->createMission($this->createProperty($this->createUser('ROLE_OWNER')), $agent, CleaningRequest::STATUS_VALIDATED, new \DateTime('today'));

        $this->login($agent);
        $this->client->request('POST', '/cleaner/'.$mission->getId().'/complete', ['_token' => $this->csrf('cleaner_complete'.$mission->getId()), 'finish_reason' => 'no_network']);

        self::assertResponseRedirects('/cleaner');
        self::assertNotSame(CleaningRequest::STATUS_VALIDATED, $this->reload($mission)->getStatus());
    }

    /** Session 3, point 7 (décision) : pas de « Terminer » avant le jour prévu, même en appelant l'adresse directement. */
    public function testCleanerCannotCompleteBeforeScheduledDay(): void
    {
        $agent = $this->createUser('ROLE_CLEANER');
        $tomorrow = $this->createMission($this->createProperty($this->createUser('ROLE_OWNER')), $agent, CleaningRequest::STATUS_VALIDATED, new \DateTime('tomorrow'));

        $this->login($agent);
        $this->client->request('POST', '/cleaner/'.$tomorrow->getId().'/complete', ['_token' => $this->csrf('cleaner_complete'.$tomorrow->getId()), 'finish_reason' => 'no_network']);
        self::assertResponseRedirects('/cleaner');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.msg--erreur', 'pas avant le jour prévu');
        $tomorrow = $this->reload($tomorrow);
        self::assertSame(CleaningRequest::STATUS_VALIDATED, $tomorrow->getStatus());
        self::assertNull($tomorrow->getFinishedAt());
    }

    public function testMissionListContainsCsrfToken(): void
    {
        $agent = $this->createUser('ROLE_CLEANER', ['sector' => 'montpellier']);
        // Le bouton « Terminer » n'est affiché que pour les missions du jour.
        $m = $this->createMission($this->createProperty($this->createUser('ROLE_OWNER')), $agent, CleaningRequest::STATUS_VALIDATED, new \DateTime('today'));

        $this->login($agent);
        // LOT 3 : le formulaire « Terminer » est sur l'écran Terminer de la mission.
        $crawler = $this->client->request('GET', '/cleaner/mission/'.$m->getId().'/terminer');
        self::assertResponseIsSuccessful();
        self::assertGreaterThan(0, $crawler->filter('form[action$="/complete"] input[name="_token"]')->count());
    }
}
