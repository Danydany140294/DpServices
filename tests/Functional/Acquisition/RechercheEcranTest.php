<?php

namespace App\Tests\Functional\Acquisition;

use App\Tests\Support\AppWebTestCase;

/** Q5 a dans les onglets de la c : chercher (cartes « Ajouter », déjà connus vers leur fiche) et importer. */
final class RechercheEcranTest extends AppWebTestCase
{
    public function testOngletsCartesEtDejaConnu(): void
    {
        // En test, la recherche est simulée (aucun appel à OpenStreetMap) : trois exemples fictifs.
        $connu = $this->createLead(['setters' => ['setCompanyName' => 'Conciergerie du Soleil (exemple)']]);
        $this->em->flush();
        $this->login($this->createUser('ROLE_ADMIN'));
        $crawler = $this->client->request('GET', '/acquisition/leads/search');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.aq-onglet[aria-current="page"]', 'Chercher');
        self::assertSelectorTextContains('[data-source-lieux]', 'OpenStreetMap');
        self::assertSelectorNotExists('.aq-ligne');

        $crawler = $this->client->request('GET', '/acquisition/leads/search', ['query' => 'conciergerie airbnb', 'city' => 'Ville fictive']);
        self::assertSelectorCount(3, '.aq-ligne');
        self::assertSelectorTextContains('[data-resultats]', '3 résultats · 1 déjà connu');
        $ligne = $crawler->filter('.aq-ligne')->first();
        self::assertStringContainsString('Déjà connu', $ligne->text());
        self::assertSame('/acquisition/leads/'.$connu->getId(), $ligne->filter('a')->attr('href'));
        self::assertCount(2, $crawler->filter('.aq-ligne form[action$="/acquisition/leads/import"]'));
        self::assertSelectorCount(1, '.aq .btn--principal');

        $this->client->request('GET', '/acquisition/import-file');
        self::assertSelectorTextContains('.aq-onglet[aria-current="page"]', 'Importer un fichier');
        self::assertSelectorExists('input[type="file"][name="file"][required]');
    }
}
