<?php

namespace App\Tests\Functional\Google;

use App\Entity\CleaningRequest;
use App\Entity\CleaningService;
use App\Entity\Notification;
use App\Entity\SyncLog;
use App\Entity\User;
use App\Service\Google\GoogleAuthRevokedException;
use App\Service\GoogleCalendarService;
use App\Service\GoogleSyncService;
use App\Tests\Support\AppWebTestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

/** Point E27 : jeton Google refusé (invalid_grant). */
final class GoogleAuthRevokedTest extends AppWebTestCase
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

    public function testGoogleErrorResponseIsDetected(): void
    {
        GoogleCalendarService::assertTokenAccepted(['access_token' => 'x']);
        try {
            GoogleCalendarService::assertTokenAccepted(['error' => 'invalid_grant', 'error_description' => 'Token has been expired or revoked.']);
            self::fail('invalid_grant doit être signalé');
        } catch (GoogleAuthRevokedException $e) {
            self::assertStringContainsString('expired or revoked', $e->getMessage());
        }
        $this->expectException(\RuntimeException::class);
        GoogleCalendarService::assertTokenAccepted(['error' => 'invalid_client']);
    }

    public function testRevokedTokenStopsSyncNotifiesAdminOnceAndShowsSteps(): void
    {
        $mission = $this->createMission($this->createProperty($this->createUser('ROLE_OWNER')), null, CleaningRequest::STATUS_VALIDATED, new \DateTime('+2 days'));
        $mission->setGoogleEventId('evt-1');
        $this->em->flush();
        $this->calendar()->failListingWith(new GoogleAuthRevokedException('Token has been expired or revoked.'));

        $out = '';
        for ($i = 0; $i < 3; ++$i) {
            $tester = new CommandTester((new Application(self::$kernel))->find('app:sync-google-pull'));
            self::assertSame(1, $tester->execute([]), 'échec signalé à chaque passage');
            $out = $tester->getDisplay();
        }
        self::assertStringContainsString('app:google-auth', $out, 'étapes de reconnexion affichées');

        $repo = $this->em->getRepository(SyncLog::class);
        self::assertCount(1, $repo->findBy(['action' => SyncLog::ACTION_AUTH_REVOKED]), 'noté une seule fois');
        self::assertCount(0, $repo->findBy(['action' => SyncLog::ACTION_ERROR]), 'pas une erreur toutes les 15 min');
        self::assertCount(1, $this->em->getRepository(Notification::class)->findBy(['recipient' => $this->admin, 'type' => Notification::TYPE_GOOGLE_AUTH_REVOKED]), 'admin prévenu une fois');
        self::assertSame(CleaningRequest::STATUS_VALIDATED, $this->reload($mission)->getStatus(), 'rien n\'a été modifié');

        $this->login($this->reload($this->admin));
        $this->client->request('GET', '/admin/sync-status');
        self::assertSelectorTextContains('.google-auth-revoked', 'Google Agenda est déconnecté');
        self::assertSelectorTextContains('.google-auth-revoked', 'GOOGLE_CALENDAR_REFRESH_TOKEN');
    }

    public function testRecoveryClearsAlertAndNextOutageIsReportedAgain(): void
    {
        $this->calendar()->failListingWith(new GoogleAuthRevokedException());
        $this->pull();
        $this->calendar()->failListingWith(null);
        self::assertSame(0, $this->pull(), 'reconnexion : la synchro repart');

        $this->login($this->reload($this->admin));
        $this->client->request('GET', '/admin/sync-status');
        self::assertSelectorNotExists('.google-auth-revoked');

        $this->calendar()->failListingWith(new GoogleAuthRevokedException());
        $this->pull();
        self::assertCount(2, $this->em->getRepository(Notification::class)->findBy(['recipient' => $this->admin, 'type' => Notification::TYPE_GOOGLE_AUTH_REVOKED]));
    }

    public function testPushWithRevokedTokenIsRetriedLaterAndReportedOnce(): void
    {
        $this->calendar()->failWritesWith(new GoogleAuthRevokedException());
        $sync = static::getContainer()->get(GoogleSyncService::class);
        foreach ([1, 2] as $_) {
            $m = $this->createMission($this->createProperty($this->createUser('ROLE_OWNER')), null, CleaningRequest::STATUS_VALIDATED, new \DateTime('+3 days'));
            $sync->syncMissionToGoogle($m);
            self::assertSame(GoogleSyncService::SYNC_ERROR, $m->getSyncStatus(), 'à renvoyer plus tard');
        }
        self::assertCount(1, $this->em->getRepository(Notification::class)->findBy(['recipient' => $this->admin, 'type' => Notification::TYPE_GOOGLE_AUTH_REVOKED]));
    }

    private function pull(): int
    {
        return (new CommandTester((new Application(self::$kernel))->find('app:sync-google-pull')))->execute([]);
    }
}
