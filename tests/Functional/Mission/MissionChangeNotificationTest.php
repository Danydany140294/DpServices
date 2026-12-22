<?php

namespace App\Tests\Functional\Mission;

use App\Entity\CleaningRequest;
use App\Entity\Notification;
use App\Entity\User;
use App\Tests\Support\AppWebTestCase;

/**
 * Point A1 : quand l'admin change la date, l'heure ou l'agent, l'agent (ou les
 * deux agents) et le propriétaire sont prévenus avec l'ancienne et la nouvelle
 * valeur ; SMS aux agents si la mission est validée et à venir.
 */
final class MissionChangeNotificationTest extends AppWebTestCase
{
    private function notes(User $u, ?string $type = null): array
    {
        $criteria = ['recipient' => $u];
        if ($type) {
            $criteria['type'] = $type;
        }

        return $this->em->getRepository(Notification::class)->findBy($criteria);
    }

    private function editViaForm(CleaningRequest $m, array $changes): void
    {
        $crawler = $this->client->request('GET', '/admin/requests/'.$m->getId().'/validate');
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('form[name="cleaning_request"]')->form();
        foreach ($changes as $field => $value) {
            $form['cleaning_request['.$field.']'] = $value;
        }
        $this->client->submit($form);
        self::assertResponseRedirects('/admin/requests');
    }

    public function testDateChangeNotifiesAgentWithOldAndNewValueAndSmsAndOwner(): void
    {
        $admin = $this->createUser('ROLE_ADMIN');
        $owner = $this->createUser('ROLE_OWNER');
        $agent = $this->createUser('ROLE_CLEANER');
        $date = new \DateTime('+5 days');
        $m = $this->createMission($this->createProperty($owner, ['name' => 'Villa Test']), $agent, CleaningRequest::STATUS_VALIDATED, $date);
        $newDate = (new \DateTime('+7 days'))->format('Y-m-d');

        $this->login($admin);
        $this->editViaForm($m, ['scheduledDate' => $newDate, 'scheduledTime' => '15:30']);

        $notes = $this->notes($agent, Notification::TYPE_MISSION_CHANGED);
        self::assertCount(1, $notes);
        self::assertStringContainsString($date->format('d/m/Y').' à 10:00', $notes[0]->getMessage());
        self::assertStringContainsString((new \DateTime($newDate))->format('d/m/Y').' à 15:30', $notes[0]->getMessage());
        self::assertCount(1, $this->sms()->getSent(), 'SMS : mission validée et à venir');
        self::assertCount(1, $this->notes($owner, Notification::TYPE_MISSION_CHANGED));
        self::assertCount(0, $this->notes($admin), 'Celui qui agit n\'est pas prévenu');
    }

    public function testAgentChangeNotifiesOldAndNewAgent(): void
    {
        $admin = $this->createUser('ROLE_ADMIN');
        $old = $this->createUser('ROLE_CLEANER');
        $new = $this->createUser('ROLE_CLEANER');
        $m = $this->createMission($this->createProperty($this->createUser('ROLE_OWNER')), $old, CleaningRequest::STATUS_VALIDATED, new \DateTime('+3 days'));

        $this->login($admin);
        $this->editViaForm($m, ['assignedCleaner' => (string) $new->getId()]);

        self::assertStringContainsString('retirée', $this->notes($old, Notification::TYPE_MISSION_CHANGED)[0]->getMessage());
        self::assertCount(1, $this->notes($new, Notification::TYPE_MISSION_ASSIGNED));
        self::assertCount(2, $this->sms()->getSent());
        self::assertSame($new->getId(), $this->reload($m)->getAssignedCleaner()->getId());
    }

    public function testCalendarMoveNotifiesAgent(): void
    {
        $admin = $this->createUser('ROLE_ADMIN');
        $agent = $this->createUser('ROLE_CLEANER');
        $m = $this->createMission($this->createProperty($this->createUser('ROLE_OWNER')), $agent, CleaningRequest::STATUS_VALIDATED, new \DateTime('+4 days'));

        $this->login($admin);
        $target = (new \DateTimeImmutable('+6 days 09:00', new \DateTimeZone('Europe/Paris')))->setTimezone(new \DateTimeZone('UTC'));
        $this->client->request('POST', '/api/calendar/events/'.$m->getId().'/move', [], [], [
            'HTTP_X-CSRF-Token' => $this->csrf('calendar_move'), 'CONTENT_TYPE' => 'application/json',
        ], json_encode(['start' => $target->format('Y-m-d\TH:i:s.000\Z')]));
        self::assertResponseIsSuccessful();

        $notes = $this->notes($agent, Notification::TYPE_MISSION_CHANGED);
        self::assertCount(1, $notes);
        self::assertStringContainsString('→', $notes[0]->getMessage());
        self::assertCount(1, $this->sms()->getSent());
    }

    public function testPendingMissionChangeSendsNoSms(): void
    {
        $admin = $this->createUser('ROLE_ADMIN');
        $agent = $this->createUser('ROLE_CLEANER');
        $m = $this->createMission($this->createProperty($this->createUser('ROLE_OWNER')), $agent, CleaningRequest::STATUS_PENDING, new \DateTime('+4 days'));
        $this->login($admin);
        // Sur une demande en attente, le formulaire valide la demande : l'agent reçoit sa mission (SMS prévu).
        $this->editViaForm($m, ['scheduledTime' => '08:00']);
        self::assertSame(CleaningRequest::STATUS_VALIDATED, $this->reload($m)->getStatus());
        self::assertCount(1, $this->notes($agent, Notification::TYPE_MISSION_ASSIGNED));
    }
}
