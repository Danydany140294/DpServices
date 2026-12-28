<?php

namespace App\Tests\Functional\Demo;

use App\Command\DemoResetCommand;
use App\Entity\CleaningRequest;
use App\Entity\CompanySettings;
use App\Entity\Devis;
use App\Entity\Incident;
use App\Entity\MissionChecklistItem;
use App\Entity\MissionPhoto;
use App\Entity\Sector;
use App\Entity\User;
use App\Entity\Vitrine;
use App\EventSubscriber\DemoGuardSubscriber;
use App\Service\AppMode;
use App\Service\Company\CompanySettingsProvider;
use App\Service\Demo\DemoDataSeeder;
use App\Service\Demo\DemoSite;
use App\Service\Owner\OwnerReady;
use App\Service\Site\VitrineProvider;
use App\Tests\Support\AppWebTestCase;
use Doctrine\DBAL\Connection;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Partie 4 A (27/12/2026) : démo vivante, connexion en un clic, jamais indexée, impossible à bloquer
 * par un visiteur, et rien de tout cela sur le vrai site.
 */
final class DemoSiteTest extends AppWebTestCase
{
    use ClockSensitiveTrait;

    private function activerDemo(): void
    {
        // Le service est déjà créé par le noyau : on force son état (équivaut à DEMO_MODE=1 et une base « demo »).
        $site = static::getContainer()->get(DemoSite::class);
        (new \ReflectionProperty(DemoSite::class, 'actif'))->setValue($site, true);
    }

    private function seed(): void
    {
        $c = static::getContainer();
        $t = new CommandTester(new DemoResetCommand(new AppMode(true, true), $c->get(Connection::class), $c->get(DemoDataSeeder::class), 'mot-de-passe-demo', 'test', ''));
        self::assertSame(0, $t->execute([]), $t->getDisplay());
        $this->em->clear();
    }

    public function testRienDeLaDemoSurLeVraiSite(): void
    {
        $this->client->request('GET', '/login');
        self::assertSelectorNotExists('[data-demo-roles]');
        self::assertNotSame('noindex, nofollow, noarchive', $this->client->getResponse()->headers->get('X-Robots-Tag'));
        $this->client->request('POST', '/demo/entrer/admin', ['_token' => 'x']);
        self::assertResponseStatusCodeSame(404);
        $this->client->request('GET', '/robots.txt');
        self::assertResponseStatusCodeSame(404);
        // DEMO_MODE seul ne suffit pas : il faut aussi une base dont le nom contient « demo ».
        $c = static::getContainer();
        self::assertFalse((new DemoSite(new AppMode(true, true), $c->get(Connection::class), 'prod', ''))->actif());
    }

    /**
     * LOT 12 (vu en ligne) : sur la démo, « / » renvoyait vers /login, faute de SIRET dans les données fictives.
     * La règle « pas de vitrine sans mentions légales complètes » ne change pas : la démo les a toutes.
     */
    public function testLaVitrineDeLaDemoEstVisibleDUnVisiteurNonConnecte(): void
    {
        $this->activerDemo();
        $this->seed();
        $c = static::getContainer();
        (new \ReflectionProperty(CompanySettingsProvider::class, 'cached'))->setValue($c->get(CompanySettingsProvider::class), null);
        $vitrines = $c->get(VitrineProvider::class);
        $vitrines->reset();
        self::assertSame([], $vitrines->mentionsManquantes($vitrines->get()), 'mentions légales de la démo complètes');
        self::assertTrue($vitrines->estPubliee());

        $this->client->request('GET', '/');
        self::assertResponseStatusCodeSame(200);
        // LOT 12 (A1) : aucune fausse mention sur la démo, un lien « À propos de cette démo » à la place.
        $html = (string) $this->client->getResponse()->getContent();
        foreach (['SIRET', '00000000000000', 'Directeur de la publication', 'Hébergeur fictif', 'adresse fictive'] as $faux) {
            self::assertStringNotContainsString($faux, $html);
        }
        self::assertSelectorTextContains('[data-lien-infos]', 'À propos de cette démo');
        // LOT 12 (A3) : nom « DP Services Sud », aucun « (exemple) » ni « fictive » sur la page (hors message de démo qu’on ferme).
        $crawler = $this->client->getCrawler();
        $page = $crawler->filter('main')->text().' '.$crawler->filter('footer')->text().' '.$crawler->filter('title')->text();
        self::assertStringContainsString('DP Services Sud', $page);
        foreach (['Conciergerie Exemple', '(exemple)', 'Exemple de prestation', 'fictive', 'fictif', '(démonstration)'] as $mot) {
            self::assertStringNotContainsStringIgnoringCase($mot, $page);
        }
        self::assertCount(0, $crawler->filter('main .vt-exemple'));

        $this->client->request('GET', '/?cp=34000');
        self::assertSelectorExists('.vt-accord a[href="/a-propos-de-la-demo#confidentialite"]');

        $this->client->request('GET', '/mentions-legales');
        self::assertResponseRedirects('/a-propos-de-la-demo');
        $this->client->request('GET', '/a-propos-de-la-demo');
        self::assertResponseIsSuccessful();
        $page = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Hetzner Online GmbH, Industriestr. 25, 91710 Gunzenhausen', $page);
        self::assertStringContainsString('toutes les 6 heures', $page);
        self::assertSelectorTextContains('[data-demo-garde]', 'seul le code postal est gardé');
        self::assertStringNotContainsString('SIRET', $page);
        self::assertStringNotContainsString('Hébergeur fictif', $page);
    }

