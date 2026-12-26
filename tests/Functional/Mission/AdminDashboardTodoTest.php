<?php

namespace App\Tests\Functional\Mission;

use App\Entity\CleaningRequest;
use App\Tests\Support\AppWebTestCase;

/** Point A5 : tableau de bord admin, fins à valider et missions oubliées. */
final class AdminDashboardTodoTest extends AppWebTestCase
{
    public function testDashboardShowsCompletionsToValidateAndForgottenMissions(): void
    {
        $owner = $this->createUser('ROLE_OWNER');
        $agent = $this->createUser('ROLE_CLEANER');
        $this->createMission($this->createProperty($owner, ['name' => 'Appart Fin']), $agent, CleaningRequest::STATUS_AWAITING_VALIDATION, new \DateTime('-1 day'));
        $forgotten = $this->createMission($this->createProperty($owner, ['name' => 'Appart Oublié']), $agent, CleaningRequest::STATUS_VALIDATED, new \DateTime('-4 days'));
        $future = $this->createMission($this->createProperty($owner, ['name' => 'Appart Futur']), $agent, CleaningRequest::STATUS_VALIDATED, new \DateTime('+4 days'));

        $this->login($this->createUser('ROLE_ADMIN'));
        $crawler = $this->client->request('GET', '/admin');
        self::assertResponseIsSuccessful();
        $todo = $crawler->filter('.dash-todo')->text('');
        self::assertStringContainsString('1 fin de mission à valider', $todo);
        // LOT 6 : le détail (logement, agent, « Contrôler ») est dans le bloc « À valider ».
        self::assertStringContainsString('Appart Fin', $crawler->filter('.tdb-fins')->text());
        self::assertStringContainsString('1 mission passée jamais terminée', $todo);
        self::assertCount(1, $crawler->filter('.dash-todo a[href="/admin/requests?status=AWAITING_VALIDATION"]'));
        self::assertCount(0, $crawler->filter('a[href="#"].dash-link'), 'Aucun lien sans destination');

        $crawler = $this->client->request('GET', '/admin/requests?overdue=1');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('a[href="/admin/requests/'.$forgotten->getId().'/validate"]'));
        self::assertCount(0, $crawler->filter('a[href="/admin/requests/'.$future->getId().'/validate"]'));
    }

    /** Session 3, point 4 : une demande jamais validée dont la date est passée doit être traitée. */
    public function testPendingRequestWithPastDateIsInTodo(): void
    {
        $owner = $this->createUser('ROLE_OWNER');
        $past = $this->createMission($this->createProperty($owner, ['name' => 'Appart Demande Passée']), null, CleaningRequest::STATUS_PENDING, new \DateTime('-2 days'));
        $soon = $this->createMission($this->createProperty($owner, ['name' => 'Appart Demande Future']), null, CleaningRequest::STATUS_PENDING, new \DateTime('+2 days'));

        $this->login($this->createUser('ROLE_ADMIN'));
        $crawler = $this->client->request('GET', '/admin');
        $todo = $crawler->filter('.dash-todo')->text('');
        self::assertStringContainsString('1 demande à valider dont la date est passée', $todo);
        $link = $crawler->filter('.dash-todo a[href="/admin/requests?pastPending=1"]');
        self::assertCount(1, $link);

        $crawler = $this->client->request('GET', '/admin/requests?pastPending=1');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('a[href="/admin/requests/'.$past->getId().'/validate"]'));
        self::assertCount(0, $crawler->filter('a[href="/admin/requests/'.$soon->getId().'/validate"]'));
    }

    /** Session 3, point 11 (décision) : pas de cartes sans données réelles. */
    public function testNoRevenueOrSatisfactionCards(): void
    {
        $this->login($this->createUser('ROLE_ADMIN'));
        $crawler = $this->client->request('GET', '/admin');
        $kpis = $crawler->filter('.dash-kpis')->text();
        self::assertStringNotContainsString('Revenus', $kpis);
        self::assertStringNotContainsString('satisfaction', $kpis);
        // Lot 2 (couleurs en essai) : 4 chiffres, tous issus de vraies données.
        self::assertCount(4, $crawler->filter('.dash-kpis .dash-kpi'));
        foreach (['Demandes en attente', 'Missions du jour', 'Fins de mission à valider', 'Problèmes ouverts'] as $libelle) {
            self::assertStringContainsString($libelle, $kpis);
        }
    }

    public function testInvalidDateFilterDoesNotCrash(): void
    {
        $this->login($this->createUser('ROLE_ADMIN'));
        $this->client->request('GET', '/admin/requests?date=pas-une-date');
        self::assertResponseIsSuccessful();
    }
}
