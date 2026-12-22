<?php

namespace App\Tests\Functional\Security;

use App\Tests\Support\AppWebTestCase;

/** Point B19 : déconnexion en POST avec jeton CSRF ; tous les boutons sont des formulaires. */
final class LogoutTest extends AppWebTestCase
{
    private function stillLoggedIn(): bool
    {
        $this->client->request('GET', '/owner');

        return 200 === $this->client->getResponse()->getStatusCode();
    }

    public function testGetOrMissingTokenDoesNotLogOut(): void
    {
        $this->login($this->createUser('ROLE_OWNER'));
        $this->client->request('GET', '/logout');
        self::assertTrue($this->stillLoggedIn(), 'Un lien GET ne déconnecte plus');
        $this->client->request('POST', '/logout', ['_csrf_token' => 'faux'], [], ['HTTP_ORIGIN' => 'http://localhost']);
        self::assertTrue($this->stillLoggedIn(), 'Jeton faux : pas de déconnexion');
        $this->client->request('POST', '/logout', ['_csrf_token' => $this->csrf('logout')], [], ['HTTP_ORIGIN' => 'https://site-malveillant.example', 'HTTP_REFERER' => 'https://site-malveillant.example/piege']);
        self::assertTrue($this->stillLoggedIn(), 'Autre origine : pas de déconnexion');
        $this->client->request('POST', '/logout', ['_csrf_token' => 'faux']);
        self::assertTrue($this->stillLoggedIn(), 'Jeton faux : pas de déconnexion');
    }

    public function testPostWithTokenLogsOut(): void
    {
        $this->login($this->createUser('ROLE_OWNER'));
        $this->logout();
        self::assertResponseRedirects('/login');
        self::assertFalse($this->stillLoggedIn());
    }

    public function testEveryLogoutControlIsAPostForm(): void
    {
        foreach (['ROLE_ADMIN' => '/admin', 'ROLE_OWNER' => '/owner', 'ROLE_CLEANER' => '/cleaner/profile'] as $role => $url) {
            $this->login($this->createUser($role));
            $crawler = $this->client->request('GET', $url);
            self::assertResponseIsSuccessful();
            self::assertCount(0, $crawler->filter('a[href="/logout"]'), $role.' : plus aucun lien GET');
            self::assertGreaterThanOrEqual(1, $crawler->filter('form[action="/logout"][method="post"] input[name="_csrf_token"]')->count(), $role);
            $this->logout();
        }
    }
}
