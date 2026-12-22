<?php

namespace App\Tests\Functional;

use App\Tests\Support\AppWebTestCase;
use Symfony\Component\Dotenv\Dotenv;

/** Point D21 : simulation active par défaut ; bandeau discret pour l'admin. */
final class SimulationDefaultTest extends AppWebTestCase
{
    public function testDefaultEnvEnablesSimulation(): void
    {
        $values = (new Dotenv())->parse((string) file_get_contents(__DIR__.'/../../.env'));
        self::assertSame('1', $values['EXTERNAL_SIMULATION'] ?? null);
        self::assertSame('0', $values['DEMO_MODE'] ?? null);
    }

    public function testBannerShownToAdminOnly(): void
    {
        $this->login($this->createUser('ROLE_ADMIN'));
        $this->client->request('GET', '/admin');
        self::assertSelectorTextContains('.simulation-banner', 'Mode simulation');

        $this->login($this->createUser('ROLE_OWNER'));
        $this->client->request('GET', '/owner');
        self::assertSelectorNotExists('.simulation-banner');
    }

    public function testDeployScriptWarnsWhenVariableMissing(): void
    {
        self::assertStringContainsString("grep -Eq '^EXTERNAL_SIMULATION='", (string) file_get_contents(__DIR__.'/../../bin/ops/deploy.sh'));
    }
}
