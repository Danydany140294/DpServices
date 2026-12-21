<?php

namespace App\Tests\Functional;

use App\Tests\Support\AppWebTestCase;

final class SmokeTest extends AppWebTestCase
{
    public function testLoginPageIsPublic(): void
    {
        $this->client->request('GET', '/login');
        self::assertResponseIsSuccessful();
    }

    public function testAdminDashboardLoads(): void
    {
        $this->login($this->createUser('ROLE_ADMIN'));
        $this->client->request('GET', '/admin');
        self::assertResponseIsSuccessful();
    }

    public function testCsrfHelperProducesValidToken(): void
    {
        $admin = $this->createUser('ROLE_ADMIN');
        $owner = $this->createUser('ROLE_OWNER');
        $mission = $this->createMission($this->createProperty($owner));
        $this->login($admin);
        $this->client->request('POST', '/admin/requests/'.$mission->getId().'/cancel', ['_token' => $this->csrf('cancel'.$mission->getId())]);
        self::assertResponseRedirects();
        self::assertSame('CANCELLED', $this->reload($mission)->getStatus());
    }
}
