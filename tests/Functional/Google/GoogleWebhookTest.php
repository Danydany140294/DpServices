<?php

namespace App\Tests\Functional\Google;

use App\Controller\GoogleWebhookController;
use App\Entity\CleaningService;
use App\Entity\GoogleWatchChannel;
use App\Repository\GoogleWatchChannelRepository;
use App\Service\AppMode;
use App\Service\GoogleSyncService;
use App\Tests\Support\AppWebTestCase;
use Google\Service\Calendar\Event;
use Google\Service\Calendar\EventDateTime;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\Request;

/**
 * Décision 6 : webhook public protégé par jeton (hash_equals) et canal actif,
 * enregistrement / renouvellement du canal, désactivé en démo.
 */
final class GoogleWebhookTest extends AppWebTestCase
{
    private const TOKEN = 'test-webhook-token-0123456789abcdef0123456789';

    private function channel(string $id = 'canal-actif'): GoogleWatchChannel
    {
        $c = new GoogleWatchChannel($id, 'res-1', new \DateTimeImmutable('+5 days'));
        $this->em->persist($c);
        $this->em->flush();

        return $c;
    }

    private function post(array $headers): void
    {
        $server = [];
        foreach ($headers as $k => $v) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $k))] = $v;
        }
        $this->client->request('POST', '/webhook/google-calendar', [], [], $server);
    }

    public function testWebhookIsPublicButRejectsMissingOrWrongToken(): void
    {
        $this->channel();
        $this->post(['X-Goog-Channel-ID' => 'canal-actif', 'X-Goog-Resource-State' => 'exists']);
        self::assertResponseStatusCodeSame(403, 'Pas de redirection vers /login : la route est publique');

        $this->post(['X-Goog-Channel-Token' => 'mauvais', 'X-Goog-Channel-ID' => 'canal-actif', 'X-Goog-Resource-State' => 'exists']);
        self::assertResponseStatusCodeSame(403);
    }

    public function testWebhookRejectsUnknownChannel(): void
    {
        $this->channel();
        $this->post(['X-Goog-Channel-Token' => self::TOKEN, 'X-Goog-Channel-ID' => 'canal-inconnu', 'X-Goog-Resource-State' => 'exists']);
        self::assertResponseStatusCodeSame(403);
    }

    public function testValidNotificationTriggersSync(): void
    {
        $this->channel();
        $service = new CleaningService();
        $service->setName(GoogleSyncService::DEFAULT_SERVICE_NAME);
        $service->setDuration(120);
        $this->em->persist($service);
        $this->createProperty($this->createUser('ROLE_OWNER'), ['name' => 'Villa Webhook']);
        $e = new Event();
        $e->setId('evt-webhook');
        $e->setSummary('Ménage Villa Webhook');
        $e->setStatus('confirmed');
        $s = new EventDateTime();
        $s->setDateTime((new \DateTimeImmutable('+2 days 10:00'))->format(DATE_RFC3339));
        $e->setStart($s);
        $this->calendar()->setEvents([$e]);

        $this->post(['X-Goog-Channel-Token' => self::TOKEN, 'X-Goog-Channel-ID' => 'canal-actif', 'X-Goog-Resource-State' => 'sync']);
        self::assertResponseIsSuccessful();

        $this->post(['X-Goog-Channel-Token' => self::TOKEN, 'X-Goog-Channel-ID' => 'canal-actif', 'X-Goog-Resource-State' => 'exists']);
        self::assertResponseIsSuccessful();
        self::assertNotNull($this->em->getRepository(\App\Entity\CleaningRequest::class)->findOneBy(['googleEventId' => 'evt-webhook']));
    }

    public function testWebhookIsDisabledInDemo(): void
    {
        $this->channel();
        $controller = new GoogleWebhookController(
            static::getContainer()->get(GoogleSyncService::class),
            static::getContainer()->get(GoogleWatchChannelRepository::class),
            new AppMode(true, true),
            new NullLogger(),
            self::TOKEN,
        );
        $request = Request::create('/webhook/google-calendar', 'POST', server: [
            'HTTP_X_GOOG_CHANNEL_TOKEN' => self::TOKEN, 'HTTP_X_GOOG_CHANNEL_ID' => 'canal-actif', 'HTTP_X_GOOG_RESOURCE_STATE' => 'exists',
        ]);
        self::assertSame(404, $controller->handle($request)->getStatusCode());
    }

    public function testWatchCommandRegistersThenRenewsChannel(): void
    {
        $app = new Application(self::$kernel);
        $tester = new CommandTester($app->find('app:google-watch'));

        $tester->execute([]);
        $tester->assertCommandIsSuccessful();
        $repo = static::getContainer()->get(GoogleWatchChannelRepository::class);
        $first = $repo->findCurrent();
        self::assertNotNull($first);

        // Canal encore valable : rien à faire.
        $tester->execute([]);
        self::assertSame($first->getChannelId(), $repo->findCurrent()->getChannelId());
        self::assertCount(1, array_filter($this->calendar()->getWrites(), fn ($w) => 'watch' === $w[0]));

        // Renouvellement forcé : nouveau canal, l'ancien est arrêté et désactivé.
        $tester->execute(['--force' => true]);
        $tester->assertCommandIsSuccessful();
        $current = $repo->findCurrent();
        self::assertNotSame($first->getChannelId(), $current->getChannelId());
        self::assertContains(['stop', $first->getChannelId()], $this->calendar()->getWrites());
        self::assertFalse($this->reload($first)->isActive());
    }
}
