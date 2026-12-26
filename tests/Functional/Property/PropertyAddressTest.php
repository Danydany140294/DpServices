<?php

namespace App\Tests\Functional\Property;

use App\Entity\CleaningRequest;
use App\Entity\Property;
use App\Tests\Support\AppWebTestCase;

/** Session 3, point 1 : adresse du logement saisie par l'admin, montrée à l'agent, signalée si absente. */
final class PropertyAddressTest extends AppWebTestCase
{
    public function testAdminCreatesAndEditsAddress(): void
    {
        $admin = $this->createUser('ROLE_ADMIN');
        $owner = $this->createUser('ROLE_OWNER');
        $this->login($admin);

        $crawler = $this->client->request('GET', '/admin/properties/new');
        $form = $crawler->filter('form[name="property"]')->form();
        $form['property[name]'] = 'Mas des Oliviers';
        $form['property[city]'] = 'Nîmes';
        $form['property[address]'] = '12 chemin Fictif, 30000 Nîmes';
        $form['property[color]'] = '#039be5';
        $form['property[owner]'] = (string) $owner->getId();
        $this->client->submit($form);
        self::assertResponseRedirects('/admin/properties');

        $p = $this->em->getRepository(Property::class)->findOneBy(['name' => 'Mas des Oliviers']);
        self::assertSame('12 chemin Fictif, 30000 Nîmes', $p->getAddress());

        $crawler = $this->client->request('GET', '/admin/properties/'.$p->getId().'/edit');
        $form = $crawler->filter('form[name="property"]')->form();
        self::assertSame('12 chemin Fictif, 30000 Nîmes', $form['property[address]']->getValue());
        $form['property[address]'] = '14 chemin Fictif, 30000 Nîmes';
        $this->client->submit($form);
        self::assertSame('14 chemin Fictif, 30000 Nîmes', $this->reload($p)->getAddress());
    }

    public function testAgentSeesAddressAndItineraryOnEachMissionOfTheDay(): void
    {
        $owner = $this->createUser('ROLE_OWNER');
        $agent = $this->createUser('ROLE_CLEANER');
        $p = $this->createProperty($owner, ['address' => '3 rue Imaginaire, 34000 Montpellier']);
        $this->createMission($p, $agent, CleaningRequest::STATUS_VALIDATED, new \DateTime('today'));
        $this->login($agent);
        $crawler = $this->client->request('GET', '/cleaner');
        self::assertResponseIsSuccessful();
        // LOT 3 : la mission du jour (carte « maintenant ») porte l'adresse et le lien Itinéraire.
        $rows = $crawler->filter('[data-mission-id]');
        self::assertCount(1, $rows);
        self::assertStringContainsString('3 rue Imaginaire, 34000 Montpellier', $rows->text());
        self::assertCount(1, $rows->filter('a[href^="https://www.google.com/maps/search/?api=1&query="]'), 'lien Itinéraire sur la ligne');
    }

    public function testAdminIsWarnedAboutPropertiesWithoutAddress(): void
    {
        $admin = $this->createUser('ROLE_ADMIN');
        $owner = $this->createUser('ROLE_OWNER');
        $p = $this->createProperty($owner, ['name' => 'Studio Sans Adresse']);
        $p->setAddress(null);
        $this->createProperty($owner, ['name' => 'Studio Avec Adresse']);
        $this->em->flush();
        $this->login($admin);

        $crawler = $this->client->request('GET', '/admin/properties');
        $row = $crawler->filter('.fiche')->reduce(fn ($tr) => str_contains($tr->text(), 'Studio Sans Adresse'));
        self::assertStringContainsString('Adresse manquante', $row->text());
        $row = $crawler->filter('.fiche')->reduce(fn ($tr) => str_contains($tr->text(), 'Studio Avec Adresse'));
        self::assertStringNotContainsString('Adresse manquante', $row->text());

        $crawler = $this->client->request('GET', '/admin');
        self::assertStringContainsString('logement sans adresse', $crawler->filter('.dash-todo')->text());
    }
}
