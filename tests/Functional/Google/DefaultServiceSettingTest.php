<?php

namespace App\Tests\Functional\Google;

use App\Entity\CleaningRequest;
use App\Entity\CleaningService;
use App\Entity\GoogleUnmatchedEvent;
use App\Service\Company\CompanySettingsProvider;
use App\Service\Google\SimulatedCalendarGateway;
use App\Service\GoogleSyncService;
use App\Tests\Support\AppWebTestCase;
use Google\Service\Calendar\Event;
use Google\Service\Calendar\EventDateTime;

/** Session 4, point B5 : prestation par défaut des missions venues de Google choisie dans Paramètres. */
final class DefaultServiceSettingTest extends AppWebTestCase
{
    private function service(string $name): CleaningService
    {
        $s = (new CleaningService())->setName($name)->setDuration(90);
        $this->em->persist($s);
        $this->em->flush();

        return $s;
    }

    private function googleEvent(string $id): void
    {
        $this->createProperty($this->createUser('ROLE_OWNER'), ['name' => 'Mas Défaut']);
        $e = new Event();
        $e->setId($id);
        $e->setSummary('Ménage Mas Défaut');
        $e->setStatus('confirmed');
        $s = new EventDateTime();
        $s->setDateTime((new \DateTimeImmutable('+4 days 10:00'))->format(DATE_RFC3339));
        $e->setStart($s);
        $e->setUpdated((new \DateTimeImmutable())->format(DATE_RFC3339));
        static::getContainer()->get(SimulatedCalendarGateway::class)->setEvents([$e]);
    }

    private function pull(): array
    {
        return static::getContainer()->get(GoogleSyncService::class)->pullFromGoogle(new \DateTimeImmutable('-2 days'));
    }

    public function testChosenServiceIsUsed(): void
    {
        $this->service(GoogleSyncService::DEFAULT_SERVICE_NAME);
        $chosen = $this->service('Ménage maison');
        $settings = static::getContainer()->get(CompanySettingsProvider::class)->get()->setDefaultService($chosen);
        if (!$this->em->contains($settings)) {
            $this->em->persist($settings);
        }
        $this->em->flush();
        $this->googleEvent('evt-choisi');
        $this->pull();
        $m = $this->em->getRepository(CleaningRequest::class)->findOneBy(['googleEventId' => 'evt-choisi']);
        self::assertNotNull($m);
        self::assertSame('Ménage maison', $m->getService()?->getName());
    }

    public function testOldNameStaysTheFallback(): void
    {
        $this->service(GoogleSyncService::DEFAULT_SERVICE_NAME);
        $this->googleEvent('evt-ancien');
        $this->pull();
        $m = $this->em->getRepository(CleaningRequest::class)->findOneBy(['googleEventId' => 'evt-ancien']);
        self::assertSame(GoogleSyncService::DEFAULT_SERVICE_NAME, $m?->getService()?->getName());
    }

    public function testWithoutAnyDefaultTheSyncKeepsRunningAndTellsTheAdmin(): void
    {
        $this->googleEvent('evt-sans');
        $stats = $this->pull();
        self::assertSame(0, $stats['errors']);
        self::assertTrue($stats['noDefaultService']);
        self::assertNull($this->em->getRepository(CleaningRequest::class)->findOneBy(['googleEventId' => 'evt-sans']));
        $unmatched = $this->em->getRepository(GoogleUnmatchedEvent::class)->findOneBy(['googleEventId' => 'evt-sans']);
        self::assertNotNull($unmatched);
        self::assertStringContainsString('Paramètres', (string) $unmatched->getReason());

        $this->login($this->createUser('ROLE_ADMIN'));
        $crawler = $this->client->request('GET', '/admin');
        self::assertStringContainsString('prestation par défaut', $crawler->filter('[data-default-service-missing]')->text());
        $crawler = $this->client->request('GET', '/admin/sync-status');
        self::assertCount(1, $crawler->filter('[data-default-service-missing]'));
    }

    public function testSettingsFormSavesTheChoice(): void
    {
        $s = $this->service('Ménage formulaire');
        $this->login($this->createUser('ROLE_ADMIN'));
        $crawler = $this->client->request('GET', '/admin/parametres');
        $form = $crawler->filter('form[name="company_settings"]')->form();
        $form['company_settings[defaultService]'] = (string) $s->getId();
        $this->client->submit($form);
        self::assertResponseRedirects();
        $this->em->clear();
        self::assertSame('Ménage formulaire', static::getContainer()->get(CompanySettingsProvider::class)->get()->getDefaultService()?->getName());

        $crawler = $this->client->request('GET', '/admin');
        self::assertCount(0, $crawler->filter('[data-default-service-missing]'));
    }
}
