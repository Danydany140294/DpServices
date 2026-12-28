<?php

namespace App\Tests\Functional\Demo;

use App\Command\DemoResetCommand;
use App\Entity\CleaningRequest;
use App\Entity\Lead;
use App\Entity\User;
use App\Service\AppMode;
use App\Service\Demo\DemoDataSeeder;
use App\Service\GooglePlacesService;
use App\Tests\Support\AppWebTestCase;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Décisions 1 et 2 : remise à zéro réservée à la démo, données inventées,
 * statistiques fictives uniquement en démo, services externes simulés.
 */
final class DemoModeTest extends AppWebTestCase
{
    private function command(bool $demo, string $password = 'mot-de-passe-demo'): CommandTester
    {
        $c = static::getContainer();

        return new CommandTester(new DemoResetCommand(new AppMode($demo, $demo), $c->get(Connection::class), $c->get(DemoDataSeeder::class), $password, 'test', ''));
    }

    public function testResetRefusesWithoutDemoModeAndTouchesNothing(): void
    {
        $owner = $this->createUser('ROLE_OWNER');
        // Commande réelle du conteneur : DEMO_MODE=0 en test.
        $tester = new CommandTester((new Application(self::$kernel))->find('app:demo:reset'));
        self::assertSame(1, $tester->execute([]));
        self::assertStringContainsString('DEMO_MODE', $tester->getDisplay());
        self::assertNotNull($this->reload($owner), 'Aucune donnée effacée');

        self::assertSame(1, $this->command(false)->execute([]));
        self::assertNotNull($this->reload($owner));
    }

    public function testResetRefusesWeakDemoPassword(): void
    {
        $owner = $this->createUser('ROLE_OWNER');
        self::assertSame(1, $this->command(true, 'court')->execute([]));
        self::assertNotNull($this->reload($owner));
    }

    public function testResetReplacesEverythingWithInventedData(): void
    {
        $real = $this->createUser('ROLE_OWNER', ['email' => 'vrai-client@example.test']);
        $tester = $this->command(true);
        self::assertSame(0, $tester->execute([]), $tester->getDisplay());
        $this->em->clear();

        self::assertNull($this->em->getRepository(User::class)->findOneBy(['email' => 'vrai-client@example.test']));
        $users = $this->em->getRepository(User::class)->findAll();
        self::assertCount(7, $users);
        foreach ($users as $u) {
            self::assertStringEndsWith('.test', $u->getEmail(), 'Domaine réservé, jamais une vraie adresse');
            self::assertStringStartsWith('063998', $u->getPhone(), 'Plage de numéros fictifs');
        }
        $admin = $this->em->getRepository(User::class)->findOneBy(['email' => DemoDataSeeder::ADMIN_EMAIL]);
        $hasher = static::getContainer()->get('security.user_password_hasher');
        self::assertTrue($hasher->isPasswordValid($admin, 'mot-de-passe-demo'));
        self::assertGreaterThan(20, count($this->em->getRepository(CleaningRequest::class)->findAll()));
        self::assertNotEmpty($this->em->getRepository(CleaningRequest::class)->findBy(['status' => CleaningRequest::STATUS_AWAITING_VALIDATION]));
        self::assertGreaterThan(0, count($this->em->getRepository(Lead::class)->findAll()));

        // Secteurs au format des formulaires (montpellier, nimes) : sinon la première
        // modification d'un logement ou d'un agent effaçait le secteur sans le dire.
        foreach ($users as $u) {
            self::assertContains($u->getSector(), [null, 'montpellier', 'nimes', 'la reunion'], (string) $u->getEmail());
        }
        foreach ($this->em->getRepository(\App\Entity\Property::class)->findAll() as $p) {
            self::assertContains($p->getSector(), ['montpellier', 'nimes', 'la reunion'], (string) $p->getName());
        }

        // Deuxième passage : même résultat, pas d'accumulation.
        $again = $this->command(true);
        self::assertSame(0, $again->execute([]), $again->getDisplay());
        $this->em->clear();
        self::assertCount(7, $this->em->getRepository(User::class)->findAll());

        unset($real);
    }

    public function testFakeStatisticsOnlyInDemo(): void
    {
        $this->login($this->createUser('ROLE_ADMIN'));
        // Q1 : l'ancien tableau de bord mène à l'accueil, qui ne montre que les vrais chiffres (jamais inventés).
        $this->client->request('GET', '/acquisition/dashboard');
        self::assertResponseRedirects('/acquisition', 301);
        $this->client->request('GET', '/acquisition');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.aq-chiffre b', '0');
    }

    public function testProspectSearchIsSimulatedWithoutExternalCall(): void
    {
        // Le client HTTP de test lève une exception à tout appel réel.
        $results = static::getContainer()->get(GooglePlacesService::class)->searchPlaces('conciergerie airbnb', 'Montpellier');
        self::assertNotEmpty($results);
        self::assertStringContainsString('(exemple)', $results[0]['name']);
    }
}
