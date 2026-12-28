<?php

namespace App\Tests\Functional\Calendrier;

use App\Entity\CleaningRequest;
use App\Entity\Sector;
use App\Tests\Support\AppWebTestCase;

/**
 * LOT 4 : calendrier rendu par le serveur. Droits par rôle (page, fenêtre, déplacement),
 * confirmation avant tout déplacement, heure du logement d'abord.
 */
final class CalendrierPageTest extends AppWebTestCase
{
    private function jour(string $d): string
    {
        return (new \DateTime($d))->format('Y-m-d');
    }

    public function testOwnerSeesOnlyOwnMissionsInPageAndWindow(): void
    {
        $owner = $this->createUser('ROLE_OWNER');
        $voisin = $this->createUser('ROLE_OWNER');
        $mine = $this->createMission($this->createProperty($owner, ['name' => 'Mon studio']), null, CleaningRequest::STATUS_VALIDATED, new \DateTime('+2 days'));
        $theirs = $this->createMission($this->createProperty($voisin, ['name' => 'Logement du voisin']), null, CleaningRequest::STATUS_VALIDATED, new \DateTime('+2 days'));

        $this->login($owner);
        $crawler = $this->client->request('GET', '/calendar?date='.$this->jour('+2 days'));
        self::assertResponseIsSuccessful();
        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Mon studio', $html);
        self::assertStringNotContainsString('Logement du voisin', $html);
        self::assertCount(0, $crawler->filter('select[name=logement]'), 'Filtres réservés à l\'admin.');
        self::assertStringNotContainsString('Chargé :', $html);

        $this->client->request('GET', '/calendrier/fenetre/'.$mine->getId());
        self::assertResponseIsSuccessful();
        $this->client->request('GET', '/calendrier/fenetre/'.$theirs->getId());
        self::assertResponseStatusCodeSame(403);

        // ?mission= d'un autre : la page s'ouvre sans la fenêtre et sans rien en dire.
        $this->client->request('GET', '/calendar?mission='.$theirs->getId());
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('Logement du voisin', (string) $this->client->getResponse()->getContent());
        // Les filtres admin passés à la main ne changent rien.
        $this->client->request('GET', '/calendar?date='.$this->jour('+2 days').'&proprio='.$voisin->getId());
        self::assertStringNotContainsString('Logement du voisin', (string) $this->client->getResponse()->getContent());
    }

    public function testCleanerSeesOnlyAssignedMissions(): void
    {
        $agent = $this->createUser('ROLE_CLEANER');
        $autre = $this->createUser('ROLE_CLEANER');
        $p = $this->createProperty($this->createUser('ROLE_OWNER'), ['name' => 'Logement A']);
        $q = $this->createProperty($this->createUser('ROLE_OWNER'), ['name' => 'Logement B']);
        $a = $this->createMission($p, $agent, CleaningRequest::STATUS_VALIDATED, new \DateTime('+1 day'));
        $b = $this->createMission($q, $autre, CleaningRequest::STATUS_VALIDATED, new \DateTime('+1 day'));

        $this->login($agent);
        $this->client->request('GET', '/calendar?date='.$this->jour('+1 day').'&vue=semaine');
        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Logement A', $html);
        self::assertStringNotContainsString('Logement B', $html);
        $this->client->request('GET', '/calendrier/fenetre/'.$a->getId());
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Ouvrir la fiche', (string) $this->client->getResponse()->getContent());
        self::assertStringNotContainsString('Déplacer', (string) $this->client->getResponse()->getContent());
        $this->client->request('GET', '/calendrier/fenetre/'.$b->getId());
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', '/calendar?deplacer='.$a->getId());
        self::assertStringNotContainsString('cal-deplacer', (string) $this->client->getResponse()->getContent());
    }

