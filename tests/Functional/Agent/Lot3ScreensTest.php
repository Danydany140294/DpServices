<?php

namespace App\Tests\Functional\Agent;

use App\Entity\CleaningRequest;
use App\Entity\CompanySettings;
use App\Tests\Support\AppWebTestCase;

/**
 * LOT 3 : règles visibles sur les écrans de l'agent et de l'admin.
 * « Appeler » = DP Services (Paramètres), jamais le propriétaire ; pas de numéro, pas de bouton.
 * Codes masqués par défaut ; équipements listés ; contrôle admin avant de valider la fin.
 */
final class Lot3ScreensTest extends AppWebTestCase
{
    private function mission(array $propertyData = []): array
    {
        $agent = $this->createUser('ROLE_CLEANER');
        $owner = $this->createUser('ROLE_OWNER');
        $owner->setPhone('06 00 00 00 99');
        $p = $this->createProperty($owner, $propertyData);
        $m = $this->createMission($p, $agent, CleaningRequest::STATUS_VALIDATED, new \DateTime('today'));

        return [$m, $agent];
    }

    public function testHomeShowsChecklistProgressOfCurrentMission(): void
    {
        $service = $this->createService();
        $service->setChecklistTemplate("Cuisine : Sol\nSalle de bain : Douche");
        $agent = $this->createUser('ROLE_CLEANER');
        $m = $this->createMission($this->createProperty($this->createUser('ROLE_OWNER')), $agent, CleaningRequest::STATUS_VALIDATED, new \DateTime('today'), $service);
        $this->login($agent);
        $crawler = $this->client->request('GET', '/cleaner');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('0 / 2 tâches', $crawler->filter('[data-mission-id="'.$m->getId().'"]')->text());
    }

    public function testCallButtonUsesCompanyPhoneNeverTheOwner(): void
    {
        $settings = new CompanySettings();
        $settings->setPhone('06 00 00 00 07');
        $this->em->persist($settings);
        [$m, $agent] = $this->mission();
        $this->login($agent);
        $crawler = $this->client->request('GET', '/cleaner/mission/'.$m->getId());
        $tel = $crawler->filter('a[href^="tel:"]');
        self::assertCount(1, $tel);
        self::assertSame('tel:0600000007', $tel->attr('href'));
        self::assertStringNotContainsString('0600000099', (string) $this->client->getResponse()->getContent(), 'jamais le numéro du propriétaire');
    }

    public function testNoPhoneInSettingsMeansNoCallButton(): void
    {
        [$m, $agent] = $this->mission();
        $this->login($agent);
        $crawler = $this->client->request('GET', '/cleaner/mission/'.$m->getId());
        self::assertCount(0, $crawler->filter('a[href^="tel:"]'));
    }

    public function testCodesAreHiddenByDefaultAndEquipmentIsListed(): void
    {
        [$m, $agent] = $this->mission();
        $p = $m->getProperty();
        $p->setAccessCodesEncrypted(static::getContainer()->get(\App\Service\Property\AccessCodeCipher::class)->encrypt('Boîte 4821B'));
        $p->setEquipment("Aspirateur\n\nLave-linge\n");
        $this->em->flush();
        $this->login($agent);
        $crawler = $this->client->request('GET', '/cleaner/mission/'.$m->getId());
        $valeur = $crawler->filter('[data-code] [data-valeur]');
        self::assertCount(1, $valeur);
        self::assertNotNull($valeur->attr('hidden'), 'code masqué tant que l\'agent ne demande pas à le voir');
        self::assertSame(['Aspirateur', 'Lave-linge'], $crawler->filter('.agent-equipements li')->each(fn ($n) => trim($n->text())));
        self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));
    }

    public function testUsefulStepOpensByItself(): void
    {
        [$m, $agent] = $this->mission();
        $this->login($agent);
        $crawler = $this->client->request('GET', '/cleaner/mission/'.$m->getId());
        self::assertStringContainsString('1. Y aller', $crawler->filter('details[data-etape][open]')->text());
        $this->client->request('POST', '/cleaner/'.$m->getId().'/start', ['_token' => $this->csrf('cleaner_start'.$m->getId())]);
        $crawler = $this->client->request('GET', '/cleaner/mission/'.$m->getId());
        self::assertStringContainsString('4. Ménage', $crawler->filter('details[data-etape][open]')->text(), 'mission commencée : étape « Ménage »');
    }

    public function testAdminControlShowsReasonChecklistAndPhotos(): void
    {
        [$m, $agent] = $this->mission();
        $this->login($agent);
        $this->client->request('POST', '/cleaner/'.$m->getId().'/complete', ['_token' => $this->csrf('cleaner_complete'.$m->getId()), 'finish_reason' => 'no_access', 'finish_note' => 'Chambre fermée à clé']);
        self::assertSame(CleaningRequest::STATUS_AWAITING_VALIDATION, $this->reload($m)->getStatus());

        $this->login($this->createUser('ROLE_ADMIN'));
        $crawler = $this->client->request('GET', '/admin/requests');
        self::assertCount(1, $crawler->filter('a[href="/admin/requests/'.$m->getId().'/controle"]'));
        $crawler = $this->client->request('GET', '/admin/requests/'.$m->getId().'/controle');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Pièce fermée ou inaccessible', $crawler->text());
        self::assertStringContainsString('Chambre fermée à clé', $crawler->text());
        self::assertStringContainsString('Photos de fin (0 / 3)', $crawler->text());
        self::assertCount(1, $crawler->filter('form[action="/admin/requests/'.$m->getId().'/complete"]'), 'valider la fin');
        self::assertCount(1, $crawler->filter('form[action="/admin/requests/'.$m->getId().'/reject-completion"]'), 'renvoyer');
    }

    public function testBellAndMessagesOfferMarkAllRead(): void
    {
        [, $agent] = $this->mission();
        $this->createNotification($agent);
        $this->login($agent);
        $crawler = $this->client->request('GET', '/cleaner/messages');
        self::assertCount(2, $crawler->filter('form[action="/notifications/read-all"]'), 'dans la cloche et dans Messages');
    }

    public function testAgentBottomBarHasProblemTab(): void
    {
        [$m, $agent] = $this->mission();
        $this->login($agent);
        $crawler = $this->client->request('GET', '/cleaner/probleme');
        self::assertResponseIsSuccessful();
        self::assertSame('page', $crawler->filter('.nav-bas a[href="/cleaner/probleme"]')->attr('aria-current'));
        self::assertCount(\count(\App\Entity\Incident::TYPES), $crawler->filter('input[type="radio"][name="incident[type]"]'), 'mêmes types d\'incident qu\'avant');
    }
}
