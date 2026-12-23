<?php

namespace App\Tests\Functional\Google;

use App\Entity\CleaningRequest;
use App\Entity\CleaningService;
use App\Entity\GoogleUnmatchedEvent;
use App\Entity\Notification;
use App\Entity\SyncLog;
use App\Entity\User;
use App\Service\GoogleSyncService;
use App\Tests\Support\AppWebTestCase;
use Google\Service\Calendar\Event;
use Google\Service\Calendar\EventDateTime;
use Google\Service\Calendar\EventExtendedProperties;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Décisions 3, 4 et 12 : synchronisation Google <-> missions (Google simulé).
 */
final class GoogleSyncTest extends AppWebTestCase
{
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->createUser('ROLE_ADMIN');
        $service = new CleaningService();
        $service->setName(GoogleSyncService::DEFAULT_SERVICE_NAME);
        $service->setDuration(120);
        $this->em->persist($service);
        $this->em->flush();
    }

    private function event(string $id, string $summary, string $start, string $status = 'confirmed', ?string $updated = null): Event
    {
        $e = new Event();
        $e->setId($id);
        $e->setSummary($summary);
        $e->setStatus($status);
        $s = new EventDateTime();
        $s->setDateTime($start);
        $e->setStart($s);
        $e->setUpdated($updated ?? (new \DateTimeImmutable())->format(DATE_RFC3339));

        return $e;
    }

    private function sync(): GoogleSyncService
    {
        return static::getContainer()->get(GoogleSyncService::class);
    }

    private function pull(): array
    {
        return $this->sync()->pullFromGoogle(new \DateTimeImmutable('-2 days'));
    }

    private function missionsFor(string $eventId): array
    {
        return $this->em->getRepository(CleaningRequest::class)->findBy(['googleEventId' => $eventId]);
    }

    private function linkedMission(string $eventId, string $status = CleaningRequest::STATUS_VALIDATED, ?User $agent = null, string $date = '+5 days'): CleaningRequest
    {
        $m = $this->createMission($this->createProperty($this->createUser('ROLE_OWNER'), ['name' => 'Gîte '.$eventId]), $agent, $status, new \DateTime($date));
        $m->setGoogleEventId($eventId);
        $m->setSyncStatus(GoogleSyncService::SYNC_OK);
        $m->setLastSyncAt(new \DateTime('-1 hour'));
        $this->em->flush();

        return $m;
    }

    private function notifications(User $user, string $type = Notification::TYPE_GOOGLE_CHANGE): array
    {
        return $this->em->getRepository(Notification::class)->findBy(['recipient' => $user, 'type' => $type]);
    }

    // ---------- Décision 12 : rattachement au logement ----------

    public function testEventNamingAPropertyCreatesOneMissionAtParisTimeWithoutDuplicates(): void
    {
        $this->createProperty($this->createUser('ROLE_OWNER'), ['name' => 'Villa Rose']);
        $this->createProperty($this->createUser('ROLE_OWNER'), ['name' => 'Villa']);
        $this->calendar()->setEvents([$this->event('evt-1', 'Ménage villa rose (départ 11h)', '2026-03-29T08:00:00Z')]);

        $stats = $this->pull();
        self::assertSame(1, $stats['created']);
        $this->pull();
        $this->pull();

        $missions = $this->missionsFor('evt-1');
        self::assertCount(1, $missions, 'Aucun doublon après plusieurs passages');
        self::assertSame('Villa Rose', $missions[0]->getProperty()->getName());
        self::assertSame('2026-03-29 10:00', $missions[0]->getScheduledDate()->format('Y-m-d').' '.$missions[0]->getScheduledTime()->format('H:i'));
        self::assertSame(CleaningRequest::STATUS_PENDING, $missions[0]->getStatus());
    }

    public function testUnknownEventIsUnmatchedAndShownInDiagnostic(): void
    {
        $this->createProperty($this->createUser('ROLE_OWNER'), ['name' => 'Mas Unique']);
        $this->calendar()->setEvents([$this->event('evt-perso', 'Dentiste', '2026-07-01T10:00:00+02:00')]);

        $stats = $this->pull();
        self::assertSame(0, $stats['created'], 'Avec un seul logement, un rendez-vous personnel ne devient plus une mission');
        self::assertSame(1, $stats['unmatched']);
        self::assertCount(0, $this->missionsFor('evt-perso'));

        $this->login($this->admin);
        $this->client->request('GET', '/admin/sync-status');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Dentiste');
        self::assertSelectorTextContains('body', 'Aucun logement ni propriétaire reconnu');
    }

    public function testOwnerFirstnameMatchesOnlyWhenUnambiguous(): void
    {
        $unique = $this->createUser('ROLE_OWNER', ['firstname' => 'Ophélie']);
        $this->createProperty($unique, ['name' => 'Appartement A']);
        $marie1 = $this->createUser('ROLE_OWNER', ['firstname' => 'Marie']);
        $this->createProperty($marie1, ['name' => 'Studio B']);
        $marie2 = $this->createUser('ROLE_OWNER', ['firstname' => 'Marie']);
        $this->createProperty($marie2, ['name' => 'Studio C']);
        $paul = $this->createUser('ROLE_OWNER', ['firstname' => 'Paul']);
        $this->createProperty($paul, ['name' => 'Maison D']);
        $this->createProperty($paul, ['name' => 'Maison E']);

        $this->calendar()->setEvents([
            $this->event('evt-ophelie', 'Ménage chez ophelie', '2026-07-01T10:00:00+02:00'),
            $this->event('evt-marie', 'Ménage Marie', '2026-07-01T11:00:00+02:00'),
            $this->event('evt-paul', 'Ménage Paul', '2026-07-01T12:00:00+02:00'),
        ]);
        $this->pull();

        self::assertCount(1, $this->missionsFor('evt-ophelie'));
        self::assertSame('Appartement A', $this->missionsFor('evt-ophelie')[0]->getProperty()->getName());
        self::assertCount(0, $this->missionsFor('evt-marie'));
        self::assertCount(0, $this->missionsFor('evt-paul'));
        $reasons = array_map(fn (GoogleUnmatchedEvent $u) => $u->getGoogleEventId().':'.$u->getReason(), $this->em->getRepository(GoogleUnmatchedEvent::class)->findAll());
        self::assertContains('evt-marie:Ambigu : plusieurs propriétaires se prénomment « Marie »', $reasons);
        self::assertContains('evt-paul:Ambigu : Paul a 2 logements, précisez le nom du logement', $reasons);
    }

    public function testAllDayEventIsNotAMission(): void
    {
        $this->createProperty($this->createUser('ROLE_OWNER'), ['name' => 'Villa Rose']);
        $e = $this->event('evt-jour', 'Villa Rose', '2026-07-01T10:00:00+02:00');
        $s = new EventDateTime();
        $s->setDate('2026-07-01');
        $e->setStart($s);
        $this->calendar()->setEvents([$e]);

        $this->pull();
        self::assertCount(0, $this->missionsFor('evt-jour'));
    }

    public function testEventCreatedByTheAppIsRecognisedByItsPrivateTag(): void
    {
        $mission = $this->createMission($this->createProperty($this->createUser('ROLE_OWNER'), ['name' => 'Villa Rose']));
        $e = $this->event('evt-tag', 'Ménage Villa Rose', '2026-07-01T10:00:00+02:00');
        $ext = new EventExtendedProperties();
        $ext->setPrivate(['dpServicesMissionId' => (string) $mission->getId()]);
        $e->setExtendedProperties($ext);
        $this->calendar()->setEvents([$e]);

        $this->pull();
        self::assertCount(1, $this->missionsFor('evt-tag'));
        self::assertSame($mission->getId(), $this->missionsFor('evt-tag')[0]->getId());
    }

    // ---------- Décision 3 : Google -> application ----------

    public function testMoveInGoogleIsAppliedDirectlyAndNotified(): void
    {
        $agent = $this->createUser('ROLE_CLEANER');
        $mission = $this->linkedMission('evt-move', CleaningRequest::STATUS_VALIDATED, $agent, '2026-07-01');
        $this->calendar()->setEvents([$this->event('evt-move', 'Ménage', '2026-07-02T14:30:00+02:00')]);

        $stats = $this->pull();
        self::assertSame(1, $stats['updated']);
        $mission = $this->reload($mission);
        self::assertSame('2026-07-02 14:30', $mission->getScheduledDate()->format('Y-m-d').' '.$mission->getScheduledTime()->format('H:i'));
        self::assertSame(CleaningRequest::STATUS_VALIDATED, $mission->getStatus(), 'Appliqué sans validation');

        $adminNotes = $this->notifications($this->admin);
        self::assertCount(1, $adminNotes);
        self::assertStringContainsString('01/07/2026 10:00', $adminNotes[0]->getMessage(), 'Ancienne valeur');
        self::assertStringContainsString('02/07/2026 14:30', $adminNotes[0]->getMessage(), 'Nouvelle valeur');
        self::assertCount(1, $this->notifications($agent));
        self::assertNotEmpty($this->em->getRepository(SyncLog::class)->findBy(['cleaningRequest' => $mission, 'source' => SyncLog::SOURCE_GOOGLE, 'action' => SyncLog::ACTION_UPDATE]));
        self::assertSame([], $this->calendar()->getWrites(), 'Rien n\'est renvoyé à Google');
    }

    public function testCompletedOrAwaitingMissionIsNeverModifiedByGoogle(): void
    {
        foreach ([CleaningRequest::STATUS_COMPLETED, CleaningRequest::STATUS_AWAITING_VALIDATION] as $i => $status) {
            $mission = $this->linkedMission('evt-done-'.$i, $status, null, '2026-07-01');
            $this->calendar()->setEvents([$this->event('evt-done-'.$i, 'Ménage', '2026-07-09T08:00:00+02:00')]);
            $this->pull();
            $mission = $this->reload($mission);
            self::assertSame('2026-07-01', $mission->getScheduledDate()->format('Y-m-d'));
            self::assertSame($status, $mission->getStatus());
        }
    }

    public function testMostRecentChangeWinsWhenBothSidesChanged(): void
    {
        // Côté application : changement à 10 min, pas encore parti (Google en panne).
        $appWins = $this->linkedMission('evt-conflict-app', CleaningRequest::STATUS_VALIDATED, null, '2026-07-01');
        $appWins->setSyncStatus(GoogleSyncService::SYNC_ERROR);
        $appWins->setLocalChangedAt(new \DateTimeImmutable('-10 minutes'));
        // Côté application : changement il y a 2 h ; Google modifié il y a 5 min.
        $googleWins = $this->linkedMission('evt-conflict-google', CleaningRequest::STATUS_VALIDATED, null, '2026-07-01');
        $googleWins->setSyncStatus(GoogleSyncService::SYNC_ERROR);
        $googleWins->setLocalChangedAt(new \DateTimeImmutable('-2 hours'));
        $this->em->flush();

        $this->calendar()->setEvents([
            $this->event('evt-conflict-app', 'Ménage', '2026-07-05T09:00:00+02:00', 'confirmed', (new \DateTimeImmutable('-30 minutes'))->format(DATE_RFC3339)),
            $this->event('evt-conflict-google', 'Ménage', '2026-07-06T09:00:00+02:00', 'confirmed', (new \DateTimeImmutable('-5 minutes'))->format(DATE_RFC3339)),
        ]);
        $this->pull();

        self::assertSame('2026-07-01', $this->reload($appWins)->getScheduledDate()->format('Y-m-d'), 'L\'application, plus récente, l\'emporte');
        self::assertContains(['update', 'evt-conflict-app'], $this->calendar()->getWrites(), 'La version de l\'application est renvoyée à Google');
        self::assertSame('2026-07-06', $this->reload($googleWins)->getScheduledDate()->format('Y-m-d'), 'Google, plus récent, l\'emporte');
        self::assertSame(GoogleSyncService::SYNC_OK, $this->reload($googleWins)->getSyncStatus());
    }

    // ---------- Décision 4 : suppression dans Google ----------

    public function testEventDeletedInGoogleCancelsMissionWithoutDeletingIt(): void
    {
        $agent = $this->createUser('ROLE_CLEANER');
        $mission = $this->linkedMission('evt-del', CleaningRequest::STATUS_VALIDATED, $agent);
        $done = $this->linkedMission('evt-del-done', CleaningRequest::STATUS_COMPLETED);
        $this->calendar()->setEvents([
            $this->event('evt-del', 'Ménage', '2026-07-01T10:00:00+02:00', 'cancelled'),
            $this->event('evt-del-done', 'Ménage', '2026-07-01T10:00:00+02:00', 'cancelled'),
        ]);

        $stats = $this->pull();
        self::assertSame(1, $stats['cancelled']);
        $mission = $this->reload($mission);
        self::assertNotNull($mission, 'Jamais supprimée');
        self::assertSame(CleaningRequest::STATUS_CANCELLED, $mission->getStatus());
        self::assertSame(CleaningRequest::STATUS_COMPLETED, $this->reload($done)->getStatus());
        self::assertNotEmpty($this->notifications($this->admin));
        self::assertNotEmpty($this->notifications($agent, Notification::TYPE_MISSION_CANCELLED));
    }

    public function testAbsenceFromAnIncompleteListIsNotADeletion(): void
    {
        $mission = $this->linkedMission('evt-hidden');
        $this->calendar()->setEvents([$this->event('evt-hidden', 'Ménage', $this->startOf($mission))]);
        $this->calendar()->hideFromListing('evt-hidden');

        $this->pull();
        self::assertSame(CleaningRequest::STATUS_VALIDATED, $this->reload($mission)->getStatus());
    }

    public function testIndividualCheckErrorChangesNothing(): void
    {
        $mission = $this->linkedMission('evt-unreachable');
        $this->calendar()->setEvents([]);
        $this->calendar()->failGetEventWith(new \RuntimeException('cURL error 28: Operation timed out'));

        $stats = $this->pull();
        self::assertGreaterThan(0, $stats['errors']);
        self::assertSame(CleaningRequest::STATUS_VALIDATED, $this->reload($mission)->getStatus());
    }

    public function testEventConfirmedMissingByGoogleCancelsMission(): void
    {
        $mission = $this->linkedMission('evt-gone');
        $this->calendar()->setEvents([]); // Google répond « introuvable » à la vérification individuelle

        $this->pull();
        self::assertSame(CleaningRequest::STATUS_CANCELLED, $this->reload($mission)->getStatus());
    }

    public function testListingFailureChangesNothingAndIsLogged(): void
    {
        $mission = $this->linkedMission('evt-safe');
        $this->calendar()->failListingWith(new \RuntimeException('cURL error 28: Operation timed out after 15000 milliseconds'));

        $app = new Application(self::$kernel);
        $tester = new CommandTester($app->find('app:sync-google-pull'));
        self::assertSame(1, $tester->execute([]));

        self::assertSame(CleaningRequest::STATUS_VALIDATED, $this->reload($mission)->getStatus());
        $logs = $this->em->getRepository(SyncLog::class)->findBy(['action' => SyncLog::ACTION_ERROR]);
        self::assertNotEmpty($logs);
        self::assertStringContainsString('timed out', end($logs)->getMessage());
    }

    // ---------- Décision 3 : application -> Google ----------

    /** Décision B16 : l'événement n'est plus supprimé, il est conservé avec « ANNULÉ - » ; un échec est réessayé. */
    public function testAdminCancellationKeepsGoogleEventPrefixedAndFailuresAreRetried(): void
    {
        $mission = $this->linkedMission('evt-push');
        $this->calendar()->setEvents([$this->event('evt-push', 'Ménage', $this->startOf($mission))]);
        $this->calendar()->failWritesWith(new \RuntimeException('503 Service Unavailable'));

        $this->login($this->admin);
        $this->client->request('POST', '/admin/requests/'.$mission->getId().'/cancel', ['_token' => $this->csrf('cancel'.$mission->getId())]);
        $mission = $this->reload($mission);
        self::assertSame(CleaningRequest::STATUS_CANCELLED, $mission->getStatus());
        self::assertSame(GoogleSyncService::SYNC_ERROR, $mission->getSyncStatus(), 'Échec mémorisé, pas d\'erreur 500');

        $this->calendar()->failWritesWith(null);
        $this->calendar()->setEvents([$this->event('evt-push', 'Ménage', $this->startOf($mission))]);
        $this->pull();

        self::assertContains(['update', 'evt-push'], $this->calendar()->getWrites());
        self::assertNotContains(['delete', 'evt-push'], $this->calendar()->getWrites());
        self::assertStringStartsWith('ANNULÉ - Ménage ', (string) $this->calendar()->getTitle('evt-push'));
        self::assertSame(GoogleSyncService::SYNC_OK, $this->reload($mission)->getSyncStatus());
    }

    public function testCalendarMoveChangesDateAndTimeAndUpdatesGoogle(): void
    {
        $mission = $this->linkedMission('evt-drag', CleaningRequest::STATUS_VALIDATED, null, '2026-07-01');
        $this->login($this->admin);
        $this->client->request('POST', '/api/calendar/events/'.$mission->getId().'/move', [], [], [
            'HTTP_X-CSRF-Token' => $this->csrf('calendar_move'),
            'CONTENT_TYPE' => 'application/json',
        ], json_encode(['start' => '2026-10-25T13:15:00.000Z']));
        self::assertResponseIsSuccessful();

        $mission = $this->reload($mission);
        self::assertSame('2026-10-25 14:15', $mission->getScheduledDate()->format('Y-m-d').' '.$mission->getScheduledTime()->format('H:i'));
        self::assertContains(['update', 'evt-drag'], $this->calendar()->getWrites());
    }

    public function testCompletedMissionCannotBeDraggedInCalendar(): void
    {
        $mission = $this->linkedMission('evt-drag-done', CleaningRequest::STATUS_COMPLETED, null, '2026-07-01');
        $this->login($this->admin);
        $this->client->request('POST', '/api/calendar/events/'.$mission->getId().'/move', [], [], [
            'HTTP_X-CSRF-Token' => $this->csrf('calendar_move'),
            'CONTENT_TYPE' => 'application/json',
        ], json_encode(['start' => '2026-07-03T08:00:00.000Z']));
        self::assertResponseStatusCodeSame(422);
        self::assertSame('2026-07-01', $this->reload($mission)->getScheduledDate()->format('Y-m-d'));
    }

    public function testOwnerRequestIsPushedToGoogle(): void
    {
        $owner = $this->createUser('ROLE_OWNER');
        $property = $this->createProperty($owner, ['name' => 'Studio Push']);
        $service = $this->createService();
        $this->login($owner);
        $crawler = $this->client->request('GET', '/owner/requests/new');
        $form = $crawler->filter('form:not(.logout-form)')->form();
        $values = $form->getPhpValues();
        $name = array_key_first($values);
        $values[$name]['property'] = $property->getId();
        $values[$name]['service'] = $service->getId();
        $values[$name]['scheduledDate'] = (new \DateTime('+3 days'))->format('Y-m-d');
        $values[$name]['scheduledTime'] = '10:00';
        $this->client->request('POST', '/owner/requests/new', $values);
        self::assertResponseRedirects();

        $writes = array_column($this->calendar()->getWrites(), 0);
        self::assertContains('create', $writes);
    }

    /** B16 : l'événement « ANNULÉ - » relu par la synchro ne recrée ni ne réactive rien, et le préfixe n'est jamais doublé. */
    public function testCancelledEventIsNotReimportedNorReactivatedNorDoublePrefixed(): void
    {
        $mission = $this->linkedMission('evt-annule');
        $this->calendar()->setEvents([$this->event('evt-annule', 'Ménage Gîte evt-annule', $this->startOf($mission))]);
        $this->login($this->admin);
        $this->client->request('POST', '/admin/requests/'.$mission->getId().'/cancel', ['_token' => $this->csrf('cancel'.$mission->getId())]);
        $title = (string) $this->calendar()->getTitle('evt-annule');
        self::assertSame('ANNULÉ - Ménage Gîte evt-annule', $title);

        // Google renvoie l'événement renommé, même déplacé d'une heure : rien ne bouge.
        $later = (new \DateTimeImmutable($this->startOf($mission)))->modify('+1 hour')->format(DATE_RFC3339);
        $this->calendar()->setEvents([$this->event('evt-annule', $title, $later, 'confirmed', (new \DateTimeImmutable('+1 minute'))->format(DATE_RFC3339))]);
        $this->pull();
        $this->pull();
        $mission = $this->reload($mission);
        self::assertSame(CleaningRequest::STATUS_CANCELLED, $mission->getStatus());
        self::assertCount(1, $this->missionsFor('evt-annule'));
        self::assertSame(1, $this->em->getRepository(CleaningRequest::class)->count(['property' => $mission->getProperty()]));

        // Nouvel envoi (ex. nouvel essai) : un seul préfixe.
        $this->sync()->syncMissionToGoogle($mission);
        self::assertSame('ANNULÉ - Ménage Gîte evt-annule', $this->calendar()->getTitle('evt-annule'));
    }

    /** B16 : un événement « ANNULÉ - » inconnu de l'application n'est pas importé. */
    public function testUnknownCancelledTitledEventIsNotImported(): void
    {
        $this->createProperty($this->createUser('ROLE_OWNER'), ['name' => 'Villa Inconnue']);
        $this->calendar()->setEvents([$this->event('evt-x', 'ANNULÉ - Ménage Villa Inconnue', (new \DateTimeImmutable('+3 days 10:00'))->format(DATE_RFC3339))]);
        $this->pull();
        self::assertCount(0, $this->missionsFor('evt-x'));
    }

    /** B16 : supprimé dans Google → mission annulée, et l'événement n'est jamais recréé ni modifié ensuite. */
    public function testGoogleDeletionCancelsMissionWithoutRecreatingEvent(): void
    {
        $mission = $this->linkedMission('evt-gone');
        $this->calendar()->setEvents([$this->event('evt-gone', 'Ménage Gîte evt-gone', $this->startOf($mission), 'cancelled')]);
        $this->pull();
        $mission = $this->reload($mission);
        self::assertSame(CleaningRequest::STATUS_CANCELLED, $mission->getStatus());

        $this->sync()->syncMissionToGoogle($mission);
        $this->pull();
        $writes = array_filter($this->calendar()->getWrites(), fn ($w) => 'evt-gone' === $w[1] || 'create' === $w[0]);
        self::assertSame([], array_values($writes), 'Aucune création ni mise à jour vers Google');
    }

    private function startOf(CleaningRequest $m): string
    {
        return $m->getScheduledDate()->format('Y-m-d').'T'.$m->getScheduledTime()->format('H:i:s').'+02:00';
    }
}
