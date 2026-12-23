<?php

namespace App\Tests\Functional\Security;

use App\Tests\Support\AppWebTestCase;
use Doctrine\ORM\EntityManagerInterface;

/** Session 4, point B11 : lien « Voir la démonstration » sur la connexion du vrai site, seulement si DEMO_URL est réglée. */
final class DemoLinkTest extends AppWebTestCase
{
    private function loginPage(?string $demoUrl, string $demoMode = '0'): \Symfony\Component\DomCrawler\Crawler
    {
        foreach (['DEMO_URL' => $demoUrl, 'DEMO_MODE' => $demoMode] as $k => $v) {
            if (null === $v) {
                unset($_SERVER[$k], $_ENV[$k]);
            } else {
                $_SERVER[$k] = $_ENV[$k] = $v;
            }
        }
        self::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);

        return $this->client->request('GET', '/login');
    }

    protected function tearDown(): void
    {
        unset($_SERVER['DEMO_URL'], $_ENV['DEMO_URL']);
        $_SERVER['DEMO_MODE'] = $_ENV['DEMO_MODE'] = '0';
        self::ensureKernelShutdown();
        parent::tearDown();
    }

    public function testLinkShownWhenSet(): void
    {
        $crawler = $this->loginPage('https://demo.exemple.test');
        self::assertResponseIsSuccessful();
        $link = $crawler->filter('a[data-demo-link]');
        self::assertCount(1, $link);
        self::assertSame('https://demo.exemple.test', $link->attr('href'));
        self::assertStringContainsString('Voir la démonstration', $link->text());
    }

    public function testNoLinkWhenEmptyOrMissing(): void
    {
        self::assertCount(0, $this->loginPage('')->filter('[data-demo-link]'));
        self::assertCount(0, $this->loginPage(null)->filter('[data-demo-link]'));
    }

    public function testUnsafeValueIgnored(): void
    {
        self::assertCount(0, $this->loginPage('javascript:alert(1)')->filter('[data-demo-link]'));
        self::assertCount(0, $this->loginPage('demo.exemple.test')->filter('[data-demo-link]'));
    }

    public function testNotShownOnTheDemoItself(): void
    {
        self::assertCount(0, $this->loginPage('https://demo.exemple.test', '1')->filter('[data-demo-link]'));
    }
}
