<?php

namespace App\Tests\Functional\Google;

use App\Entity\CleaningRequest;
use App\Service\Google\SimulatedCalendarGateway;
use App\Service\GoogleSyncService;
use App\Tests\Support\AppWebTestCase;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\Exception\AbortMigration;
use DoctrineMigrations\Version20261224110000;
use Google\Service\Calendar\Event;
use Google\Service\Calendar\EventDateTime;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

require_once \dirname(__DIR__, 3).'/migrations/Version20261224110000.php'; // les migrations ne sont pas chargées automatiquement

/** Session 4, point A3 : la base refuse deux missions avec le même google_event_id. */
final class GoogleEventUniquenessTest extends AppWebTestCase
{
    private function mission(?string $eventId): CleaningRequest
    {
        $m = $this->createMission($this->createProperty($this->createUser('ROLE_OWNER')), null, CleaningRequest::STATUS_PENDING, new \DateTime('+3 days'));
        $m->setGoogleEventId($eventId);
        $this->em->flush();

        return $m;
    }

    /** Retire l'index (dans la transaction du test, annulée à la fin) pour fabriquer l'état d'avant la migration. */
    private function withoutIndex(): void
    {
        $this->em->getConnection()->executeStatement('DROP INDEX uniq_cleaning_request_google_event');
    }

    private function forceEventId(CleaningRequest $m, string $id): void
    {
        $this->em->getConnection()->executeStatement('UPDATE cleaning_request SET google_event_id = ? WHERE id = ?', [$id, $m->getId()]);
    }

    private function diagnostic(): CommandTester
    {
        $t = new CommandTester((new Application(static::$kernel))->find('app:google:duplicates'));
        $t->execute([]);

        return $t;
    }

    public function testDatabaseRefusesDuplicates(): void
    {
        $this->mission('evt-unique');
        $this->expectException(UniqueConstraintViolationException::class);
        $this->mission('evt-unique');
    }

    public function testEmptyValuesStayAllowed(): void
    {
        $a = $this->mission(null);
        $b = $this->mission(null);
        $c = $this->mission('');
        $d = $this->mission('');
        self::assertNull($c->getGoogleEventId(), 'une valeur vide vaut « pas d\'événement »');
        self::assertNotSame($a->getId(), $b->getId());
        self::assertNotSame($c->getId(), $d->getId());
    }

    public function testDiagnosticIsReadOnlyAndListsDuplicates(): void
    {
        self::assertSame(0, $this->diagnostic()->getStatusCode());
        self::assertStringContainsString('Aucun doublon', $this->diagnostic()->getDisplay());

        $this->withoutIndex();
        $a = $this->mission('evt-a');
        $b = $this->mission('evt-b');
        $this->forceEventId($b, 'evt-a');
        $t = $this->diagnostic();
        self::assertSame(1, $t->getStatusCode());
        self::assertStringContainsString('evt-a', $t->getDisplay());
        self::assertStringContainsString((string) $a->getId(), $t->getDisplay());
        self::assertStringContainsString((string) $b->getId(), $t->getDisplay());
        self::assertSame(2, (int) $this->em->getConnection()->fetchOne("SELECT COUNT(*) FROM cleaning_request WHERE google_event_id = 'evt-a'"), 'rien n\'est supprimé');
    }

    public function testMigrationStopsWithoutDeletingWhenDuplicatesExist(): void
    {
        $this->withoutIndex();
        $a = $this->mission('evt-x');
        $b = $this->mission('evt-y');
        $this->forceEventId($b, 'evt-x');
        $migration = new Version20261224110000($this->em->getConnection(), new NullLogger());
        try {
            $migration->up(new Schema());
            self::fail('la migration aurait dû s\'arrêter');
        } catch (AbortMigration $e) {
            self::assertStringContainsString('evt-x', $e->getMessage());
            self::assertStringContainsString('app:google:duplicates', $e->getMessage());
        }
        self::assertSame([], $migration->getSql(), 'aucune requête prévue');
        self::assertSame(2, (int) $this->em->getConnection()->fetchOne("SELECT COUNT(*) FROM cleaning_request WHERE google_event_id = 'evt-x'"));
        self::assertNotNull($a->getId());
    }

    public function testMigrationCreatesIndexWhenClean(): void
    {
        $this->withoutIndex();
        $this->mission('evt-1');
        $this->mission('evt-2');
        $this->mission(null);
        $migration = new Version20261224110000($this->em->getConnection(), new NullLogger());
        $migration->up(new Schema());
        $sql = implode("\n", array_map(fn ($q) => $q->getStatement(), $migration->getSql()));
        self::assertStringContainsString('CREATE UNIQUE INDEX uniq_cleaning_request_google_event', $sql);
    }

    public function testSimultaneousSyncsDoNotCreateTwoMissions(): void
    {
        $service = (new \App\Entity\CleaningService())->setName(GoogleSyncService::DEFAULT_SERVICE_NAME)->setDuration(120);
        $this->em->persist($service);
        $this->em->flush();
        $this->createProperty($this->createUser('ROLE_OWNER'), ['name' => 'Villa Doublon']);
        $e = new Event();
        $e->setId('evt-concurrent');
        $e->setSummary('Ménage Villa Doublon');
        $e->setStatus('confirmed');
        $s = new EventDateTime();
        $s->setDateTime((new \DateTimeImmutable('+4 days 10:00'))->format(DATE_RFC3339));
        $e->setStart($s);
        $e->setUpdated((new \DateTimeImmutable())->format(DATE_RFC3339));
        static::getContainer()->get(SimulatedCalendarGateway::class)->setEvents([$e]);
        $sync = static::getContainer()->get(GoogleSyncService::class);

        // Un autre passage tient le verrou : celui-ci s'efface sans rien créer.
        $other = DriverManager::getConnection($this->em->getConnection()->getParams());
        self::assertTrue((bool) $other->fetchOne('SELECT pg_try_advisory_lock(?)', [GoogleSyncService::LOCK_KEY]));
        try {
            $stats = $sync->pullFromGoogle(new \DateTimeImmutable('-2 days'));
        } finally {
            $other->fetchOne('SELECT pg_advisory_unlock(?)', [GoogleSyncService::LOCK_KEY]);
            $other->close();
        }
        self::assertTrue($stats['locked']);
        self::assertCount(0, $this->em->getRepository(CleaningRequest::class)->findBy(['googleEventId' => 'evt-concurrent']));

        // Deux passages à la suite : une seule mission.
        $sync->pullFromGoogle(new \DateTimeImmutable('-2 days'));
        $sync->pullFromGoogle(new \DateTimeImmutable('-2 days'));
        self::assertCount(1, $this->em->getRepository(CleaningRequest::class)->findBy(['googleEventId' => 'evt-concurrent']));
        self::assertNotNull($service->getId());
    }
}
