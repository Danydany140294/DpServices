<?php

namespace App\Tests\Functional\Interface;

use App\Entity\CompanySettings;
use App\Service\Company\CompanySettingsProvider;
use App\Service\Site\SitePhotoLibrary;
use App\Tests\Support\AppWebTestCase;
use App\Twig\SiteExtension;

/** Lot 2 : pages 403, 404 et 500 dans le style de chaque espace, même base de données coupée. */
final class ErrorPagesTest extends AppWebTestCase
{
    private function render(string $template, int $code): \Symfony\Component\DomCrawler\Crawler
    {
        $html = static::getContainer()->get(\Twig\Environment::class)->render($template, ['status_code' => $code, 'status_text' => 'x', 'exception' => new \RuntimeException('secret-interne')]);
        self::assertStringNotContainsString('secret-interne', $html);

        return new \Symfony\Component\DomCrawler\Crawler($html);
    }

    public function testVisitorGetsArchStyle(): void
    {
        $c = $this->render('@Twig/Exception/error404.html.twig', 404);
        self::assertCount(1, $c->filter('.erreur-page--arche'));
        self::assertStringContainsString('Page introuvable', $c->filter('h1')->text());
        self::assertCount(1, $c->filter('.btn--principal'));
        self::assertCount(1, $this->render('@Twig/Exception/error.html.twig', 500)->filter('.erreur-page--arche'));
    }

    public function testAgentGetsArchAndOwnerAndAdminGetSoberStyle(): void
    {
        foreach (['ROLE_CLEANER' => 'arche', 'ROLE_OWNER' => 'sobre', 'ROLE_ADMIN' => 'sobre'] as $role => $style) {
            $this->login($this->createUser($role));
            $this->client->request('GET', '/login'); // ouvre la session : le rôle est connu des gabarits
            $c = $this->render('@Twig/Exception/error403.html.twig', 403);
            self::assertCount(1, $c->filter('.erreur-page--'.$style), $role);
            self::assertStringContainsString('Accès réservé', $c->filter('h1')->text());
            $this->logout();
        }
    }

    public function testRealForbiddenResponseIsA403(): void
    {
        $this->login($this->createUser('ROLE_OWNER'));
        $this->client->request('GET', '/admin/secteurs');
        self::assertResponseStatusCodeSame(403);
    }

    public function testContactOnlyWhenPhoneOrEmailIsFilled(): void
    {
        $settings = new CompanySettings();
        $settings->setPhone('');
        $settings->setEmail('');
        $provider = $this->createStub(CompanySettingsProvider::class);
        $provider->method('get')->willReturn($settings);
        $ext = new SiteExtension(static::getContainer()->get(SitePhotoLibrary::class), $provider);
        self::assertNull($ext->contact());

        $settings->setEmail('contact@example.test');
        self::assertSame('mailto:contact@example.test', $ext->contact()['href']);
        $settings->setPhone('06 00 00 00 00');
        self::assertSame('tel:0600000000', $ext->contact()['href']);
    }

    public function testErrorPageStillRendersWhenDatabaseIsDown(): void
    {
        $provider = $this->createStub(CompanySettingsProvider::class);
        $provider->method('get')->willThrowException(new \RuntimeException('base coupée'));
        $ext = new SiteExtension(static::getContainer()->get(SitePhotoLibrary::class), $provider);
        self::assertNull($ext->contact(), 'pas de contact, mais pas d\'erreur non plus');
    }
}
