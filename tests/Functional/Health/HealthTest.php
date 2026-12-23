<?php

namespace App\Tests\Functional\Health;

use App\Service\Health\HealthChecker;
use App\Tests\Support\AppWebTestCase;

/** Session 4, point B7 : /health pour la surveillance externe. */
final class HealthTest extends AppWebTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        static::getContainer()->get('cache.health_limiter_test')->clear();
    }

    public function testOkWhenAppAndDatabaseWork(): void
    {
        $this->client->request('GET', '/health');
        self::assertResponseStatusCodeSame(200);
        $response = $this->client->getResponse();
        self::assertSame('OK', $response->getContent());
        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        self::assertNull($response->headers->get('Set-Cookie'), 'aucune session ouverte');
        self::assertNull($response->headers->get('X-Debug-Token'));
    }

    public function testServiceUnavailableWithoutDatabaseAndNoTechnicalDetail(): void
    {
        static::getContainer()->set(HealthChecker::class, new class extends HealthChecker {
            public function __construct()
            {
            }

            public function databaseOk(): bool
            {
                return false;
            }
        });
        $this->client->request('GET', '/health');
        self::assertResponseStatusCodeSame(503);
        self::assertSame('KO', $this->client->getResponse()->getContent());
    }

    public function testRealDatabaseFailureGives503(): void
    {
        $checker = new HealthChecker(\Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_pgsql', 'host' => '127.0.0.1', 'port' => 1, 'user' => 'x', 'password' => 'x', 'dbname' => 'x']));
        self::assertFalse($checker->databaseOk());
        self::assertTrue(static::getContainer()->get(HealthChecker::class)->databaseOk());
    }

    public function testRateLimited(): void
    {
        $this->client->disableReboot(); // même conteneur, donc même compteur, pour toutes les requêtes
        $codes = [];
        for ($i = 0; $i < 65; ++$i) {
            $this->client->request('GET', '/health');
            $codes[] = $this->client->getResponse()->getStatusCode();
        }
        self::assertContains(429, $codes);
        self::assertSame(200, $codes[0]);
        self::assertSame('Trop de requêtes', $this->client->getResponse()->getContent());
    }

    public function testOnlyGet(): void
    {
        $this->client->request('POST', '/health');
        self::assertResponseStatusCodeSame(405);
    }
}