    public function testAgentSeesWaitingLabelAndOwnerWindowRespectsCancelDeadline(): void
    {
        $agent = $this->createUser('ROLE_CLEANER');
        $owner = $this->createUser('ROLE_OWNER');
        $m = $this->createMission($this->createProperty($owner), $agent, CleaningRequest::STATUS_PENDING, new \DateTime('+3 days'));
        $this->login($agent);
        $this->client->request('GET', '/calendar?date='.$this->jour('+3 days'));
        self::assertStringContainsString('En attente de confirmation', (string) $this->client->getResponse()->getContent());

        $tot = $this->createMission($this->createProperty($owner), null, CleaningRequest::STATUS_VALIDATED, new \DateTime('today'));
        $tot->setScheduledTime(new \DateTime('23:30'));
        $this->em->flush();
        $this->login($owner);
        $this->client->request('GET', '/calendrier/fenetre/'.$m->getId());
        self::assertStringContainsString('/owner/requests/'.$m->getId().'/cancel', (string) $this->client->getResponse()->getContent());
        $this->client->request('GET', '/calendrier/fenetre/'.$tot->getId());
        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringNotContainsString('/cancel', $html, 'Moins de 24 h avant : plus de bouton Annuler pour le propriétaire.');
    }

    public function testAdminMoveNeedsCsrfAndConfirmation(): void
    {
        $agent = $this->createUser('ROLE_CLEANER');
        $m = $this->createMission($this->createProperty($this->createUser('ROLE_OWNER'), ['sector' => 'montpellier']), $agent, CleaningRequest::STATUS_VALIDATED, new \DateTime('+2 days'));
        $cible = $this->jour('+4 days');
        $this->login($this->createUser('ROLE_ADMIN'));

        $crawler = $this->client->request('GET', '/calendar?date='.$this->jour('+2 days').'&deplacer='.$m->getId().'&vue=semaine');
        self::assertResponseIsSuccessful();
        $token = $crawler->filter('.cal-deplacer input[name=_token]')->attr('value');
        self::assertGreaterThan(0, $crawler->filter('.cal-creneau')->count());

        // Sans jeton : refusé, rien ne change.
        $this->client->request('POST', '/calendrier/deplacer/'.$m->getId(), ['date' => $cible, 'heure' => '14:30']);
        self::assertResponseStatusCodeSame(403);

        // Étape 1 : résumé, rien n'est enregistré.
        $this->client->request('POST', '/calendrier/deplacer/'.$m->getId(), ['_token' => $token, 'date' => $cible, 'heure' => '14:30']);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Confirmer le déplacement', (string) $this->client->getResponse()->getContent());
        $this->em->clear();
        $m = $this->em->getRepository(CleaningRequest::class)->find($m->getId());
        self::assertSame('10:00', $m->getScheduledTime()?->format('H:i'));

        // Étape 2 : confirmé.
        $this->client->request('POST', '/calendrier/deplacer/'.$m->getId(), ['_token' => $token, 'date' => $cible, 'heure' => '14:30', 'confirme' => '1']);
        self::assertResponseRedirects();
        $this->em->clear();
        $m = $this->em->getRepository(CleaningRequest::class)->find($m->getId());
        self::assertSame($cible.' 14:30', $m->getScheduledDate()?->format('Y-m-d').' '.$m->getScheduledTime()?->format('H:i'));
    }

    public function testMoveRefusedWhenWorkflowForbidsIt(): void
    {
        $m = $this->createMission($this->createProperty($this->createUser('ROLE_OWNER')), $this->createUser('ROLE_CLEANER'), CleaningRequest::STATUS_VALIDATED, new \DateTime('+1 day'));
        $this->login($this->createUser('ROLE_ADMIN'));
        $crawler = $this->client->request('GET', '/calendar?deplacer='.$m->getId());
        $token = $crawler->filter('.cal-deplacer input[name=_token]')->attr('value');
        // Entre-temps, la mission passe « Fin à valider » : le serveur refuse le déplacement.
        $m->setStatus(CleaningRequest::STATUS_AWAITING_VALIDATION);
        $this->em->flush();
        $this->client->request('POST', '/calendrier/deplacer/'.$m->getId(), ['_token' => $token, 'date' => $this->jour('+5 days'), 'heure' => '09:00', 'confirme' => '1']);
        self::assertResponseRedirects();
        $this->em->clear();
        $m = $this->em->getRepository(CleaningRequest::class)->find($m->getId());
        self::assertSame($this->jour('+1 day'), $m->getScheduledDate()?->format('Y-m-d'));
        $crawler = $this->client->request('GET', '/calendar?deplacer='.$m->getId());
        self::assertCount(0, $crawler->filter('.cal-deplacer'));
    }

