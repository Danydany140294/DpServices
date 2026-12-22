<?php

namespace App\Tests\Functional\Mission;

use App\Entity\CleaningRequest;
use App\Service\Mission\OverlapDetector;
use App\Tests\Support\AppWebTestCase;

/** Partie 2 d : chevauchement signalé à l'assignation ou au déplacement, jamais bloquant. */
final class OverlapWarningTest extends AppWebTestCase
{
    private function mission(\App\Entity\User $agent, string $day, string $time, int $minutes, string $status = CleaningRequest::STATUS_VALIDATED): CleaningRequest
    {
        $m = $this->createMission($this->createProperty($this->createUser('ROLE_OWNER')), $agent, $status, new \DateTime($day), $this->createService('Ménage', $minutes));
        $m->setScheduledTime(new \DateTime($time));
        $this->em->flush();

        return $m;
    }

    public function testDetectorUsesServiceDuration(): void
    {
        $agent = $this->createUser('ROLE_CLEANER');
        $other = $this->createUser('ROLE_CLEANER');
        $day = (new \DateTime('+3 days'))->format('Y-m-d');
        $a = $this->mission($agent, $day, '10:00', 120);          // 10h–12h
        $touching = $this->mission($agent, $day, '12:00', 60);    // 12h–13h : se touchent, pas de chevauchement
        $inside = $this->mission($agent, $day, '11:30', 60);      // 11h30–12h30 : chevauche a et touching
        $this->mission($agent, $day, '11:00', 60, CleaningRequest::STATUS_CANCELLED); // annulée : ignorée
        $this->mission($other, $day, '10:30', 60);                // autre agent : ignorée
        $this->mission($agent, (new \DateTime('+4 days'))->format('Y-m-d'), '10:00', 60); // autre jour

        $d = static::getContainer()->get(OverlapDetector::class);
        self::assertSame([$inside->getId()], array_map(fn ($m) => $m->getId(), $d->overlapsFor($a)));
        self::assertSame([$inside->getId()], array_map(fn ($m) => $m->getId(), $d->overlapsFor($touching)));
        self::assertCount(2, $d->overlapsFor($inside));
        self::assertNull($d->warningFor($this->mission($this->createUser('ROLE_CLEANER'), $day, '10:00', 60)));
    }

    public function testAssignmentWarnsButSaves(): void
    {
        $admin = $this->createUser('ROLE_ADMIN');
        $agent = $this->createUser('ROLE_CLEANER', ['firstname' => 'Léa']);
        $day = (new \DateTime('+3 days'))->format('Y-m-d');
        $this->mission($agent, $day, '10:00', 120);
        $m = $this->createMission($this->createProperty($this->createUser('ROLE_OWNER')), null, CleaningRequest::STATUS_PENDING, new \DateTime($day), $this->createService('Ménage', 60));
        $m->setScheduledTime(new \DateTime('11:00'));
        $this->em->flush();

        $this->login($admin);
        $crawler = $this->client->request('GET', '/admin/requests/'.$m->getId().'/validate');
        $form = $crawler->filter('form[name="cleaning_request"]')->form();
        $form['cleaning_request[assignedCleaner]'] = (string) $agent->getId();
        $this->client->submit($form);
        self::assertResponseRedirects('/admin/requests');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.alert--warning', 'Léa a déjà une mission ce jour-là sur ce créneau : 10h00–12h00');

        $saved = $this->reload($m);
        self::assertSame(CleaningRequest::STATUS_VALIDATED, $saved->getStatus(), 'non bloquant');
        self::assertSame($agent->getId(), $saved->getAssignedCleaner()?->getId());
    }

    public function testNoWarningWithoutOverlap(): void
    {
        $admin = $this->createUser('ROLE_ADMIN');
        $agent = $this->createUser('ROLE_CLEANER');
        $day = (new \DateTime('+3 days'))->format('Y-m-d');
        $this->mission($agent, $day, '08:00', 60);
        $m = $this->mission($agent, $day, '14:00', 60);

        $this->login($admin);
        $crawler = $this->client->request('GET', '/admin/requests/'.$m->getId().'/validate');
        $form = $crawler->filter('form[name="cleaning_request"]')->form();
        $form['cleaning_request[scheduledTime]'] = '15:00';
        $this->client->submit($form);
        $this->client->followRedirect();
        self::assertSelectorNotExists('.alert--warning');
    }

    public function testCalendarMoveWarnsButMoves(): void
    {
        $admin = $this->createUser('ROLE_ADMIN');
        $agent = $this->createUser('ROLE_CLEANER');
        $day = new \DateTime('+3 days');
        $this->mission($agent, $day->format('Y-m-d'), '10:00', 120);
        $m = $this->mission($agent, $day->format('Y-m-d'), '15:00', 60);

        $this->login($admin);
        $start = new \DateTimeImmutable($day->format('Y-m-d').' 11:00', new \DateTimeZone('Europe/Paris'));
        $this->client->request('POST', '/api/calendar/events/'.$m->getId().'/move', [], [], [
            'HTTP_X-CSRF-Token' => $this->csrf('calendar_move'),
            'CONTENT_TYPE' => 'application/json',
        ], json_encode(['start' => $start->format(\DATE_ATOM)]));
        self::assertResponseIsSuccessful();
        $data = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertTrue($data['success']);
        self::assertStringContainsString('10h00–12h00', (string) $data['warning']);
        self::assertSame('11:00', $this->reload($m)->getScheduledTime()->format('H:i'));
    }
}
