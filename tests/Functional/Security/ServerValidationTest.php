<?php

namespace App\Tests\Functional\Security;

use App\Entity\CleaningRequest;
use App\Entity\Devis;
use App\Entity\User;
use App\Tests\Support\AppWebTestCase;

final class ServerValidationTest extends AppWebTestCase
{
    private function admin(): User
    {
        $admin = $this->createUser('ROLE_ADMIN');
        $this->login($admin);

        return $admin;
    }

    public function testKanbanRejectsUnknownStatus(): void
    {
        $this->admin();
        $lead = $this->createLead(['status' => 'NEW']);
        $this->client->request('POST', '/acquisition/leads/'.$lead->getId().'/kanban-status', [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $this->csrf('lead_kanban'),
        ], json_encode(['status' => str_repeat('X', 40)]));
        self::assertResponseStatusCodeSame(400);
        self::assertSame('NEW', $this->reload($lead)->getStatus());
    }

    public function testChangeStatusRejectsUnknownStatus(): void
    {
        $this->admin();
        $lead = $this->createLead(['status' => 'NEW']);
        $this->client->request('POST', '/acquisition/leads/'.$lead->getId().'/status/PIRATE', ['_token' => $this->csrf('lead_status'.$lead->getId())]);
        self::assertSame('NEW', $this->reload($lead)->getStatus());
    }

    public function testRefusedDevisMarksLeadLostWithKnownStatus(): void
    {
        $this->admin();
        $devis = $this->createDevis($lead = $this->createLead());
        $this->client->request('POST', '/acquisition/devis/refuser/'.$devis->getId(), ['_token' => $this->csrf('refuser'.$devis->getId())]);
        self::assertSame('LOST', $this->reload($lead)->getStatus());
    }

    public function testDevisRejectsDiscountAboveTotalAndBadQuantities(): void
    {
        $this->admin();
        $lead = $this->createLead();
        $tarif = $this->createTarif(50.0);
        $token = $this->csrf('devis_nouveau'.$lead->getId());

        // Remise supérieure au total : refusée, aucun devis créé.
        $this->client->request('POST', '/acquisition/devis/nouveau/'.$lead->getId(), [
            '_token' => $token, 'tarif_id' => [$tarif->getId()], 'quantite' => [$tarif->getId() => 2], 'discount' => '500',
        ]);
        self::assertCount(0, $this->em->getRepository(Devis::class)->findBy(['lead' => $lead->getId()]));

        // Quantité négative ou démesurée : ignorée ; devis vide refusé.
        $this->client->request('POST', '/acquisition/devis/nouveau/'.$lead->getId(), [
            '_token' => $token, 'tarif_id' => [$tarif->getId()], 'quantite' => [$tarif->getId() => -3],
        ]);
        $this->client->request('POST', '/acquisition/devis/nouveau/'.$lead->getId(), [
            '_token' => $token, 'tarif_id' => [$tarif->getId()], 'quantite' => [$tarif->getId() => 100000],
        ]);
        self::assertCount(0, $this->em->getRepository(Devis::class)->findBy(['lead' => $lead->getId()]));

        // Cas valide.
        $this->client->request('POST', '/acquisition/devis/nouveau/'.$lead->getId(), [
            '_token' => $token, 'tarif_id' => [$tarif->getId()], 'quantite' => [$tarif->getId() => 2], 'discount' => '10',
        ]);
        $devis = $this->em->getRepository(Devis::class)->findBy(['lead' => $lead->getId()]);
        self::assertCount(1, $devis);
        self::assertEqualsWithDelta(100.0, $devis[0]->getTotal(), 0.001);
        self::assertEqualsWithDelta(10.0, $devis[0]->getDiscount(), 0.001);
    }

    public function testDuplicateUserEmailShowsFormErrorInsteadOf500(): void
    {
        $this->admin();
        $existing = $this->createUser('ROLE_OWNER', ['email' => 'doublon@example.test']);
        $crawler = $this->client->request('GET', '/admin/users/new');
        $form = $crawler->filter('form:not(.logout-form)')->form();
        $values = $form->getPhpValues();
        $name = array_key_first($values);
        $values[$name]['firstname'] = 'Jean';
        $values[$name]['lastname'] = 'Test';
        $values[$name]['email'] = 'doublon@example.test';
        if (isset($values[$name]['plainPassword'])) {
            $values[$name]['plainPassword'] = 'MotDePasseTresLong123';
        }
        $values[$name]['roles'] = ['ROLE_OWNER'];
        $this->client->request('POST', '/admin/users/new', $values);
        self::assertResponseStatusCodeSame(422);
        self::assertCount(1, $this->em->getRepository(User::class)->findBy(['email' => 'doublon@example.test']));
    }

    public function testLeadWebsiteMustBeHttp(): void
    {
        $this->admin();
        $lead = $this->createLead(['setters' => ['setWebsite' => 'javascript:alert(1)']]);
        $this->client->request('GET', '/acquisition/leads/'.$lead->getId());
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('href="javascript:', (string) $this->client->getResponse()->getContent());

        $crawler = $this->client->request('GET', '/acquisition/leads/'.$lead->getId().'/edit');
        $form = $crawler->filter('form:not(.logout-form)')->form();
        $values = $form->getPhpValues();
        $name = array_key_first($values);
        $values[$name]['website'] = 'javascript:alert(document.cookie)';
        $this->client->request('POST', '/acquisition/leads/'.$lead->getId().'/edit', $values);
        self::assertResponseStatusCodeSame(422);
    }

    public function testTooLongPhoneIsAFormErrorNotA500(): void
    {
        $this->admin();
        $crawler = $this->client->request('GET', '/acquisition/leads/new');
        $values = $crawler->filter('form:not(.logout-form)')->form()->getPhpValues();
        $name = array_key_first($values);
        $values[$name]['companyName'] = 'Société';
        $values[$name]['city'] = 'Nîmes';
        $values[$name]['phone'] = str_repeat('0', 40);
        $this->client->request('POST', '/acquisition/leads/new', $values);
        self::assertResponseStatusCodeSame(422);
    }

    public function testOwnerCannotRequestPastDate(): void
    {
        $owner = $this->createUser('ROLE_OWNER');
        $property = $this->createProperty($owner);
        $service = $this->createService();
        $this->login($owner);
        $crawler = $this->client->request('GET', '/owner/requests/new');
        $values = $crawler->filter('form:not(.logout-form)')->form()->getPhpValues();
        $name = array_key_first($values);
        $values[$name]['property'] = $property->getId();
        $values[$name]['service'] = $service->getId();
        $values[$name]['scheduledDate'] = (new \DateTime('-5 days'))->format('Y-m-d');
        $values[$name]['scheduledTime'] = '10:00';
        $this->client->request('POST', '/owner/requests/new', $values);
        self::assertResponseStatusCodeSame(422);
        self::assertCount(0, $this->em->getRepository(CleaningRequest::class)->findBy(['property' => $property->getId()]));
    }
}