    /** LOT 12 : une photo différente et cohérente par logement ; fins de ménage variées, pièce juste, nouveaux noms. */
    public function testPhotosDeLaDemoDifferentesCoherentesEtSousDeNouveauxNoms(): void
    {
        $this->seed();
        $attendu = [
            'Studio Écusson' => 'demo-logement-studio.jpg', 'T2 Antigone' => 'demo-logement-t2.jpg',
            'Villa des Pins' => 'demo-logement-villa.jpg', 'Mas des Oliviers' => 'demo-logement-mas.jpg',
            'Loft Port Marianne' => 'demo-logement-loft.jpg', 'Maison Garrigue' => 'demo-logement-maison.jpg',
            'Case créole des Filaos' => 'demo-logement-case-creole.jpg',
        ];
        $vus = [];
        foreach ($this->em->getRepository(\App\Entity\Property::class)->findAll() as $p) {
            $vus[$p->getName()] = $p->getPhoto();
            self::assertFileExists(static::getContainer()->getParameter('app.property_photos_dir').'/'.$p->getPhoto());
        }
        ksort($vus);
        ksort($attendu);
        self::assertSame($attendu, $vus);

        $photos = $this->em->getRepository(MissionPhoto::class)->findAll();
        $parMission = [];
        foreach ($photos as $ph) {
            self::assertMatchesRegularExpression('/^demo-fin-(chambre|cuisine|salle-de-bain)-\d\.jpg$/', $ph->getFilename());
            $piece = ['chambre' => 'Chambre', 'cuisine' => 'Cuisine', 'salle-de-bain' => 'Salle de bain'][preg_replace('/^demo-fin-(.+)-\d\.jpg$/', '$1', $ph->getFilename())];
            self::assertSame($piece, $ph->getRoom(), 'la pièce enregistrée correspond à la photo');
            $parMission[$ph->getMission()->getId()][] = $ph->getFilename();
        }
        self::assertCount(6, array_unique(array_map(fn (MissionPhoto $p) => $p->getFilename(), $photos)), 'les 6 photos de fin servent');
        $series = array_map(fn (array $l) => implode('+', $l), $parMission);
        self::assertGreaterThanOrEqual(6, \count(array_unique($series)), 'les photos changent d’un ménage à l’autre');
        foreach ($parMission as $l) {
            self::assertCount(2, array_unique($l), 'deux pièces différentes par ménage');
        }
    }

    public function testDemoVivantePourLesTroisRoles(): void
    {
        // Remise à zéro de midi (LOT 12 : la nuit et après 20 h, Léa n’a pas de ménage « en cours », voir DemoDatesTest).
        self::mockTime('2027-03-10 12:00:00 Europe/Paris');
        $this->seed();
        $missions = $this->em->getRepository(CleaningRequest::class);
        self::assertNotEmpty($missions->findBy(['status' => CleaningRequest::STATUS_COMPLETED]));
        self::assertNotEmpty($missions->findBy(['status' => CleaningRequest::STATUS_AWAITING_VALIDATION]));
        self::assertNotEmpty($missions->findBy(['status' => CleaningRequest::STATUS_PENDING]));
        self::assertGreaterThan(20, $this->em->getRepository(MissionPhoto::class)->count([]));
        self::assertGreaterThan(50, $this->em->getRepository(MissionChecklistItem::class)->count([]));
        self::assertSame(1, $this->em->getRepository(Incident::class)->count(['status' => Incident::STATUS_OPEN]));
        self::assertSame(4, $this->em->getRepository(Devis::class)->count([]), 'brouillon, envoyé sans réponse, accepté, bientôt expiré');
        self::assertTrue($this->em->find(Vitrine::class, Vitrine::SINGLE_ID)?->isPubliee());
        self::assertSame(DemoDataSeeder::NOM_FICTIF, $this->em->find(CompanySettings::class, CompanySettings::SINGLE_ID)?->getName());
        self::assertSame('Indian/Reunion', $this->em->getRepository(Sector::class)->findOneBy(['name' => 'la reunion'])?->getTimezone());

        // Missions du jour pour Léa : une terminée, une en cours, une à faire.
        $lea = $this->em->getRepository(User::class)->findOneBy(['email' => DemoDataSeeder::CLEANER_EMAIL]);
        $jour = $missions->findBy(['assignedCleaner' => $lea, 'scheduledDate' => new \DateTime('2027-03-10')]);
        self::assertGreaterThanOrEqual(3, \count($jour));
        self::assertNotEmpty(array_filter($jour, fn (CleaningRequest $m) => null !== $m->getStartedAt() && CleaningRequest::STATUS_VALIDATED === $m->getStatus()), 'une mission en cours');

        // Camille voit « Votre logement est prêt » pour un seul ménage, avec ses photos.
        $camille = $this->em->getRepository(User::class)->findOneBy(['email' => DemoDataSeeder::OWNER_EMAIL]);
        $prets = static::getContainer()->get(OwnerReady::class)->prets($camille);
        self::assertCount(1, array_filter($prets, fn (array $p) => $p['ouvrir']));
        self::assertNotNull($prets[0]['photo']);

        // Toutes les adresses restent fictives.
        foreach ($this->em->getRepository(User::class)->findAll() as $u) {
            self::assertStringEndsWith('.test', (string) $u->getEmail());
        }
    }