    public function testOwnerAndCleanerCannotMove(): void
    {
        $owner = $this->createUser('ROLE_OWNER');
        $m = $this->createMission($this->createProperty($owner), null, CleaningRequest::STATUS_VALIDATED, new \DateTime('+2 days'));
        $this->login($owner);
        $this->client->request('POST', '/calendrier/deplacer/'.$m->getId(), ['date' => $this->jour('+3 days'), 'heure' => '09:00', 'confirme' => '1']);
        self::assertResponseStatusCodeSame(403);
    }

    public function testReunionPropertySeenFromParisShowsBothTimes(): void
    {
        $s = new Sector();
        $s->setName('Réunion test');
        $s->setTimezone('Indian/Reunion');
        $this->em->persist($s);
        $this->em->flush();
        $m = $this->createMission($this->createProperty($this->createUser('ROLE_OWNER'), ['sector' => Sector::normalize('Réunion test'), 'name' => 'Case créole']), null, CleaningRequest::STATUS_VALIDATED, new \DateTime('2027-01-15'));
        $this->login($this->createUser('ROLE_ADMIN'));
        $this->client->request('GET', '/calendar?date=2027-01-15');
        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Case créole', $html);
        // 10:00 à la Réunion = 07:00 à Paris en hiver (écart de 3 h).
        self::assertStringContainsString('soit 07:00 à votre heure', $html);
        $this->client->request('GET', '/calendrier/fenetre/'.$m->getId());
        self::assertStringContainsString('soit 07:00 à votre heure', (string) $this->client->getResponse()->getContent());
    }

    public function testWeekGridLabelsKeepAWordForScreenReadersAndTooltip(): void
    {
        $admin = $this->createUser('ROLE_ADMIN');
        $m = $this->createMission($this->createProperty($this->createUser('ROLE_OWNER'), ['name' => 'Villa étroite']), null, CleaningRequest::STATUS_VALIDATED, new \DateTime('+1 day'));
        $m->setUrgent(true);
        $this->em->flush();

        $this->login($admin);
        $crawler = $this->client->request('GET', '/calendar?date='.$this->jour('+1 day').'&vue=semaine');
        self::assertResponseIsSuccessful();
        $ev = $crawler->filter('.cal-ev--grille[data-mission="'.$m->getId().'"]');
        self::assertCount(1, $ev);
        // Icône seule quand la place manque : le mot reste dans la page (lu) et en info-bulle ; la case dit aussi « urgent ».
        self::assertStringContainsString(', urgent', (string) $ev->attr('aria-label'));
        $statuts = $ev->filter('.cal-ev__statuts .statut');
        self::assertCount(2, $statuts);
        self::assertSame('Urgent', $statuts->eq(1)->attr('title'));
        self::assertSame('Urgent', trim($statuts->eq(1)->filter('.statut__mot')->text()));
        self::assertNotSame('', (string) $statuts->eq(0)->attr('title'));
        self::assertSame(trim($statuts->eq(0)->filter('.statut__mot')->text()), $statuts->eq(0)->attr('title'));
    }

    public function testEmptyDayAndBadDate(): void
    {
        $this->login($this->createUser('ROLE_OWNER'));
        $this->client->request('GET', '/calendar?date=n-importe-quoi');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Aucun ménage prévu', (string) $this->client->getResponse()->getContent());
        $this->client->request('GET', '/owner/calendar');
        self::assertResponseRedirects('/calendar');
    }
}
