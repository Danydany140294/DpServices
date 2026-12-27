<?php

namespace App\Tests\Functional;

use App\Tests\Support\AppWebTestCase;

final class CleanerMessagesAndDevisListTest extends AppWebTestCase
{
    public function testCleanerSeesOnlyOwnNotifications(): void
    {
        $agent = $this->createUser('ROLE_CLEANER');
        $other = $this->createUser('ROLE_CLEANER');
        $this->createNotification($agent, 'Mission de demain déplacée à 14h');
        $this->createNotification($other, 'Message pour un autre agent');

        $this->login($agent);
        $this->client->request('GET', '/cleaner/messages');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Mission de demain déplacée à 14h');
        self::assertSelectorTextNotContains('body', 'Message pour un autre agent');
    }

    public function testDevisListPageRenders(): void
    {
        $lead = $this->createLead();
        $devis = $this->createDevis($lead);
        $this->login($this->createUser('ROLE_ADMIN'));
        $this->client->request('GET', '/acquisition/devis/liste/'.$lead->getId());
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Devis N° '.$devis->getId()); // partie 2 a : ancien devis sans numéro DEV-…
    }
}
