<?php

namespace App\Tests\Functional\Demo;

use App\Command\DemoResetCommand;
use App\Entity\Property;
use App\Entity\User;
use App\Service\AppMode;
use App\Service\Demo\DemoDataSeeder;
use App\Tests\Support\AppWebTestCase;
use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Session 4, point B8 : la nouvelle démo accepte les mêmes identifiants que
 * l'ancienne (admin, proprietaire1 à 3, menage1 et 2), sur un domaine réglable
 * (DEMO_EMAIL_DOMAIN) ; le mot de passe ne vient que de l'environnement.
 */
final class DemoAccountsTest extends AppWebTestCase
{
    private function reset(string $domain, string $password = 'mot-de-passe-demo'): CommandTester
    {
        $c = static::getContainer();
        $t = new CommandTester(new DemoResetCommand(new AppMode(true, true), $c->get(Connection::class), $c->get(DemoDataSeeder::class), $password, 'test', $domain));
        $t->execute([]);

        return $t;
    }

    public function testSameIdentifiersAsTheOldDemoOnTheConfiguredDomain(): void
    {
        $t = $this->reset('exemple-demo.test');
        self::assertSame(0, $t->getStatusCode(), $t->getDisplay());
        $this->em->clear();
        $expected = [
            'admin@exemple-demo.test' => 'ROLE_ADMIN',
            'proprietaire1@exemple-demo.test' => 'ROLE_OWNER',
            'proprietaire2@exemple-demo.test' => 'ROLE_OWNER',
            'proprietaire3@exemple-demo.test' => 'ROLE_OWNER',
            'menage1@exemple-demo.test' => 'ROLE_CLEANER',
            'menage2@exemple-demo.test' => 'ROLE_CLEANER',
            // Partie 4 : agente du secteur La Réunion (fuseau Indian/Reunion).
            'menage3@exemple-demo.test' => 'ROLE_CLEANER',
        ];
        $hasher = static::getContainer()->get('security.user_password_hasher');
        foreach ($expected as $email => $role) {
            $u = $this->em->getRepository(User::class)->findOneBy(['email' => $email]);
            self::assertNotNull($u, $email);
            self::assertContains($role, $u->getRoles());
            self::assertTrue($hasher->isPasswordValid($u, 'mot-de-passe-demo'));
            if ('ROLE_OWNER' === $role) {
                self::assertNotEmpty($this->em->getRepository(Property::class)->findBy(['owner' => $u]), $email.' a au moins un logement');
            }
        }
        self::assertCount(7, $this->em->getRepository(User::class)->findAll());
    }

    public function testDefaultDomainIsReservedAndInvalidDomainRefused(): void
    {
        self::assertSame(0, $this->reset('')->getStatusCode());
        $this->em->clear();
        self::assertNotNull($this->em->getRepository(User::class)->findOneBy(['email' => 'proprietaire1@demo.test']));

        $bad = $this->reset('pas un domaine');
        self::assertSame(1, $bad->getStatusCode());
        self::assertStringContainsString('DEMO_EMAIL_DOMAIN', $bad->getDisplay());
    }

    public function testRealLoginWithTheOldIdentifiers(): void
    {
        $this->reset('exemple-demo.test', 'mot-de-passe-demo-de-test');
        $this->em->clear();
        $crawler = $this->client->request('GET', '/login');
        $form = $crawler->filter('form')->form();
        $form['_username'] = 'menage1@exemple-demo.test';
        $form['_password'] = 'mot-de-passe-demo-de-test';
        $this->client->submit($form);
        self::assertResponseRedirects();
        self::assertStringNotContainsString('/login', (string) $this->client->getResponse()->headers->get('Location'));
    }

    public function testSeederContainsNoPassword(): void
    {
        $source = (string) file_get_contents(\dirname(__DIR__, 3).'/src/Service/Demo/DemoDataSeeder.php');
        self::assertDoesNotMatchRegularExpression('/hashPassword\(\$u, \'/', $source, 'aucun mot de passe écrit en dur');
    }
}
