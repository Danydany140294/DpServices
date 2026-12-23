<?php

namespace App\Tests\Functional\Mission;

use App\Entity\CleaningRequest;
use App\Tests\Support\AppWebTestCase;

/** Session 3, point 17 : après une action dans une liste, on revient sur le même onglet, le même filtre et la même page. */
final class ListStateAfterActionTest extends AppWebTestCase
{
    public function testAdminCancelKeepsTabFilterAndPage(): void
    {
        $owner = $this->createUser('ROLE_OWNER');
        $p = $this->createProperty($owner);
        $missions = [];
        for ($i = 1; $i <= 14; ++$i) {
            $missions[] = $this->createMission($p, null, CleaningRequest::STATUS_PENDING, new \DateTime(sprintf('+%d days', $i)));
        }
        $this->login($this->createUser('ROLE_ADMIN'));
        $crawler = $this->client->request('GET', '/admin/requests?tab=a-venir&status=PENDING&page=2');
        $form = $crawler->filter('form[action$="/cancel"]')->first();
        self::assertCount(1, $form);
        $back = $form->filter('input[name="_back"]')->attr('value');
        parse_str((string) $back, $q);
        self::assertSame(['tab' => 'a-venir', 'status' => 'PENDING', 'page' => '2'], array_intersect_key($q, array_flip(['tab', 'status', 'page'])));

        $id = $missions[12]->getId();
        $this->client->request('POST', '/admin/requests/'.$id.'/cancel', ['_token' => $this->csrf('cancel'.$id), '_back' => $back]);
        $location = (string) $this->client->getResponse()->headers->get('Location');
        self::assertStringStartsWith('/admin/requests?', $location);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $got);
        self::assertSame('a-venir', $got['tab'] ?? null);
        self::assertSame('PENDING', $got['status'] ?? null);
        self::assertSame('2', $got['page'] ?? null);
    }

    public function testBackParamCannotInjectOtherParameters(): void
    {
        $m = $this->createMission($this->createProperty($this->createUser('ROLE_OWNER')), null, CleaningRequest::STATUS_PENDING, new \DateTime('+3 days'));
        $this->login($this->createUser('ROLE_ADMIN'));
        $this->client->request('POST', '/admin/requests/'.$m->getId().'/cancel', ['_token' => $this->csrf('cancel'.$m->getId()), '_back' => 'tab=passees&evil=1&_target=https://exemple.invalid']);
        $location = (string) $this->client->getResponse()->headers->get('Location');
        self::assertSame('/admin/requests?tab=passees', $location);
    }

    public function testValidateReturnsToSameTab(): void
    {
        $agent = $this->createUser('ROLE_CLEANER');
        $m = $this->createMission($this->createProperty($this->createUser('ROLE_OWNER')), $agent, CleaningRequest::STATUS_PENDING, new \DateTime('+2 days'));
        $this->login($this->createUser('ROLE_ADMIN'));
        $crawler = $this->client->request('GET', '/admin/requests?tab=a-traiter');
        $href = (string) $crawler->filter('a[href*="/'.$m->getId().'/validate"]')->attr('href');

        $crawler = $this->client->request('GET', $href);
        self::assertStringContainsString('tab=a-traiter', (string) $crawler->filter('a.back-link')->attr('href'), '« Retour aux demandes » ramène au même onglet');
        $this->client->submit($crawler->filter('form.form-card__body')->form());
        $location = (string) $this->client->getResponse()->headers->get('Location');
        parse_str((string) parse_url($location, PHP_URL_QUERY), $got);
        self::assertSame('a-traiter', $got['tab'] ?? null);
        self::assertArrayNotHasKey('page', $got, 'la page est recalculée pour montrer la demande');
    }

    public function testOwnerCancelKeepsTab(): void
    {
        $owner = $this->createUser('ROLE_OWNER');
        $m = $this->createMission($this->createProperty($owner), null, CleaningRequest::STATUS_PENDING, new \DateTime('+5 days'));
        $this->login($owner);
        $crawler = $this->client->request('GET', '/owner/requests?tab=a-venir');
        $back = $crawler->filter('form[action$="/cancel"] input[name="_back"]')->attr('value');
        $this->client->request('POST', '/owner/requests/'.$m->getId().'/cancel', ['_token' => $this->csrf('owner_cancel'.$m->getId()), '_back' => $back]);
        $location = (string) $this->client->getResponse()->headers->get('Location');
        self::assertStringStartsWith('/owner/requests?', $location);
        self::assertStringContainsString('tab=a-venir', $location);
    }
}
