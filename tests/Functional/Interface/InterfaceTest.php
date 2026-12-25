<?php

namespace App\Tests\Functional\Interface;

use App\Tests\Support\AppWebTestCase;
use App\Tests\Support\ServedCss;

/** Lot 2 : système de design, navigation des trois espaces, messages, connexion. */
final class InterfaceTest extends AppWebTestCase
{
    /** @return list<string> */
    private static function templates(): array
    {
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(\dirname(__DIR__, 3).'/templates'));
        $files = [];
        foreach ($it as $f) {
            if ($f->isFile() && str_ends_with($f->getFilename(), '.twig')) {
                $files[] = $f->getPathname();
            }
        }

        return $files;
    }

    public function testNoExternalFontScriptOrStylesheet(): void
    {
        foreach (self::templates() as $f) {
            $twig = (string) file_get_contents($f);
            self::assertDoesNotMatchRegularExpression('#<(link|script|img)[^>]+(href|src)="(https?:)?//#i', $twig, $f);
            self::assertStringNotContainsString('fonts.googleapis', $twig, $f);
            self::assertStringNotContainsString('cdnjs', $twig, $f);
        }
        self::assertDoesNotMatchRegularExpression('#url\(["\']?(https?:)?//#i', ServedCss::read());
        foreach (['Fraunces.woff', 'Mulish.woff', 'OFL-Fraunces.txt', 'OFL-Mulish.txt'] as $font) {
            self::assertFileExists(\dirname(__DIR__, 3).'/assets/fonts/'.$font);
        }
    }

    public function testEveryIconUsedExists(): void
    {
        $css = ServedCss::read();
        $root = \dirname(__DIR__, 3);
        foreach (self::templates() as $f) {
            $twig = (string) file_get_contents($f);
            preg_match_all("/icon\\('([a-z0-9-]+)'/", $twig, $m);
            foreach ($m[1] as $name) {
                self::assertFileExists($root.'/assets/icons/'.$name.'.svg', $f);
            }
            preg_match_all('/\bfa-(?!solid|regular|brands)([a-z0-9-]+)/', $twig, $m);
            foreach ($m[1] as $name) {
                self::assertStringContainsString('.fa-'.$name.' {', $css, 'icône ancienne sans dessin : fa-'.$name.' ('.$f.')');
            }
        }
    }

    public function testAgentNavigation(): void
    {
        $this->login($this->createUser('ROLE_CLEANER'));
        $crawler = $this->client->request('GET', '/cleaner');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('body.espace-agent');
        self::assertCount(4, $crawler->filter('.nav-bas a:not([href="#volet-menu"])'), '4 destinations + « Menu »');
        self::assertCount(1, $crawler->filter('.nav-bas a[href="#volet-menu"]'));
        self::assertSame('page', $crawler->filter('.nav-bas a[aria-current]')->attr('aria-current'));
        self::assertSelectorExists('#volet-menu');
        self::assertSelectorExists('button[aria-controls="cloche"]');
        self::assertStringNotContainsString('Connecté', $crawler->filter('#volet-menu')->text());
        self::assertSelectorNotExists('a[href="/admin"]');
    }

    public function testOwnerNavigation(): void
    {
        $this->login($this->createUser('ROLE_OWNER'));
        $crawler = $this->client->request('GET', '/owner');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('body.espace-proprio');
        self::assertGreaterThanOrEqual(4, $crawler->filter('.nav-bas a')->count());
        self::assertSelectorNotExists('a[href="/admin/secteurs"]');
    }

    public function testAdminNavigationScrollsAndKeepsLogoutVisible(): void
    {
        $this->login($this->createUser('ROLE_ADMIN'));
        $crawler = $this->client->request('GET', '/admin');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('body.espace-admin');
        self::assertCount(1, $crawler->filter('.menu a[href="/admin/secteurs"]'));
        // « Se déconnecter » : formulaire POST protégé, hors de la liste qui défile.
        $logout = $crawler->filter('#volet-menu .volet__bas form.logout-form');
        self::assertCount(1, $logout);
        self::assertSame('post', strtolower((string) $logout->attr('method')));
        self::assertCount(1, $logout->filter('input[name="_csrf_token"]'));
        self::assertCount(0, $crawler->filter('#volet-menu .volet__liste form.logout-form'));
        self::assertMatchesRegularExpression('/\.volet__liste\s*\{[^}]*overflow-y:\s*auto/', ServedCss::read());
    }

    public function testMessagesSuccessLeavesByItselfErrorStays(): void
    {
        $this->login($this->createUser('ROLE_ADMIN'));
        $crawler = $this->client->request('GET', '/admin/secteurs');
        $this->client->submit($crawler->filter('form[name="sector"]')->form(['sector[name]' => 'Secteur Test', 'sector[timezone]' => 'Europe/Paris']));
        $ok = $this->client->followRedirect()->filter('.msg');
        self::assertCount(1, $ok);
        self::assertSame('status', $ok->attr('role'), 'lue par les lecteurs d\'écran');
        self::assertSame('auto', $ok->attr('data-message'), 'disparaît seule');

        $crawler = $this->client->request('GET', '/admin/secteurs');
        $this->client->submit($crawler->filter('form[name="sector"]')->form(['sector[name]' => 'secteur test', 'sector[timezone]' => 'Europe/Paris']));
        $ko = $this->client->followRedirect()->filter('.msg');
        self::assertCount(1, $ko);
        self::assertSame('alert', $ko->attr('role'));
        self::assertSame('garde', $ko->attr('data-message'), 'une erreur reste jusqu\'à ce qu\'on la ferme');
        self::assertCount(1, $ko->filter('[data-message-fermer]'));
        // Dans le contenu, jamais par-dessus la barre du bas ou la cloche.
        self::assertCount(1, $this->client->getCrawler()->filter('main#contenu .messages .msg'));
    }

    public function testLoginPageKeepsSecurityAndFirstConnectionSentence(): void
    {
        $crawler = $this->client->request('GET', '/login');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('input[name="_csrf_token"]'));
        self::assertCount(1, $crawler->filter('input[name="_username"][autocomplete="username"]'));
        self::assertCount(1, $crawler->filter('input[name="_password"][autocomplete="current-password"]'));
        self::assertStringContainsString('Première connexion ? Ouvrez le lien d’activation reçu par e-mail.', $crawler->text());
        self::assertStringNotContainsString('Voir la première connexion', $crawler->text());
        self::assertCount(1, $crawler->filter('.btn--principal'), 'un seul bouton principal');
    }

    public function testEmptyStateStyleDependsOnRole(): void
    {
        $this->login($this->createUser('ROLE_CLEANER'));
        $this->client->request('GET', '/cleaner/history');
        self::assertSelectorExists('.vide--arche');
        $this->logout();
        $this->login($this->createUser('ROLE_OWNER'));
        $this->client->request('GET', '/owner/properties');
        self::assertSelectorExists('.vide--sobre');
    }
}
