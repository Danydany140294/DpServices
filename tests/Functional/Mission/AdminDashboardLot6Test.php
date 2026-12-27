<?php

namespace App\Tests\Functional\Mission;

use App\Entity\CleaningRequest;
use App\Entity\Sector;
use App\Tests\Support\AppWebTestCase;

/**
 * LOT 6 : tableau de bord. « Aujourd'hui » selon le fuseau du logement, ligne « maintenant »,
 * agent libre proposé (règle expliquée), revérification des chevauchements par le serveur.
 */
final class AdminDashboardLot6Test extends AppWebTestCase
{
    private function secteur(string $nom, string $zone): void
    {
        $s = new Sector();
        $s->setName($nom);
        $s->setTimezone($zone);
        $this->em->persist($s);
        $this->em->flush();
    }

    /** LOT 12 (A2) : filtres de la page Demandes, le champ date a un libellé visible et une icône (vide sur iOS sinon). */
    public function testFiltreDateAvecLibelleVisible(): void
    {
        $this->login($this->createUser('ROLE_ADMIN'));
        $crawler = $this->client->request('GET', '/admin/requests');
        self::assertResponseIsSuccessful();
        $libelle = $crawler->filter('.dem-filtres .dem-date > label[for="dem-date"]');
        self::assertCount(1, $libelle);
        self::assertSame('Date', trim($libelle->text()));
        self::assertCount(1, $libelle->filter('svg'), 'icône de calendrier');
        self::assertCount(1, $crawler->filter('.dem-date > input[type="date"]#dem-date'));
    }

    public function testProposesFreeAgentOfSameSectorAndValidatesWithIt(): void
    {
        $admin = $this->createUser('ROLE_ADMIN');
        $occupe = $this->createUser('ROLE_CLEANER', ['firstname' => 'Aline', 'sector' => 'montpellier']);
        $libreAilleurs = $this->createUser('ROLE_CLEANER', ['firstname' => 'Bruno', 'sector' => 'nimes']);
        $libreIci = $this->createUser('ROLE_CLEANER', ['firstname' => 'Chloé', 'sector' => 'montpellier']);
        $owner = $this->createUser('ROLE_OWNER');
        $jour = new \DateTime('+3 days');
        // Aline a déjà une mission à 10:00 ce jour-là : elle n'est pas libre.
        $this->createMission($this->createProperty($owner), $occupe, CleaningRequest::STATUS_VALIDATED, clone $jour);
        $demande = $this->createMission($this->createProperty($owner, ['name' => 'Villa à valider']), null, CleaningRequest::STATUS_PENDING, clone $jour);

        $this->login($admin);
        $crawler = $this->client->request('GET', '/admin');
        self::assertResponseIsSuccessful();
        $carte = $crawler->filter('.tdb-d')->reduce(fn ($c) => str_contains($c->text(), 'Villa à valider'));
        self::assertStringContainsString('Proposé : Chloé', $carte->text());
        self::assertStringContainsString('même secteur', $carte->text());
        self::assertStringContainsString('Comment l’agent est proposé', $crawler->filter('.tdb-regle')->text());

        // Sans jeton : refusé.
        $this->client->request('POST', '/admin/requests/'.$demande->getId().'/valider-avec/'.$libreIci->getId());
        self::assertResponseStatusCodeSame(403);

        $form = $carte->filter('form')->form();
        $this->client->submit($form);
        self::assertResponseRedirects('/admin');
        $m = $this->em->find(CleaningRequest::class, $demande->getId());
        self::assertNotNull($m);
        $this->em->refresh($m);
        self::assertSame(CleaningRequest::STATUS_VALIDATED, $m->getStatus());
        self::assertSame($libreIci->getId(), $m->getAssignedCleaner()?->getId());
        self::assertNotNull($libreAilleurs->getId());
    }

