<?php

namespace App\Tests\Functional;

use App\Tests\Support\AppWebTestCase;

/** Session 3, point 35 : un message clair quand une liste est vide. */
final class EmptyStatesTest extends AppWebTestCase
{
    public function testEmptyListsSayItClearly(): void
    {
        $this->login($this->createUser('ROLE_ADMIN'));

        // Q2 : vue Étapes (remplace l'ancien Kanban) : chaque colonne vide le dit.
        $crawler = $this->client->request('GET', '/acquisition/leads?vue=etapes');
        self::assertResponseIsSuccessful();
        $columns = $crawler->filter('.aq-col');
        self::assertCount(7, $columns);
        foreach ($columns as $col) {
            $c = new \Symfony\Component\DomCrawler\Crawler($col);
            self::assertSame(0 === $c->filter('.aq-fiche')->count() ? 1 : 0, $c->filter('p.aq-aide')->count());
        }

        // E-mail groupé : aucun prospect éligible.
        $this->createLead(['type' => \App\Entity\Lead::TYPE_PROFESSIONAL, 'setters' => ['setEmail' => null]]);
        $crawler = $this->client->request('GET', '/acquisition/campaign/group-email');
        self::assertResponseIsSuccessful();
        if (0 === $crawler->filter('.checkbox-list input[type="checkbox"]')->count()) {
            self::assertStringContainsString('Aucun prospect éligible', $crawler->filter('.checkbox-list')->text());
        }

        // Devis sans ligne.
        $devis = $this->createDevis($this->createLead());
        $crawler = $this->client->request('GET', '/acquisition/devis/apercu/'.$devis->getId());
        // Devis B : le document est dans un cadre isolé ; le message est aussi au-dessus, dans la page.
        self::assertStringContainsString('Aucune ligne', $crawler->filter('[data-devis-vide]')->text());
        self::assertStringContainsString('Aucune ligne dans ce devis.', (string) $crawler->filter('iframe.dv-cadre')->attr('srcdoc'));
    }
}
