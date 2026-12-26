<?php

namespace App\Tests\Functional\Guide;

use App\Entity\User;
use App\Tests\Support\AppWebTestCase;

/**
 * LOT 9.3 c et 9.4 b : guide d'installation public, carte « Bien démarrer » par rôle,
 * masquable (jeton CSRF), puis retrouvée depuis le menu ou le profil.
 */
final class BienDemarrerTest extends AppWebTestCase
{
    public function testInstallGuideIsPublicAndHasBothPhones(): void
    {
        $crawler = $this->client->request('GET', '/installer');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('#iphone'));
        self::assertCount(1, $crawler->filter('#android'));
        self::assertStringContainsString('Sur l’écran d’accueil', $crawler->filter('#iphone')->text());
    }

    /** @return iterable<string, array{0: string, 1: string, 2: string}> */
    public static function roles(): iterable
    {
        yield 'agent' => ['ROLE_CLEANER', '/cleaner', 'Glissez «'];
        yield 'propriétaire' => ['ROLE_OWNER', '/owner', 'Demandez un ménage'];
        yield 'admin' => ['ROLE_ADMIN', '/admin', 'Créez les comptes'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('roles')]
    public function testCardPerRoleCanBeHiddenAndShownAgain(string $role, string $accueil, string $etape): void
    {
        $user = $this->createUser($role);
        $this->login($user);

        $crawler = $this->client->request('GET', $accueil);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-bien-demarrer]'));
        self::assertStringContainsString($etape, $crawler->filter('[data-bien-demarrer]')->text());
        self::assertCount(0, $crawler->filter('.m-guide'), 'Rien à réafficher tant que la carte est visible.');

        $this->client->submit($crawler->filter('[data-bien-demarrer] form')->form());
        self::assertResponseRedirects();
        $crawler = $this->client->request('GET', $accueil);
        self::assertCount(0, $crawler->filter('[data-bien-demarrer]'), 'Carte masquée.');
        self::assertCount(1, $crawler->filter('.m-guide'), 'Retrouvable dans le menu, sous le nom.');

        $this->client->submit($crawler->filter('.m-guide')->form());
        self::assertResponseRedirects();
        $crawler = $this->client->request('GET', $accueil);
        self::assertCount(1, $crawler->filter('[data-bien-demarrer]'), 'Carte de retour.');
    }

    public function testHideRefusedWithoutValidToken(): void
    {
        $user = $this->createUser('ROLE_OWNER');
        $this->login($user);
        $this->client->request('POST', '/bien-demarrer/masquer', ['_token' => 'faux']);
        self::assertResponseRedirects();
        $frais = $this->reload($user);
        self::assertInstanceOf(User::class, $frais);
        self::assertFalse($frais->isGuideMasque());
    }

    public function testAnonymousCannotHide(): void
    {
        $this->client->request('POST', '/bien-demarrer/masquer', ['_token' => 'x']);
        self::assertResponseRedirects();
        self::assertStringContainsString('/login', (string) $this->client->getResponse()->headers->get('Location'));
    }

    public function testAgentProfileOffersToShowCardAgain(): void
    {
        $agent = $this->createUser('ROLE_CLEANER');
        $agent->setGuideMasque(true);
        $this->em->flush();
        $this->login($agent);
        $crawler = $this->client->request('GET', '/cleaner/profile');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('.card form[action$="/bien-demarrer/afficher"]'), 'Dans la carte du profil (en plus du menu).');
    }
}
