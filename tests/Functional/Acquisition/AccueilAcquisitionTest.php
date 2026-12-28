<?php

namespace App\Tests\Functional\Acquisition;

use App\Tests\Support\AppWebTestCase;

/** Q1 a « Le jour d'abord » : la liste du jour, une action par ligne, 4 chiffres et les accès rapides. */
final class AccueilAcquisitionTest extends AppWebTestCase
{
    public function testListeVide(): void
    {
        $this->login($this->createUser('ROLE_ADMIN'));
        $this->client->request('GET', '/acquisition');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#aq-jour', 'À faire aujourd’hui');
        self::assertSelectorTextContains('.aq-peche', 'Rien à faire aujourd’hui');
        self::assertSelectorCount(4, '.aq-chiffre');
        self::assertSelectorCount(1, '.aq .btn--principal');
        self::assertSelectorTextContains('.aq-chiffre:nth-child(3) b', '—');
    }

    public function testUneLigneParProspectAvecSonActionEtUnNomLong(): void
    {
        $long = 'Conciergerie et gestion de locations saisonnières du Grand Littoral méditerranéen (fictive)';
        $lead = $this->createLead(['status' => 'CONTACTED', 'setters' => ['setCompanyName' => $long, 'setNextFollowUp' => new \DateTime('-2 days')]]);
        $this->createLead(['status' => 'DISCUSSION']);
        $this->em->flush();
        $this->login($this->createUser('ROLE_ADMIN'));
        $crawler = $this->client->request('GET', '/acquisition');
        self::assertResponseIsSuccessful();
        self::assertSelectorCount(2, '.aq-ligne');
        self::assertSelectorTextContains('.aq-badge', '2 choses');
        $ligne = $crawler->filter('.aq-ligne')->first();
        self::assertSame($long, $ligne->filter('.aq-nom')->text());
        self::assertStringContainsString('2 jours de retard', $ligne->text());
        self::assertSame('/acquisition/leads/'.$lead->getId(), $ligne->filter('a')->attr('href'));
        self::assertStringContainsString($long, $ligne->filter('a .sr-only')->text(), 'le lecteur d’écran dit pour qui est l’action');
    }

    public function testAncienTableauDeBordMeneALAccueil(): void
    {
        $this->login($this->createUser('ROLE_ADMIN'));
        $this->client->request('GET', '/acquisition/dashboard');
        self::assertResponseRedirects('/acquisition', 301);
    }
}
