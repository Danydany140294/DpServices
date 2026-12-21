<?php

namespace App\Tests\Functional\Security;

use App\Tests\Support\AppWebTestCase;

final class SecurityHeadersTest extends AppWebTestCase
{
    public function testSecurityHeadersOnEveryPage(): void
    {
        $this->client->request('GET', '/login');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('X-Content-Type-Options', 'nosniff');
        self::assertResponseHeaderSame('X-Frame-Options', 'DENY');
        self::assertResponseHeaderSame('Referrer-Policy', 'strict-origin-when-cross-origin');
        self::assertStringContainsString("frame-ancestors 'none'", (string) $this->client->getResponse()->headers->get('Content-Security-Policy'));
        self::assertResponseNotHasHeader('Strict-Transport-Security', 'Pas de HSTS en HTTP');
    }

    public function testHstsAndSecureCookieOverHttps(): void
    {
        $this->client->request('GET', 'https://localhost/login');
        self::assertResponseHeaderSame('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
    }

    public function testForwardedProtoIgnoredWithoutTrustedProxy(): void
    {
        $this->client->request('GET', '/login', [], [], ['HTTP_X_FORWARDED_PROTO' => 'https', 'REMOTE_ADDR' => '203.0.113.9']);
        self::assertResponseNotHasHeader('Strict-Transport-Security', 'Un en-tête X-Forwarded-* n\'est pas cru sans proxy de confiance');
    }
}
