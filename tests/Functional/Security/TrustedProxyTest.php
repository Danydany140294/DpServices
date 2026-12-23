<?php

namespace App\Tests\Functional\Security;

use App\Tests\Support\AppWebTestCase;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Session 4, point B9 : derrière le proxy HTTPS du serveur, placé dans un AUTRE
 * conteneur et qui joint l'application par le pont Docker (adresse 172.x),
 * TRUSTED_PROXIES=private_ranges doit faire reconnaître HTTPS (cookie Secure,
 * HSTS, protection CSRF par l'en-tête Origin) et la vraie IP du visiteur
 * (utilisée par la limite de tentatives de connexion).
 */
final class TrustedProxyTest extends AppWebTestCase
{
    private const PROXY = '172.18.0.7'; // adresse vue par PHP : passerelle du réseau Docker
    private const PASSWORD = 'bon-mot-de-passe-123';

    /** @return array<string, string> */
    private function behindProxy(string $visitorIp): array
    {
        return [
            'REMOTE_ADDR' => self::PROXY,
            'HTTP_X_FORWARDED_FOR' => $visitorIp,
            'HTTP_X_FORWARDED_PROTO' => 'https',
            'HTTP_X_FORWARDED_PORT' => '443',
            'HTTP_HOST' => 'demo.exemple.test',
            'HTTP_ORIGIN' => 'https://demo.exemple.test',
            // Comme un vrai navigateur en https (sinon le client de test ajoute un Referer en http).
            'HTTP_REFERER' => 'https://demo.exemple.test/login',
        ];
    }

    private function reboot(string $trustedProxies): void
    {
        $_SERVER['TRUSTED_PROXIES'] = $_ENV['TRUSTED_PROXIES'] = $trustedProxies;
        // La liste des proxies est statique (Request) : on repart de zéro, comme un vrai démarrage.
        Request::setTrustedProxies([], Request::getTrustedHeaderSet());
        self::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        static::getContainer()->get('cache.rate_limiter')->clear();
    }

    protected function tearDown(): void
    {
        $_SERVER['TRUSTED_PROXIES'] = $_ENV['TRUSTED_PROXIES'] = '';
        Request::setTrustedProxies([], Request::getTrustedHeaderSet());
        self::ensureKernelShutdown();
        parent::tearDown();
    }

    private function admin(string $email): void
    {
        $user = $this->createUser('ROLE_ADMIN', ['email' => $email]);
        $user->setPassword(static::getContainer()->get('security.user_password_hasher')->hashPassword($user, self::PASSWORD));
        $this->em->flush();
    }

    private function postLogin(string $email, string $password, string $ip): string
    {
        $this->client->request('POST', '/login', ['_username' => $email, '_password' => $password, '_csrf_token' => 'csrf-token'], [], $this->behindProxy($ip));

        return (string) $this->client->getResponse()->headers->get('Location');
    }

    public function testHttpsAndVisitorIpRecognisedWithPrivateRanges(): void
    {
        $this->reboot('private_ranges');
        $this->client->request('GET', '/login', [], [], $this->behindProxy('203.0.113.50'));
        self::assertResponseIsSuccessful();
        self::assertTrue($this->client->getRequest()->isSecure());
        self::assertSame('203.0.113.50', $this->client->getRequest()->getClientIp());
        self::assertStringContainsString('max-age=', (string) $this->client->getResponse()->headers->get('Strict-Transport-Security'), 'HTTPS reconnu (HSTS envoyé)');

        // Cookie Secure : « auto » s'appuie sur isSecure() (vérifié plus haut). Le stockage
        // de session des tests ne pose pas l'attribut : contrôle réel par curl en B12.
        self::assertSame('auto', static::getContainer()->getParameter('session.storage.options')['cookie_secure']);

        // Connexion réussie (protection CSRF par l'en-tête Origin en https).
        $this->admin('proxy-ok@example.test');
        $location = $this->postLogin('proxy-ok@example.test', self::PASSWORD, '203.0.113.50');
        self::assertStringNotContainsString('/login', $location, 'connexion acceptée (CSRF par Origin https)');
    }

    public function testLoginLimitTargetsTheVisitorNotTheProxy(): void
    {
        $this->reboot('private_ranges');
        $this->admin('proxy-admin@example.test');
        for ($i = 0; $i < 6; ++$i) {
            $this->postLogin('proxy-admin@example.test', 'mauvais', '203.0.113.50');
        }
        // Même avec le bon mot de passe, le visiteur fautif reste bloqué.
        self::assertStringContainsString('/login', $this->postLogin('proxy-admin@example.test', self::PASSWORD, '203.0.113.50'));
        $this->client->request('GET', '/login', [], [], $this->behindProxy('203.0.113.50'));
        self::assertStringContainsString('tentatives', (string) $this->client->getResponse()->getContent(), 'le visiteur fautif est bloqué');

        // Une fausse adresse ajoutée par le visiteur dans X-Forwarded-For ne change pas son IP.
        $this->client->request('GET', '/login', [], [], ['HTTP_X_FORWARDED_FOR' => '1.2.3.4, 203.0.113.50'] + $this->behindProxy('203.0.113.50'));
        self::assertSame('203.0.113.50', $this->client->getRequest()->getClientIp());

        // Un autre visiteur, passé par le même proxy, n'est pas bloqué.
        $this->client->getCookieJar()->clear();
        self::assertStringNotContainsString('/login', $this->postLogin('proxy-admin@example.test', self::PASSWORD, '198.51.100.20'));
    }

    public function testWithoutTrustedProxiesForwardedHeadersAreIgnored(): void
    {
        $this->reboot('');
        $this->client->request('GET', '/login', [], [], $this->behindProxy('203.0.113.50'));
        self::assertNull($this->client->getResponse()->headers->get('Strict-Transport-Security'));
        self::assertSame(self::PROXY, $this->client->getRequest()->getClientIp(), 'en-têtes d\'un proxy non déclaré ignorés');

        // Conséquence : la page est vue en http alors que le navigateur est en https,
        // la protection CSRF refuse la connexion. D'où TRUSTED_PROXIES obligatoire derrière le proxy.
        $this->admin('proxy-admin2@example.test');
        self::assertStringContainsString('/login', $this->postLogin('proxy-admin2@example.test', self::PASSWORD, '203.0.113.50'));
    }
}
