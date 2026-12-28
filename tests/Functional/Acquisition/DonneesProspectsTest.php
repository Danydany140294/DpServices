<?php

namespace App\Tests\Functional\Acquisition;

use App\Entity\Devis;
use App\Entity\Lead;
use App\Entity\LeadActivity;
use App\Service\Acquisition\DonneesProspects;
use App\Service\Company\CompanySettingsProvider;
use App\Service\Prospection\OppositionService;
use App\Tests\Support\AppWebTestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

/** SUITE B11 : origine, export, effacement avec opposition définitive, conservation désactivée par défaut. */
final class DonneesProspectsTest extends AppWebTestCase
{
    public function testExportEtEffacement(): void
    {
        $this->login($this->createUser('ROLE_ADMIN'));
        $lead = $this->createLead(['email' => 'efface.moi@example.test', 'phone' => '0639981111', 'setters' => ['setSource' => 'Import Excel']]);
        $this->em->persist((new LeadActivity())->setLead($lead)->setType('CALL')->setNote('Appel fictif'));
        $this->em->flush();

        $this->client->request('GET', '/acquisition/leads/'.$lead->getId().'/donnees');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('attachment', (string) $this->client->getResponse()->headers->get('Content-Disposition'));
        $export = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertStringStartsWith('Import de fichier, entré le ', $export['origine']);
        self::assertSame('efface.moi@example.test', $export['fiche']['email']);
        self::assertSame('Appel fictif', $export['echanges'][0]['note']);

        $this->client->request('POST', '/acquisition/leads/'.$lead->getId().'/effacer', ['_token' => $this->csrf('lead_effacer'.$lead->getId()), 'opposition' => '1']);
        self::assertResponseRedirects('/acquisition/leads');
        $this->em->clear();
        self::assertNull($this->em->find(Lead::class, $lead->getId()));
        self::assertTrue(static::getContainer()->get(OppositionService::class)->isOpposed('EFFACE.MOI@example.test', null), 'opposition définitive gardée');

        // Avec un devis : anonymisé, devis gardé.
        $avecDevis = $this->createLead(['email' => 'garde.devis@example.test']);
        $devis = $this->createDevis($avecDevis);
        $this->client->request('POST', '/acquisition/leads/'.$avecDevis->getId().'/effacer', ['_token' => $this->csrf('lead_effacer'.$avecDevis->getId())]);
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'ses devis sont gardés sans nom');
        $this->em->clear();
        $a = $this->em->find(Lead::class, $avecDevis->getId());
        self::assertNull($a->getEmail());
        self::assertStringStartsWith('Prospect effacé', (string) $a->getCompanyName());
        self::assertNotNull($this->em->find(Devis::class, $devis->getId()));
    }

    public function testConservationDesactiveeParDefautPuisSimulee(): void
    {
        $d = static::getContainer()->get(DonneesProspects::class);
        self::assertNull($d->dureeConservationMois());
        self::assertSame([], $d->simulerConservation());

        $vieux = $this->createLead(['status' => 'LOST', 'setters' => ['setCreatedAt' => new \DateTimeImmutable('-5 years')]]);
        $client = $this->createLead(['status' => 'CLIENT', 'setters' => ['setCreatedAt' => new \DateTimeImmutable('-5 years')]]);
        $recent = $this->createLead(['status' => 'LOST']);
        $ids = array_column($d->simulerConservation(24), 'id');
        self::assertContains($vieux->getId(), $ids);
        self::assertNotContains($client->getId(), $ids, 'un client n\'est jamais effacé');
        self::assertNotContains($recent->getId(), $ids);

        $tester = new CommandTester((new Application(self::$kernel))->find('app:prospects:conservation'));
        $tester->execute(['--appliquer' => true]);
        self::assertStringContainsString('désactivée', $tester->getDisplay());

        $s = static::getContainer()->get(CompanySettingsProvider::class)->get();
        $s->setProspectConservationMois(24);
        $this->em->persist($s);
        $this->em->flush();
        $tester->execute([]);
        self::assertStringContainsString('Simulation : rien n\'est effacé', $tester->getDisplay());
        self::assertNotNull($this->em->find(Lead::class, $vieux->getId()));
    }
}
