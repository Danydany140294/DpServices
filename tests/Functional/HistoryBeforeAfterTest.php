<?php

namespace App\Tests\Functional;

use App\Entity\ActivityLog;
use App\Tests\Support\AppWebTestCase;

/** Session 3, point 31 : avant / après dans l'historique pour les prestations, les prospects et les devis. */
final class HistoryBeforeAfterTest extends AppWebTestCase
{
    /** @return array<string, array{old: ?string, new: ?string}> */
    private function changesOf(string $action): array
    {
        $log = $this->em->getRepository(ActivityLog::class)->findOneBy(['action' => $action], ['id' => 'DESC']);
        self::assertNotNull($log, $action);
        $out = [];
        foreach ($log->getChanges() as $c) {
            $out[$c['field']] = ['old' => $c['old'], 'new' => $c['new']];
        }

        return $out;
    }

    public function testServiceEditIsLoggedWithBeforeAfter(): void
    {
        $service = $this->createService('Vitres', 60);
        $old = $service->getName();
        $this->login($this->createUser('ROLE_ADMIN'));
        $crawler = $this->client->request('GET', '/admin/services/'.$service->getId().'/edit');
        $form = $crawler->filter('form[name="cleaning_service"]')->form();
        $form['cleaning_service[name]'] = 'Vitres et miroirs';
        $form['cleaning_service[duration]'] = '90';
        $this->client->submit($form);
        self::assertResponseRedirects();
        $c = $this->changesOf('Prestation modifiée');
        self::assertSame(['old' => $old, 'new' => 'Vitres et miroirs'], $c['Nom']);
        self::assertSame(['old' => '60', 'new' => '90'], $c['Durée (min)']);
    }

    public function testLeadEditLogsBeforeAfterButNotContactValues(): void
    {
        $lead = $this->createLead(['city' => 'Nîmes', 'phone' => '0639980001']);
        $this->login($this->createUser('ROLE_ADMIN'));
        $crawler = $this->client->request('GET', '/acquisition/leads/'.$lead->getId().'/edit');
        $form = $crawler->filter('form[name="lead"]')->form();
        $form['lead[city]'] = 'Sète';
        $form['lead[phone]'] = '0639980002';
        $this->client->submit($form);
        self::assertResponseRedirects();
        $c = $this->changesOf('Prospect modifié');
        self::assertSame(['old' => 'Nîmes', 'new' => 'Sète'], $c['Ville']);
        self::assertArrayHasKey('Téléphone', $c);
        self::assertNull($c['Téléphone']['old'], 'coordonnées : on note le changement, pas les numéros');
        self::assertStringNotContainsString('063998', (string) $c['Téléphone']['new']);
    }

    public function testDevisStatusChangesAreLogged(): void
    {
        $lead = $this->createLead(['status' => 'QUOTE_SENT']);
        $devis = $this->createDevis($lead);
        $this->login($this->createUser('ROLE_ADMIN'));
        $this->client->request('POST', '/acquisition/devis/accepter/'.$devis->getId(), ['_token' => $this->csrf('accepter'.$devis->getId())]);
        self::assertResponseRedirects();
        $c = $this->changesOf('Devis accepté');
        self::assertSame(['old' => 'Brouillon', 'new' => 'Accepté'], $c['Statut du devis']);
        self::assertSame(['old' => 'Devis envoyé', 'new' => 'Client'], $c['Statut du prospect']);
    }

    public function testLeadStatusChangeLogsBeforeAfter(): void
    {
        $lead = $this->createLead(['status' => 'NEW']);
        $this->login($this->createUser('ROLE_ADMIN'));
        $this->client->request('POST', '/acquisition/leads/'.$lead->getId().'/status/CONTACTED', ['_token' => $this->csrf('lead_status'.$lead->getId())]);
        self::assertResponseRedirects();
        self::assertSame(['old' => 'Nouveau', 'new' => 'Contacté'], $this->changesOf('Statut lead modifié')['Statut']);
    }
}
