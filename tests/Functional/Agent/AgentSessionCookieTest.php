<?php

namespace App\Tests\Functional\Agent;

use App\Tests\Support\AppWebTestCase;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * LOT 9.5 a : l'agent reste connecté 12 h sans activité, même application fermée (cookie de session de 12 h,
 * renouvelé à chaque passage). Propriétaire et admin : inchangés (cookie effacé à la fermeture).
 * Déconnexion et compte désactivé coupent l'accès tout de suite.
 */
final class AgentSessionCookieTest extends AppWebTestCase
{
    public function testAgentSessionCookieLasts12Hours(): void
    {
        $this->login($this->createUser('ROLE_CLEANER'));
        $this->client->request('GET', '/cleaner');
        self::assertResponseIsSuccessful();
        $cookie = $this->cookieDeSession();
        self::assertNotNull($cookie, 'Cookie de session envoyé : '.implode(',', array_map(fn ($k) => $k->getName(), $this->client->getResponse()->headers->getCookies())));
        $reste = $cookie->getExpiresTime() - time();
        self::assertGreaterThan(11 * 3600, $reste);
        self::assertLessThanOrEqual(12 * 3600 + 5, $reste);
        self::assertTrue($cookie->isHttpOnly());
        self::assertSame(Cookie::SAMESITE_LAX, $cookie->getSameSite());
    }

    public function testOwnerAndAdminUnchanged(): void
    {
        foreach (['ROLE_OWNER' => '/owner', 'ROLE_ADMIN' => '/dashboard'] as $role => $url) {
            $this->client->getCookieJar()->clear();
            $this->login($this->createUser($role));
            $this->client->request('GET', $url);
            $cookie = $this->cookieDeSession();
            self::assertTrue(null === $cookie || 0 === $cookie->getExpiresTime(), $role.' : cookie de session effacé à la fermeture, comme avant.');
        }
    }

    public function testLogoutCutsAccessAtOnce(): void
    {
        $agent = $this->createUser('ROLE_CLEANER');
        $this->login($agent);
        $this->client->request('GET', '/cleaner');
        $this->logout();
        $this->client->request('GET', '/cleaner');
        self::assertResponseRedirects();
        self::assertStringContainsString('/login', (string) $this->client->getResponse()->headers->get('Location'));
    }

    public function testDeactivatedAgentCutAtNextRequestDespiteLongCookie(): void
    {
        $autre = $this->createUser('ROLE_CLEANER');
        $this->login($autre);
        $this->client->request('GET', '/cleaner');
        self::assertResponseIsSuccessful();
        $autre->setActive(false);
        $this->em->flush();
        $this->client->request('GET', '/cleaner');
        self::assertResponseRedirects();
    }

    private function cookieDeSession(): ?Cookie
    {
        foreach ($this->client->getResponse()->headers->getCookies() as $c) {
            if (str_starts_with($c->getName(), 'PHPSESS') || 'MOCKSESSID' === $c->getName()) {
                return $c;
            }
        }

        return null;
    }
}