    public function testServerRechecksConflictAndValidatesNothing(): void
    {
        $admin = $this->createUser('ROLE_ADMIN');
        $agent = $this->createUser('ROLE_CLEANER', ['firstname' => 'Denise']);
        $owner = $this->createUser('ROLE_OWNER');
        $jour = new \DateTime('+4 days');
        $demande = $this->createMission($this->createProperty($owner), null, CleaningRequest::STATUS_PENDING, clone $jour);

        $this->login($admin);
        $crawler = $this->client->request('GET', '/admin');
        $form = $crawler->filter('.tdb-d form')->form();
        // Entre-temps, Denise reçoit une mission sur le même créneau.
        $this->createMission($this->createProperty($owner), $agent, CleaningRequest::STATUS_VALIDATED, clone $jour);
        $this->client->submit($form);
        self::assertResponseRedirects('/admin/requests/'.$demande->getId().'/validate');
        $this->client->followRedirect();
        self::assertStringContainsString('n’est plus libre', (string) $this->client->getResponse()->getContent());
        $m = $this->em->find(CleaningRequest::class, $demande->getId());
        self::assertNotNull($m);
        $this->em->refresh($m);
        self::assertSame(CleaningRequest::STATUS_PENDING, $m->getStatus());
        self::assertNull($m->getAssignedCleaner());
    }

    public function testSaysClearlyWhenNoAgentIsFree(): void
    {
        $agent = $this->createUser('ROLE_CLEANER');
        $owner = $this->createUser('ROLE_OWNER');
        $jour = new \DateTime('+5 days');
        $this->createMission($this->createProperty($owner), $agent, CleaningRequest::STATUS_VALIDATED, clone $jour);
        $this->createMission($this->createProperty($owner, ['name' => 'Sans agent libre']), null, CleaningRequest::STATUS_PENDING, clone $jour);
        // Un agent désactivé ne compte pas.
        $this->createUser('ROLE_CLEANER', ['active' => false]);

        $this->login($this->createUser('ROLE_ADMIN'));
        $crawler = $this->client->request('GET', '/admin');
        $carte = $crawler->filter('.tdb-d')->reduce(fn ($c) => str_contains($c->text(), 'Sans agent libre'));
        self::assertStringContainsString('Aucun agent libre sur ce créneau', $carte->text());
        self::assertCount(0, $carte->filter('form'));
        self::assertCount(1, $carte->filter('a[href$="/validate"]'));
    }

    public function testTodayFollowsThePropertyZoneAndShowsNowLine(): void
    {
        $this->secteur('Réunion', 'Indian/Reunion');
        $owner = $this->createUser('ROLE_OWNER');
        $reunion = $this->createProperty($owner, ['name' => 'Case Réunion', 'sector' => 'reunion']);
        $paris = $this->createProperty($owner, ['name' => 'Studio Paris']);
        $auj = new \DateTime('now', new \DateTimeZone('Indian/Reunion'));
        $m = $this->createMission($reunion, null, CleaningRequest::STATUS_VALIDATED, new \DateTime($auj->format('Y-m-d')));
        $this->createMission($paris, null, CleaningRequest::STATUS_VALIDATED, new \DateTime((new \DateTime('now', new \DateTimeZone('Europe/Paris')))->format('Y-m-d')));
        // Hier à La Réunion : jamais « aujourd'hui ».
        $this->createMission($reunion, null, CleaningRequest::STATUS_VALIDATED, new \DateTime($auj->modify('-1 day')->format('Y-m-d')));

        $this->login($this->createUser('ROLE_ADMIN'));
        $crawler = $this->client->request('GET', '/admin');
        $jour = $crawler->filter('.tdb-jour');
        self::assertCount(2, $jour->filter('.tdb-h'));
        self::assertCount(1, $jour->filter('.tdb-maintenant'));
        // 10:00 à La Réunion : l'heure du logement d'abord, puis « soit … à votre heure » (Paris).
        $ligne = $jour->filter('.tdb-h')->reduce(fn ($c) => str_contains($c->text(), 'Case Réunion'));
        self::assertStringContainsString('10:00', $ligne->text());
        self::assertMatchesRegularExpression('/soit 0[67]:00 à votre heure/', $ligne->text());
        $autre = $jour->filter('.tdb-h')->reduce(fn ($c) => str_contains($c->text(), 'Studio Paris'));
        self::assertStringNotContainsString('soit', $autre->text());
        self::assertNotNull($m->getId());
    }
}
