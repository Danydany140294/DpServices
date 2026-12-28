<?php

namespace App\Tests\Functional\Security;

use App\Entity\CleaningService;
use App\Entity\Lead;
use App\Entity\Notification;
use App\Entity\Property;
use App\Tests\Support\AppWebTestCase;

/**
 * Toute action qui modifie des données doit refuser une requête sans jeton CSRF valide.
 */
final class CsrfProtectionTest extends AppWebTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->login($this->createUser('ROLE_ADMIN'));
    }

    private function assertRefused(): void
    {
        self::assertResponseStatusCodeSame(403, 'Une action sans jeton CSRF doit être refusée (403).');
    }

    public function testServiceDeleteRequiresCsrf(): void
    {
        $service = $this->createService();
        $this->client->request('POST', '/admin/services/'.$service->getId().'/delete');
        $this->assertRefused();
        $this->em->clear();
        self::assertNotNull($this->em->find(CleaningService::class, $service->getId()));
    }

    public function testPropertyDeleteRequiresCsrf(): void
    {
        $property = $this->createProperty($this->createUser('ROLE_OWNER'));
        $this->client->request('POST', '/admin/properties/'.$property->getId().'/delete');
        $this->assertRefused();
        $this->em->clear();
        self::assertNotNull($this->em->find(Property::class, $property->getId()));
    }

    public function testLeadActionsRequireCsrf(): void
    {
        $lead = $this->createLead(['status' => 'NEW']);
        $id = $lead->getId();

        foreach ([
            ['POST', "/acquisition/leads/$id/status/LOST", []],
            ['POST', "/acquisition/leads/$id/notes", ['notes' => 'pirate']],
            ['POST', "/acquisition/leads/$id/convert", []],
            ['POST', "/acquisition/leads/$id/summarize", []],
            ['POST', "/acquisition/leads/$id/ai-suggest", []],
            ['POST', '/acquisition/leads/rescore-all', []],
            ['POST', '/acquisition/leads/import', ['name' => 'Pirate', 'city' => 'X', 'query' => 'x']],
        ] as [$method, $url, $params]) {
            $this->client->request($method, $url, $params);
            self::assertResponseStatusCodeSame(403, "$method $url doit exiger un jeton CSRF");
        }

        $this->client->request('POST', "/acquisition/leads/$id/kanban-status", [], [], ['CONTENT_TYPE' => 'application/json'], json_encode(['status' => 'LOST']));
        $this->assertRefused();

        $this->em->clear();
        $reloaded = $this->em->find(Lead::class, $id);
        self::assertSame('NEW', $reloaded->getStatus());
        self::assertNull($reloaded->getNotes());
    }

    public function testDevisActionsRequireCsrf(): void
    {
        $lead = $this->createLead();
        $devis = $this->createDevis($lead);
        foreach (['envoyer', 'accepter', 'refuser'] as $action) {
            $this->client->request('POST', "/acquisition/devis/$action/".$devis->getId());
            self::assertResponseStatusCodeSame(403, "devis $action doit exiger un jeton CSRF");
        }
        $this->client->request('POST', '/acquisition/devis/nouveau/'.$lead->getId(), ['tarif_id' => [$t = $this->createTarif()->getId()], 'quantite' => [$t => 1]]);
        $this->assertRefused();
        self::assertSame('brouillon', $this->reload($devis)->getStatus());
    }

    public function testCampaignSendRequiresCsrf(): void
    {
        $lead = $this->createLead();
        $this->client->request('POST', '/acquisition/campaign/email/'.$lead->getId(), ['subject' => 's', 'body' => 'b', 'confirmed' => '1']);
        $this->assertRefused();
        $this->client->request('POST', '/acquisition/campaign/sms/'.$lead->getId(), ['message' => 'm', 'confirmed' => '1']);
        $this->assertRefused();
        $this->client->request('POST', '/acquisition/campaign/group-email', ['subject' => 's', 'body' => 'b', 'confirmed' => '1', 'lead_ids' => [$lead->getId()]]);
        $this->assertRefused();
        self::assertSame([], $this->sms()->getSent());
        self::assertEmailCount(0);
    }

    public function testImportFileRequiresCsrf(): void
    {
        $this->client->request('POST', '/acquisition/import-file');
        $this->assertRefused();
    }

    public function testCalendarMoveRequiresCsrf(): void
    {
        $mission = $this->createMission($this->createProperty($this->createUser('ROLE_OWNER')));
        $before = $mission->getScheduledDate()->format('Y-m-d');
        $this->client->request('POST', '/api/calendar/events/'.$mission->getId().'/move', [], [], ['CONTENT_TYPE' => 'application/json'], json_encode(['start' => '2030-01-01T09:00:00']));
        $this->assertRefused();
        self::assertSame($before, $this->reload($mission)->getScheduledDate()->format('Y-m-d'));
    }

    public function testValidFormsStillWork(): void
    {
        $lead = $this->createLead(['status' => 'NEW']);
        // Notes : formulaire réel de la fiche prospect.
        $crawler = $this->client->request('GET', '/acquisition/leads/'.$lead->getId());
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('form[action$="/notes"]')->form(['notes' => 'Rappeler lundi']);
        $this->client->submit($form);
        self::assertResponseRedirects();
        self::assertSame('Rappeler lundi', $this->reload($lead)->getNotes());

        // Changement d'étape groupé (Q2, remplace le Kanban) : jeton dans l'en-tête, lu depuis la liste.
        $crawler = $this->client->request('GET', '/acquisition/leads');
        preg_match("/'X-CSRF-Token': '([^']+)'/", (string) $this->client->getResponse()->getContent(), $m);
        self::assertNotEmpty($m[1] ?? null);
        $this->client->request('POST', '/acquisition/leads/'.$lead->getId().'/kanban-status', [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_CSRF_TOKEN' => $m[1]], json_encode(['status' => 'CONTACTED']));
        self::assertResponseIsSuccessful();
        self::assertSame('CONTACTED', $this->reload($lead)->getStatus());

        // Suppression d'une prestation inutilisée depuis la liste.
        $service = $this->createService('A supprimer');
        $crawler = $this->client->request('GET', '/admin/services');
        $this->client->submit($crawler->filter('form[action$="/'.$service->getId().'/delete"]')->form());
        self::assertResponseRedirects('/admin/services');
        $this->em->clear();
        self::assertNull($this->em->find(CleaningService::class, $service->getId()));
    }

    public function testNotificationReadWithToken(): void
    {
        $admin = $this->createUser('ROLE_ADMIN');
        $notification = $this->createNotification($admin);
        $this->login($admin);
        $crawler = $this->client->request('GET', '/admin');
        $this->client->submit($crawler->filter('form[action$="/notifications/'.$notification->getId().'/read"]')->first()->form());
        self::assertResponseRedirects();
        $this->em->clear();
        self::assertTrue($this->em->find(Notification::class, $notification->getId())->isRead());
    }

    public function testNotificationReadIsNotAGetAction(): void
    {
        $admin = $this->createUser('ROLE_ADMIN');
        $notification = $this->createNotification($admin);
        $this->login($admin);
        $this->client->request('GET', '/notifications/'.$notification->getId().'/read');
        self::assertResponseStatusCodeSame(405);
        $this->client->request('POST', '/notifications/'.$notification->getId().'/read');
        $this->assertRefused();
        $this->em->clear();
        self::assertFalse($this->em->find(Notification::class, $notification->getId())->isRead());
    }
}
