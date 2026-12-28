<?php

namespace App\Tests\Functional\Acquisition;

use App\Controller\LeadController;
use App\Tests\Support\AppWebTestCase;

/** Q2 a « Liste, avec bascule Étapes » : liste, recherche, vue Étapes à 50 par colonne, actions groupées. */
final class ListeProspectsTest extends AppWebTestCase
{
    public function testListeVideRechercheEtNomLong(): void
    {
        $this->login($this->createUser('ROLE_ADMIN'));
        $this->client->request('GET', '/acquisition/leads');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.aq-vide', 'Aucun prospect pour l’instant');
        self::assertSelectorCount(1, '.aq .btn--principal');
        self::assertSelectorExists('.aq-onglet[aria-current="page"]');

        $long = 'Conciergerie et gestion de locations saisonnières du Grand Littoral méditerranéen (fictive)';
        $this->createLead(['setters' => ['setCompanyName' => $long, 'setCity' => 'Sète']]);
        $this->createLead(['setters' => ['setCompanyName' => 'Autre Exemple', 'setCity' => 'Nîmes']]);
        $this->em->flush();
        $crawler = $this->client->request('GET', '/acquisition/leads?q=littoral');
        self::assertSelectorCount(1, '.aq-choix');
        self::assertSame($long, $crawler->filter('.aq-choix .aq-nom')->text());
        self::assertSame('Choisir '.$long, $crawler->filter('.aq-choix input')->attr('aria-label'));
        self::assertSelectorExists('[data-aq-barre][hidden]', 'la barre groupée n’apparaît qu’à la sélection');

        $this->client->request('GET', '/acquisition/leads?q=introuvable');
        self::assertSelectorTextContains('.aq-vide', 'Aucun prospect ne correspond');
    }

    public function testVueEtapesCinquanteParColonnePuisVoirPlus(): void
    {
        for ($i = 0; $i < LeadController::PAR_COLONNE + 2; ++$i) {
            $this->createLead(['status' => 'NEW']);
        }
        $this->createLead(['status' => 'CONTACTED']);
        $this->em->flush();
        $this->login($this->createUser('ROLE_ADMIN'));
        $crawler = $this->client->request('GET', '/acquisition/leads?vue=etapes');
        self::assertResponseIsSuccessful();
        $nouveau = $crawler->filter('#col-NEW')->closest('section');
        self::assertCount(LeadController::PAR_COLONNE, $nouveau->filter('.aq-fiche'));
        self::assertSame((string) (LeadController::PAR_COLONNE + 2), trim($nouveau->filter('h3 .aq-badge')->getNode(0)->firstChild->textContent));
        self::assertStringContainsString('Voir plus · 2', $nouveau->filter('a.btn--discret')->text());
        self::assertStringContainsString('status=NEW', (string) $nouveau->filter('a.btn--discret')->attr('href'));
    }

    public function testEtapeSuivanteRameneALaVueEtapes(): void
    {
        $lead = $this->createLead(['status' => 'NEW']);
        $this->em->flush();
        $this->login($this->createUser('ROLE_ADMIN'));
        $crawler = $this->client->request('GET', '/acquisition/leads?vue=etapes');
        $this->client->submit($crawler->filter('#col-NEW')->closest('section')->filter('form')->form());
        self::assertResponseRedirects('/acquisition/leads?vue=etapes');
        $this->em->clear();
        self::assertSame('CONTACTED', $this->em->find(\App\Entity\Lead::class, $lead->getId())?->getStatus());
    }

    public function testAncienKanbanEtExportDesChoisis(): void
    {
        $a = $this->createLead(['setters' => ['setCompanyName' => 'Choisi Exemple']]);
        $this->createLead(['setters' => ['setCompanyName' => 'Pas Choisi Exemple']]);
        $this->em->flush();
        $this->login($this->createUser('ROLE_ADMIN'));
        $this->client->request('GET', '/acquisition/leads/kanban');
        self::assertResponseRedirects('/acquisition/leads?vue=etapes', 301);

        $this->client->request('GET', '/acquisition/campaign/group-email?ids[]='.$a->getId());
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('input[name="lead_ids[]"][value="'.$a->getId().'"][checked]');
    }
}
