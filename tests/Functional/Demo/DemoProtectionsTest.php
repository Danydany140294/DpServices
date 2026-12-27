<?php

namespace App\Tests\Functional\Demo;

use App\Command\DemoResetCommand;
use App\Controller\HomeController;
use App\Entity\CleaningService;
use App\Entity\CompanySettings;
use App\Entity\Lead;
use App\Entity\Property;
use App\Entity\Sector;
use App\Entity\TarifPrestation;
use App\Entity\User;
use App\Entity\Vitrine;
use App\EventSubscriber\DemoGuardSubscriber;
use App\Service\AppMode;
use App\Service\Demo\DemoDataSeeder;
use App\Service\Demo\DemoSite;
use App\Tests\Support\AppWebTestCase;
use Doctrine\DBAL\Connection;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Lot 11, partie 5 : en démonstration, les réglages se consultent sans s'enregistrer, aucune coordonnée du
 * formulaire public n'est gardée, les envois répétés sont freinés et une remise à zéro ne casse pas une visite.
 */
final class DemoProtectionsTest extends AppWebTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        static::getContainer()->get('cache.demo_limiter_test')->clear();
        static::getContainer()->get('cache.vitrine_limiter_test')->clear();
        $c = static::getContainer();
        $t = new CommandTester(new DemoResetCommand(new AppMode(true, true), $c->get(Connection::class), $c->get(DemoDataSeeder::class), 'mot-de-passe-demo', 'test', ''));
        self::assertSame(0, $t->execute([]), $t->getDisplay());
        $this->em->clear();
        (new \ReflectionProperty(DemoSite::class, 'actif'))->setValue($c->get(DemoSite::class), true);
    }

    private function admin(): User
    {
        $admin = $this->em->getRepository(User::class)->findOneBy(['email' => DemoDataSeeder::ADMIN_EMAIL]);
        self::assertInstanceOf(User::class, $admin);

        return $admin;
    }

    public function testReglagesTarifsSecteursPrestationsImportEtSuppressionSeConsultentSansSEnregistrer(): void
    {
        $this->login($this->admin());
        $nom = (string) $this->em->find(CompanySettings::class, CompanySettings::SINGLE_ID)?->getName();
        $tarif = $this->em->getRepository(TarifPrestation::class)->findOneBy(['actif' => true]);
        $secteur = $this->em->getRepository(Sector::class)->findOneBy([]);
        $service = $this->em->getRepository(CleaningService::class)->findOneBy([]);
        $logement = $this->em->getRepository(Property::class)->findOneBy([]);
        self::assertNotNull($tarif);
        self::assertNotNull($secteur);
        self::assertNotNull($service);
        self::assertNotNull($logement);

        foreach (['/admin/parametres', '/admin/vitrine', '/admin/secteurs', '/admin/tarifs/nouveau', '/admin/services/new', '/acquisition/import-file'] as $page) {
            $this->client->request('GET', $page);
            self::assertResponseIsSuccessful($page);
            self::assertSelectorExists('[data-demo-lecture]', $page);
        }
        $this->client->request('GET', '/admin/users');
        self::assertSelectorNotExists('[data-demo-lecture]', 'les autres pages restent normales');

        $envois = [
            ['/admin/parametres', '/admin/parametres'],
            ['/admin/vitrine', '/admin/vitrine'],
            ['/admin/vitrine/paire/retirer', '/admin/vitrine'],
            ['/admin/parametres/photos', '/admin/parametres'],
            ['/admin/tarifs/'.$tarif->getId().'/activer', '/admin/tarifs'],
            ['/admin/tarifs/'.$tarif->getId().'/modifier', '/admin/tarifs/'.$tarif->getId().'/modifier'],
            ['/admin/secteurs', '/admin/secteurs'],
            ['/admin/secteurs/'.$secteur->getId().'/supprimer', '/admin/secteurs'],
            ['/admin/services/'.$service->getId().'/delete', '/admin/services'],
            ['/admin/services/new', '/admin/services/new'],
            ['/admin/properties/'.$logement->getId().'/delete', '/admin/properties'],
            ['/acquisition/import-file/confirmer', '/acquisition/import-file'],
        ];
        foreach ($envois as [$url, $retour]) {
            $this->client->request('POST', $url, ['_token' => 'quelconque', 'name' => 'Effacé', 'nom' => 'Effacé', 'publiee' => '0']);
            self::assertResponseRedirects($retour, null, $url);
        }
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'rien n’y est enregistré');

        $this->em->clear();
        self::assertSame($nom, $this->em->find(CompanySettings::class, CompanySettings::SINGLE_ID)?->getName());
        self::assertTrue($this->em->find(TarifPrestation::class, $tarif->getId())?->isActif());
        self::assertNotNull($this->em->find(Sector::class, $secteur->getId()));
        self::assertNotNull($this->em->find(CleaningService::class, $service->getId()));
        self::assertNotNull($this->em->find(Property::class, $logement->getId()));
        self::assertTrue((bool) $this->em->find(Vitrine::class, Vitrine::SINGLE_ID)?->isPubliee());
    }

    public function testLeFormulairePublicNeGardeAucuneCoordonneeEnDemo(): void
    {
        $c = $this->em->find(CompanySettings::class, CompanySettings::SINGLE_ID);
        $c?->setSiret('000 000 000 00000');
        $this->em->flush();
        $zone = (string) $this->em->find(Vitrine::class, Vitrine::SINGLE_ID)?->getZoneCodesPostaux();
        $cp = str_pad(substr((string) preg_replace('/\D/', '', $zone) ?: '34000', 0, 5), 5, '0');

        $crawler = $this->client->request('GET', '/?cp='.$cp);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-demo-coordonnees]');
        $token = $crawler->filter('form.vt-form input[name="_token"]')->attr('value');
        $avant = $this->em->getRepository(Lead::class)->count([]);
        $this->client->request('POST', '/devis', ['_token' => $token, 't' => (string) (time() - 10), 'cp' => $cp, 'nom' => 'Vraie Personne',
            'telephone' => '06 12 34 56 78', 'email' => 'vraie.personne@exemple.test', 'besoin' => 'J’habite au 3 rue Réelle.', 'accord' => '1', 'site_web' => '']);
        self::assertResponseRedirects('/#devis');

        $this->em->clear();
        self::assertSame($avant + 1, $this->em->getRepository(Lead::class)->count([]));
        $lead = $this->em->getRepository(Lead::class)->findOneBy([], ['id' => 'DESC']);
        self::assertSame(HomeController::NOM_DEMO, $lead?->getCompanyName());
        self::assertNull($lead?->getEmail());
        self::assertNull($lead?->getPhone());
        self::assertStringNotContainsString('Réelle', (string) $lead?->getNotes());
        self::assertStringNotContainsString('Vraie', (string) $this->em->getConnection()->fetchOne('SELECT string_agg(message, \' \') FROM notification'));
    }

    public function testEnvoisRepetesFreines(): void
    {
        $this->login($this->admin());
        $limite = static::getContainer()->get('limiter.demo_envois_ip')->create('127.0.0.1');
        $limite->consume(120);
        $this->client->request('POST', '/notifications/read-all', [], [], ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseStatusCodeSame(429);
        self::assertSame(DemoGuardSubscriber::MESSAGE_TROP, json_decode((string) $this->client->getResponse()->getContent(), true)['message'] ?? null);
        $this->client->request('POST', '/notifications/read-all', [], [], ['HTTP_REFERER' => 'https://ailleurs.example/piege']);
        self::assertResponseRedirects('/login', null, 'jamais renvoyé vers une adresse extérieure');
    }

    public function testImportEtPurgeDesEssaisRefusesSurLaBaseDeDemo(): void
    {
        $avant = $this->em->getRepository(\App\Entity\CleaningRequest::class)->count([]);
        $app = new \Symfony\Bundle\FrameworkBundle\Console\Application(static::$kernel);
        foreach ([['app:transfert:purger-essais', ['--appliquer' => true]], ['app:transfert:importer', ['dossier' => sys_get_temp_dir(), '--appliquer' => true]]] as [$nom, $args]) {
            $t = new CommandTester($app->find($nom));
            self::assertSame(1, $t->execute($args, ['interactive' => false]), $nom);
            self::assertStringContainsString('démonstration', $t->getDisplay());
        }
        self::assertSame($avant, $this->em->getRepository(\App\Entity\CleaningRequest::class)->count([]));
    }

    public function testUneRemiseAZeroRenvoieAuChoixDuRoleAvecUnMessage(): void
    {
        $this->client->request('GET', '/login');
        $this->client->request('POST', '/demo/entrer/admin', ['_token' => $this->csrf('demo_entrer')]);
        self::assertResponseRedirects('/dashboard');
        $this->client->request('GET', '/admin');
        self::assertResponseIsSuccessful();

        // Remise à zéro pendant la visite : le compte admin de démo est recréé (nouvelle date de création).
        $this->em->getConnection()->executeStatement('UPDATE "user" SET created_at = created_at + INTERVAL \'1 hour\' WHERE email = ?', [DemoDataSeeder::ADMIN_EMAIL]);
        $this->client->request('GET', '/admin/requests');
        self::assertResponseRedirects('/login');
        $this->client->followRedirect();
        self::assertSelectorTextContains('[data-demo-remise]', 'remise à zéro');
        self::assertNull(static::getContainer()->get('security.token_storage')->getToken(), 'session fermée');

        // Après un nouveau choix de rôle, la visite reprend normalement.
        $this->client->request('POST', '/demo/entrer/admin', ['_token' => $this->csrf('demo_entrer')]);
        $this->client->request('GET', '/admin/requests');
        self::assertResponseIsSuccessful();

        // Téléphone de l'agent : réponse JSON 401 (sa file d'attente est gardée).
        $this->em->getConnection()->executeStatement('UPDATE "user" SET created_at = created_at + INTERVAL \'1 hour\' WHERE email = ?', [DemoDataSeeder::ADMIN_EMAIL]);
        $this->client->request('POST', '/notifications/read-all', [], [], ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseStatusCodeSame(401);
    }

    /** LOT 12 : message court avec une croix ; fermé, il n’est plus envoyé ; le rappel est près des formulaires. */
    public function testMessageDeLaDemoCourtFermableEtRappelPresDesFormulaires(): void
    {
        $this->login($this->admin());
        $crawler = $this->client->request('GET', '/admin');
        self::assertSelectorTextSame('[data-demo-bandeau] .bandeau-mode__long', 'Démo : données fictives, remises à zéro toutes les 6 h.');
        // LOT 12 (A4) : texte court affiché sous 480 px (une ligne), caché aux lecteurs d’écran qui lisent le texte complet.
        self::assertSelectorTextSame('[data-demo-bandeau] .bandeau-mode__court', 'Démo : données fictives');
        self::assertSame('true', $crawler->filter('[data-demo-bandeau] .bandeau-mode__court')->attr('aria-hidden'));
        self::assertSame('Fermer le message de démonstration', $crawler->filter('[data-demo-bandeau-fermer]')->attr('aria-label'));
        self::assertSame('button', $crawler->filter('[data-demo-bandeau-fermer]')->attr('type'));

        $this->client->getCookieJar()->set(new Cookie('dp_demo_bandeau', 'ferme'));
        foreach (['/admin', '/admin/properties', '/admin/users/new'] as $page) {
            $this->client->request('GET', $page);
            self::assertResponseIsSuccessful($page);
            self::assertSelectorNotExists('[data-demo-bandeau]', $page);
        }
        // Rappel des coordonnées : création de compte, puis nouveau prospect.
        self::assertSelectorExists('form [data-demo-coordonnees]');
        $this->client->request('GET', '/acquisition/leads/new');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('form [data-demo-coordonnees]');
    }
}
