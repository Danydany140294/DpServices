<?php

namespace App\Tests\Functional\Mission;

use App\Entity\CleaningRequest;
use App\Entity\Incident;
use App\Entity\Notification;
use App\Tests\Support\AppWebTestCase;

/** Partie 2 f : l'agent signale un problème (type, description, photo), l'admin est prévenu et suit. */
final class IncidentReportTest extends AppWebTestCase
{
    private string $dir;
    private string $tmp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = (string) static::getContainer()->getParameter('app.incident_photos_dir');
        $this->tmp = sys_get_temp_dir().'/dp-incident-'.bin2hex(random_bytes(4));
        mkdir($this->tmp);
        $this->emptyDir($this->dir);
    }

    protected function tearDown(): void
    {
        $this->emptyDir($this->dir);
        $this->emptyDir($this->tmp);
        @rmdir($this->tmp);
        parent::tearDown();
    }

    public function testPhotoDirectoryIsOutsidePublic(): void
    {
        $real = str_replace('\\', '/', $this->dir);
        self::assertStringNotContainsString('/public/', $real.'/');
        $prod = (string) file_get_contents(__DIR__.'/../../../config/services.yaml');
        self::assertStringContainsString("app.incident_photos_dir: '%kernel.project_dir%/var/uploads/incidents'", $prod);
    }

    public function testAgentReportsWithPhotoAdminNotifiedAndFollowsUp(): void
    {
        $admin = $this->createUser('ROLE_ADMIN');
        $agent = $this->createUser('ROLE_CLEANER', ['firstname' => 'Inès']);
        $m = $this->createMission($this->createProperty($this->createUser('ROLE_OWNER'), ['name' => 'Studio Casse']), $agent, CleaningRequest::STATUS_VALIDATED, new \DateTime('today'));

        $this->login($agent);
        // LOT 3 : onglet « Problème » de la barre du bas ; la mission du jour est présélectionnée.
        $this->client->request('GET', '/cleaner');
        self::assertSelectorExists('.nav-bas a[href="/cleaner/probleme"]');
        $this->client->request('GET', '/cleaner/probleme');
        self::assertSelectorExists('form[name="incident"][action="/cleaner/missions/'.$m->getId().'/incident"]');
        $crawler = $this->client->request('GET', '/cleaner/missions/'.$m->getId().'/incident');
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('form[name="incident"]')->form();
        $form['incident[type]']->select('breakage');
        $form['incident[description]'] = 'Verre de la table basse fêlé à l\'arrivée.';
        $form['incident[photoFile]']->upload($this->png('photo client.png'));
        $this->client->submit($form);
        self::assertResponseRedirects('/cleaner');

        $incident = $this->em->getRepository(Incident::class)->findOneBy(['mission' => $m->getId()]);
        self::assertNotNull($incident);
        self::assertSame('breakage', $incident->getType());
        self::assertSame(Incident::STATUS_OPEN, $incident->getStatus());
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}\.png$/', (string) $incident->getPhoto(), 'nom aléatoire, rien du nom d\'origine');
        self::assertFileExists($this->dir.'/'.$incident->getPhoto());

        $notif = $this->em->getRepository(Notification::class)->findOneBy(['recipient' => $admin->getId(), 'type' => Notification::TYPE_INCIDENT_REPORTED]);
        self::assertNotNull($notif, 'admin prévenu');
        self::assertStringContainsString('Inès', (string) $notif->getMessage());
        self::assertNull($this->em->getRepository(Notification::class)->findOneBy(['recipient' => $agent->getId(), 'type' => Notification::TYPE_INCIDENT_REPORTED]), 'l\'auteur n\'est pas prévenu de sa propre action');

        // Photo : l'agent auteur et l'admin la voient, personne d'autre.
        $this->client->request('GET', '/incidents/'.$incident->getId().'/photo');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'image/png');
        $this->login($this->createUser('ROLE_CLEANER'));
        $this->client->request('GET', '/incidents/'.$incident->getId().'/photo');
        self::assertResponseStatusCodeSame(403);
        $this->login($this->createUser('ROLE_OWNER'));
        $this->client->request('GET', '/incidents/'.$incident->getId().'/photo');
        self::assertResponseStatusCodeSame(403);

        // Admin : liste, dashboard, suivi.
        $this->login($admin);
        $this->client->request('GET', '/admin');
        self::assertSelectorTextContains('.dash-todo', 'problème signalé non résolu');
        $this->client->request('GET', '/admin/incidents');
        self::assertSelectorTextContains('#fiches-problemes', 'Verre de la table basse');
        self::assertSelectorTextContains('#fiches-problemes', 'Casse ou dégât');
        $this->client->request('GET', '/incidents/'.$incident->getId().'/photo');
        self::assertResponseIsSuccessful();
        $this->client->request('POST', '/admin/incidents/'.$incident->getId().'/status', ['_token' => $this->csrf('incident_status'.$incident->getId()), 'status' => 'resolved', 'note' => 'Propriétaire prévenu, verre remplacé.']);
        self::assertResponseRedirects('/admin/incidents');
        $incident = $this->reload($incident);
        self::assertSame(Incident::STATUS_RESOLVED, $incident->getStatus());
        self::assertNotNull($incident->getResolvedAt());
        self::assertSame('Propriétaire prévenu, verre remplacé.', $incident->getResolutionNote());

        $this->client->request('POST', '/admin/incidents/'.$incident->getId().'/status', ['status' => 'open']);
        self::assertResponseStatusCodeSame(403, 'jeton CSRF exigé');
    }

    public function testOnlyAssignedAgentOnActiveMissionAndRealImageOnly(): void
    {
        $agent = $this->createUser('ROLE_CLEANER');
        $m = $this->createMission($this->createProperty($this->createUser('ROLE_OWNER')), $agent, CleaningRequest::STATUS_VALIDATED, new \DateTime('today'));
        $cancelled = $this->createMission($this->createProperty($this->createUser('ROLE_OWNER')), $agent, CleaningRequest::STATUS_CANCELLED, new \DateTime('today'));

        $this->login($this->createUser('ROLE_CLEANER'));
        $this->client->request('GET', '/cleaner/missions/'.$m->getId().'/incident');
        self::assertResponseStatusCodeSame(403, 'mission d\'un autre agent');

        $this->login($agent);
        $this->client->request('GET', '/cleaner/missions/'.$cancelled->getId().'/incident');
        self::assertResponseStatusCodeSame(403, 'mission annulée');

        $fake = $this->tmp.'/photo.png';
        file_put_contents($fake, "<?php echo 'x';");
        $crawler = $this->client->request('GET', '/cleaner/missions/'.$m->getId().'/incident');
        $form = $crawler->filter('form[name="incident"]')->form();
        $form['incident[description]'] = 'x';
        $form['incident[photoFile]']->upload($fake);
        $this->client->submit($form);
        self::assertResponseStatusCodeSame(422);
        self::assertSame([], $this->stored());
        self::assertCount(0, $this->em->getRepository(Incident::class)->findAll());

        // Photo de plus de 4 Mo : refusée (la limite PHP de production est 5 Mo).
        $big = $this->png('grande.png');
        file_put_contents($big, str_repeat('x', 4 * 1024 * 1024 + 10), FILE_APPEND);
        $crawler = $this->client->request('GET', '/cleaner/missions/'.$m->getId().'/incident');
        $form = $crawler->filter('form[name="incident"]')->form();
        $form['incident[description]'] = 'trop lourde';
        $form['incident[photoFile]']->upload($big);
        $this->client->submit($form);
        self::assertResponseStatusCodeSame(422);
        self::assertSame([], $this->stored());

        // Sans description : refusé.
        $crawler = $this->client->request('GET', '/cleaner/missions/'.$m->getId().'/incident');
        $form = $crawler->filter('form[name="incident"]')->form();
        $form['incident[description]'] = '';
        $this->client->submit($form);
        self::assertResponseStatusCodeSame(422);
    }

    private function png(string $name): string
    {
        $path = $this->tmp.'/'.$name;
        $img = imagecreatetruecolor(4, 4);
        imagepng($img, $path);

        return $path;
    }

    /** @return list<string> */
    private function stored(): array
    {
        return is_dir($this->dir) ? array_values(array_diff(scandir($this->dir), ['.', '..'])) : [];
    }

    private function emptyDir(string $dir): void
    {
        foreach (is_dir($dir) ? array_diff(scandir($dir), ['.', '..']) : [] as $f) {
            @unlink($dir.'/'.$f);
        }
    }
}
