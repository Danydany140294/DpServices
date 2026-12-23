<?php

namespace App\Tests\Functional;

use App\Entity\CleaningRequest;
use App\Tests\Support\AppWebTestCase;

/** Session 3, point 20 : barre de recherche du haut utile pour l'admin, absente pour l'agent et le propriétaire. */
final class AdminSearchTest extends AppWebTestCase
{
    public function testAdminFindsPropertiesRequestsAndUsers(): void
    {
        $owner = $this->createUser('ROLE_OWNER', ['lastname' => 'Garrigue']);
        $p = $this->createProperty($owner, ['name' => 'Mas des Cigales']);
        $m = $this->createMission($p, null, CleaningRequest::STATUS_PENDING, new \DateTime('+4 days'));
        $this->createProperty($owner, ['name' => 'Autre logement']);
        $this->login($this->createUser('ROLE_ADMIN'));

        $crawler = $this->client->request('GET', '/admin');
        self::assertCount(1, $crawler->filter('.topbar-search input[name="q"][form="topbar-search-form"]'));
        self::assertSame('/admin/search', $crawler->filter('form#topbar-search-form')->attr('action'));

        $crawler = $this->client->request('GET', '/admin/search?q=cigales');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-search="property"]'));
        self::assertStringContainsString('Mas des Cigales', $crawler->filter('[data-search="property"]')->text());
        self::assertCount(1, $crawler->filter('[data-search="request"] a[href$="#mission-'.$m->getId().'"]'), 'demande du logement trouvée, avec un lien');

        $crawler = $this->client->request('GET', '/admin/search?q=garrig');
        self::assertCount(1, $crawler->filter('[data-search="user"]'));
    }

    public function testWildcardsAreLiteral(): void
    {
        $this->createProperty($this->createUser('ROLE_OWNER'), ['name' => 'Studio Soleil']);
        $this->login($this->createUser('ROLE_ADMIN'));
        $crawler = $this->client->request('GET', '/admin/search?q=%25');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('[data-search]'), '« % » ne doit pas tout renvoyer');
        $crawler = $this->client->request('GET', '/admin/search?q=a');
        self::assertStringContainsString('au moins 2 caractères', $crawler->filter('body')->text());
    }

    public function testNoSearchBarForOwnerAndAgent(): void
    {
        foreach (['ROLE_OWNER' => '/owner', 'ROLE_CLEANER' => '/cleaner'] as $role => $home) {
            $this->login($this->createUser($role));
            $crawler = $this->client->request('GET', $home);
            self::assertCount(0, $crawler->filter('.topbar-search'), $role);
            $this->client->request('GET', '/admin/search?q=test');
            self::assertResponseStatusCodeSame(403);
        }
    }
}
