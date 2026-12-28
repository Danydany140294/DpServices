<?php

namespace App\Tests\Functional\Acquisition;

use App\Entity\CompanySettings;
use App\Service\Acquisition\ReglagesScore;
use App\Tests\Support\AppWebTestCase;

/** Q3 a « Essentiel en haut, barre d'actions » : score expliqué avec les points réglés, prochaine action, gestes. */
final class FicheProspectTest extends AppWebTestCase
{
    private function reglerVille(string $ville, int $points): void
    {
        $s = $this->em->find(CompanySettings::class, CompanySettings::SINGLE_ID) ?? (new CompanySettings())->setName('Entreprise fictive');
        $s->setScoreReglages(['villes' => [$ville], 'points_ville' => $points] + ReglagesScore::DEFAUT);
        $this->em->persist($s);
    }

    public function testScoreAvecLesPointsReellementReglesEtGestes(): void
    {
        $this->reglerVille('Uzès', 35);
        $lead = $this->createLead(['status' => 'CONTACTED', 'phone' => '06 12 34 56 78', 'setters' => ['setCity' => 'Uzès', 'setNextAction' => 'Rappeler', 'setNextFollowUp' => new \DateTime('+2 days')]]);
        $this->em->flush();
        $this->login($this->createUser('ROLE_ADMIN'));
        $crawler = $this->client->request('GET', '/acquisition/leads/'.$lead->getId());
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('ville de la zone 35', $crawler->filter('.aq-score__ligne')->text());
        self::assertSelectorTextContains('.aq-peche', 'Rappeler · le '.(new \DateTime('+2 days'))->format('d/m'));
        self::assertSame('tel:0612345678', $crawler->filter('.aq-tuiles a')->first()->attr('href'));
        self::assertSame('https://wa.me/33612345678', $crawler->filter('.aq-tuiles a')->eq(1)->attr('href'));
        self::assertSelectorCount(1, '.aq .btn--principal');
        self::assertSelectorTextContains('.aq-fil', 'Prospect ajouté');
    }

    public function testSansActionSansNumeroEtPerdu(): void
    {
        $lead = $this->createLead(['status' => 'NEW', 'setters' => ['setPhone' => null]]);
        $perdu = $this->createLead(['status' => 'LOST', 'setters' => ['setLostReason' => 'Trop cher (fictif)']]);
        $this->em->flush();
        $this->login($this->createUser('ROLE_ADMIN'));
        $this->client->request('GET', '/acquisition/leads/'.$lead->getId());
        self::assertSelectorTextContains('.aq', 'Aucune prochaine action');
        self::assertSelectorTextContains('.aq-tuiles [aria-disabled="true"]', 'Pas de numéro');
        self::assertSelectorTextContains('.aq-fil + p', 'Aucun échange pour l’instant');
        $this->client->request('GET', '/acquisition/leads/'.$perdu->getId());
        self::assertSelectorTextContains('.aq', 'Trop cher (fictif)');
    }
}
