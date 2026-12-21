<?php

namespace App\Tests\Functional\Security;

use App\Tests\Support\AppWebTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class DevisAccessTest extends AppWebTestCase
{
    public static function nonAdminRoles(): iterable
    {
        yield 'propriétaire' => ['ROLE_OWNER'];
        yield 'agent' => ['ROLE_CLEANER'];
    }

    #[DataProvider('nonAdminRoles')]
    public function testNonAdminCannotReadDevis(string $role): void
    {
        $devis = $this->createDevis($this->createLead());
        $this->login($this->createUser($role));

        $this->client->request('GET', '/acquisition/devis/apercu/'.$devis->getId());
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', '/acquisition/devis/pdf/'.$devis->getId());
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', '/acquisition/devis/nouveau/'.$devis->getLead()->getId());
        self::assertResponseStatusCodeSame(403);
    }

    #[DataProvider('nonAdminRoles')]
    public function testNonAdminCannotChangeDevisStatus(string $role): void
    {
        $devis = $this->createDevis($lead = $this->createLead());
        $this->login($this->createUser($role));

        $this->client->request('POST', '/acquisition/devis/refuser/'.$devis->getId());
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/acquisition/devis/envoyer/'.$devis->getId());
        self::assertResponseStatusCodeSame(403);
        self::assertSame('NEW', $this->reload($lead)->getStatus());
    }

    public function testAdminCanReadDevis(): void
    {
        $devis = $this->createDevis($this->createLead());
        $this->login($this->createUser('ROLE_ADMIN'));
        $this->client->request('GET', '/acquisition/devis/apercu/'.$devis->getId());
        self::assertResponseIsSuccessful();
    }
}