    public function testEntrerEnUnClicDansChaqueRole(): void
    {
        $this->seed();
        $this->activerDemo();
        $this->client->request('GET', '/login');
        self::assertSelectorExists('[data-demo-roles]');
        self::assertSame('noindex, nofollow, noarchive', $this->client->getResponse()->headers->get('X-Robots-Tag'));

        $this->client->request('POST', '/demo/entrer/agent', ['_token' => 'faux']);
        self::assertNotSame(302, $this->client->getResponse()->getStatusCode(), 'jeton obligatoire');

        foreach (['admin' => 'ROLE_ADMIN', 'proprietaire' => 'ROLE_OWNER', 'agent' => 'ROLE_CLEANER'] as $role => $attendu) {
            $this->client->request('POST', '/demo/entrer/'.$role, ['_token' => $this->csrf('demo_entrer')]);
            self::assertResponseRedirects('/dashboard');
            $token = static::getContainer()->get('security.token_storage')->getToken();
            self::assertContains($attendu, $token?->getUser()?->getRoles() ?? []);
            $this->logout();
        }

        $this->client->request('GET', '/robots.txt');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Disallow: /', (string) $this->client->getResponse()->getContent());
    }

    public function testUnVisiteurNePeutPasBloquerLaDemo(): void
    {
        $this->seed();
        $this->activerDemo();
        $admin = $this->em->getRepository(User::class)->findOneBy(['email' => DemoDataSeeder::ADMIN_EMAIL]);
        $camille = $this->em->getRepository(User::class)->findOneBy(['email' => DemoDataSeeder::OWNER_EMAIL]);
        $this->login($admin);

        // Comptes de démo : ni désactivation, ni suppression, ni modification.
        $this->client->request('POST', '/admin/users/'.$camille->getId().'/toggle', ['_token' => $this->csrf('toggle'.$camille->getId())]);
        self::assertResponseRedirects('/admin/users');
        self::assertTrue($this->reload($camille)->isActive());
        $this->client->request('POST', '/admin/users/'.$camille->getId().'/delete', ['_token' => $this->csrf('delete'.$camille->getId())]);
        self::assertNotNull($this->reload($camille));
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'sert à tous les visiteurs');

        // Un compte créé par le visiteur reste modifiable.
        $autre = $this->createUser('ROLE_OWNER', ['email' => 'visiteur@exemple.test']);
        $this->client->request('POST', '/admin/users/'.$autre->getId().'/toggle', ['_token' => $this->csrf('toggle'.$autre->getId())]);
        self::assertFalse($this->reload($autre)->isActive());

        // Photos de fin envoyées par un visiteur : refusées avec une explication, rien n'est enregistré.
        $lea = $this->em->getRepository(User::class)->findOneBy(['email' => DemoDataSeeder::CLEANER_EMAIL]);
        $mission = $this->em->getRepository(CleaningRequest::class)->findOneBy(['assignedCleaner' => $lea, 'status' => CleaningRequest::STATUS_VALIDATED]);
        $avant = $this->em->getRepository(MissionPhoto::class)->count([]);
        $this->logout();
        $this->login($lea);
        $fichier = tempnam(sys_get_temp_dir(), 'demo').'.jpg';
        imagejpeg(imagecreatetruecolor(20, 20), $fichier);
        $this->client->request('POST', '/cleaner/mission/'.$mission->getId().'/photos', ['client_id' => 'abcdef0123456789', 'room' => 'Séjour'], [
            'photo' => new \Symfony\Component\HttpFoundation\File\UploadedFile($fichier, 'photo.jpg', 'image/jpeg', null, true),
        ]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(DemoGuardSubscriber::MESSAGE_FICHIER, json_decode((string) $this->client->getResponse()->getContent(), true)['message'] ?? null);
        self::assertSame($avant, $this->em->getRepository(MissionPhoto::class)->count([]));
        @unlink($fichier);
        $this->logout();

        // Mot de passe oublié : refusé, aucun e-mail.
        $this->client->request('GET', '/mot-de-passe/oublie');
        $this->client->request('POST', '/mot-de-passe/oublie', ['email' => DemoDataSeeder::ADMIN_EMAIL]);
        self::assertResponseRedirects('/login');
        self::assertEmailCount(0);
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', DemoGuardSubscriber::MESSAGE_MDP);
    }
}
