<?php

namespace App\Tests\Functional\Mission;

use App\Entity\CleaningRequest;
use App\Tests\Support\AppWebTestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

final class MissionVisibilityAndReminderTest extends AppWebTestCase
{
    public function testAssignedMissionVisibleWhateverTheSector(): void
    {
        $agent = $this->createUser('ROLE_CLEANER', ['sector' => 'nimes']);
        $owner = $this->createUser('ROLE_OWNER');
        $noSector = $this->createProperty($owner, ['name' => 'Villa sans secteur', 'sector' => null]);
        $otherSector = $this->createProperty($owner, ['name' => 'Studio Montpellier', 'sector' => 'montpellier']);
        $this->createMission($noSector, $agent, CleaningRequest::STATUS_VALIDATED, new \DateTime('today'));
        $this->createMission($otherSector, $agent, CleaningRequest::STATUS_VALIDATED, new \DateTime('today'));

        $this->login($agent);
        $this->client->request('GET', '/cleaner');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Villa sans secteur');
        self::assertSelectorTextContains('body', 'Studio Montpellier');
    }

    public function testReminderOnlyForUpcomingValidatedUnopenedMissions(): void
    {
        $agent = $this->createUser('ROLE_CLEANER', ['phone' => '0639980000']);
        $property = $this->createProperty($this->createUser('ROLE_OWNER'));
        $old = new \DateTime('-8 hours');

        $make = function (string $status, string $date, bool $opened = false) use ($property, $agent, $old): CleaningRequest {
            $m = $this->createMission($property, $agent, $status, new \DateTime($date));
            $m->setAssignedAt($old);
            if ($opened) {
                $m->setOpenedAt(new \DateTime('-1 hour'));
            }

            return $m;
        };
        $due = $make(CleaningRequest::STATUS_VALIDATED, '+2 days');
        $cancelled = $make(CleaningRequest::STATUS_CANCELLED, '+2 days');
        $completed = $make(CleaningRequest::STATUS_COMPLETED, '+2 days');
        $past = $make(CleaningRequest::STATUS_VALIDATED, '-2 days');
        $opened = $make(CleaningRequest::STATUS_VALIDATED, '+3 days', true);
        $recent = $make(CleaningRequest::STATUS_VALIDATED, '+3 days');
        $recent->setAssignedAt(new \DateTime('-1 hour'));
        $this->em->flush();

        $app = new Application(self::$kernel);
        $tester = new CommandTester($app->find('app:notify-pending-missions'));
        $tester->execute([]);
        $tester->assertCommandIsSuccessful();

        self::assertNotNull($this->reload($due)->getReminderSentAt());
        foreach ([$cancelled, $completed, $past, $opened, $recent] as $m) {
            self::assertNull($this->reload($m)->getReminderSentAt(), 'Relance inattendue pour la mission '.$m->getId().' ('.$m->getStatus().')');
        }
        self::assertCount(1, $this->sms()->getSent(), 'Un seul SMS (simulé) attendu');
    }

    public function testOpenRouteMarksMissionOpenedForAssignedCleanerOnly(): void
    {
        $agent = $this->createUser('ROLE_CLEANER');
        $intruder = $this->createUser('ROLE_CLEANER');
        $mission = $this->createMission($this->createProperty($this->createUser('ROLE_OWNER')), $agent);

        $this->login($intruder);
        $this->client->request('POST', '/api/calendar/events/'.$mission->getId().'/open', [], [], ['HTTP_X-CSRF-Token' => $this->csrf('calendar_open')]);
        self::assertResponseStatusCodeSame(403);
        self::assertNull($this->reload($mission)->getOpenedAt());

        $this->login($agent);
        $this->client->request('POST', '/api/calendar/events/'.$mission->getId().'/open', [], [], ['HTTP_X-CSRF-Token' => $this->csrf('calendar_open')]);
        self::assertResponseIsSuccessful();
        self::assertNotNull($this->reload($mission)->getOpenedAt());
    }

    public function testOpenRouteRequiresCsrf(): void
    {
        $agent = $this->createUser('ROLE_CLEANER');
        $mission = $this->createMission($this->createProperty($this->createUser('ROLE_OWNER')), $agent);
        $this->login($agent);
        $this->client->request('POST', '/api/calendar/events/'.$mission->getId().'/open');
        self::assertResponseStatusCodeSame(403);
    }

    public function testDetailsRouteRespectsAccess(): void
    {
        $owner = $this->createUser('ROLE_OWNER');
        $otherOwner = $this->createUser('ROLE_OWNER');
        $mission = $this->createMission($this->createProperty($owner, ['name' => 'Mas des Oliviers']), null);

        $this->login($otherOwner);
        $this->client->request('GET', '/api/calendar/events/'.$mission->getId().'/details');
        self::assertResponseStatusCodeSame(403);

        $this->login($owner);
        $this->client->request('GET', '/api/calendar/events/'.$mission->getId().'/details');
        self::assertResponseIsSuccessful();
        $data = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertSame('Mas des Oliviers', $data['property']);
        self::assertNull($data['cleaner']);
    }
}
