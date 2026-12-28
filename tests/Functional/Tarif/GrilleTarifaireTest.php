<?php

namespace App\Tests\Functional\Tarif;

use App\Entity\CleaningService;
use App\Entity\CompanySettings;
use App\Entity\Devis;
use App\Entity\DevisLigne;
use App\Entity\TarifPrestation;
use App\Service\Mission\OverlapDetector;
use App\Service\Tarif\TarifCatalog;
use App\Tests\Support\AppWebTestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Partie 3 (27/12/2026) : nouvelle grille, mise à jour d'une base existante (simulation puis accord),
 * page d'administration des tarifs, devis déjà faits intacts, durées des prestations, temps de trajet.
 */
final class GrilleTarifaireTest extends AppWebTestCase
{
    /** Base « comme aujourd'hui » : ancienne grille (sans code), un devis déjà fait sur l'ancienne formule. */
    private function ancienneGrille(): DevisLigne
    {
        foreach ($this->em->getRepository(DevisLigne::class)->findAll() as $l) {
            $this->em->remove($l);
        }
        foreach ($this->em->getRepository(TarifPrestation::class)->findAll() as $t) {
            $this->em->remove($t);
        }
        $this->em->flush();
        $parNom = [];
        foreach (array_keys(TarifCatalog::ANCIENS) as $nom) {
            $t = (new TarifPrestation())->setNom($nom)->setCategorie('specifique')->setPrix(40)->setUnite('par prestation')->setSurDevis(false);
            $this->em->persist($t);
            $parNom[$nom] = $t;
        }
        $devis = $this->createDevis($this->createLead());
        $ligne = (new DevisLigne())->setDevis($devis)->setTarifPrestation($parNom['Formule Rotation — Ménage + Linge'])
            ->setQuantite(2)->setPrixUnitaire(40.0)->setLibelle('Formule Rotation — Ménage + Linge')->setUnite('par prestation');
        $this->em->persist($ligne);
        $this->em->flush();

        return $ligne;
    }

    private function commande(array $args = []): CommandTester
    {
        $t = new CommandTester((new Application(static::$kernel))->find('app:tarifs:mettre-a-jour'));
        $t->execute($args, ['interactive' => false]);

        return $t;
    }

    public function testSimulationNeChangeRienPuisAppliquerMetLaGrilleAJourSansToucherAuxDevis(): void
    {
        $ligne = $this->ancienneGrille();
        $repo = $this->em->getRepository(TarifPrestation::class);
        $avant = $repo->count([]);

        $sim = $this->commande();
        self::assertSame(0, $sim->getStatusCode());
        self::assertStringContainsString('Simulation : rien n\'a été enregistré', $sim->getDisplay());
        self::assertStringContainsString('désactiver', $sim->getDisplay());
        $this->em->clear();
        self::assertSame($avant, $repo->count([]), 'la simulation n\'écrit rien');
        self::assertSame(0, $repo->count(['actif' => false]));

        $this->commande(['--appliquer' => true]);
        $this->em->clear();
        foreach (TarifCatalog::ITEMS as $ref) {
            $t = $repo->findOneBy(['code' => $ref['code']]);
            self::assertNotNull($t, $ref['code']);
            self::assertTrue($t->isActif());
            self::assertSame((float) $ref['prix'], (float) $t->getPrix(), $ref['code']);
        }
        self::assertSame('Ménage + linge — 45 à 65 m²', $repo->findOneBy(['code' => 'menage_linge_65'])?->getNom());
        self::assertSame(55.0, (float) $repo->findOneBy(['code' => 'menage_linge_65'])?->getPrix());
        // L'ancienne formule unique est gardée, désactivée ; le devis déjà fait ne change pas.
        $ancienne = $repo->findOneBy(['nom' => 'Formule Rotation — Ménage + Linge']);
        self::assertNotNull($ancienne);
        self::assertFalse($ancienne->isActif());
        $ligne = $this->em->find(DevisLigne::class, $ligne->getId());
        self::assertSame('Formule Rotation — Ménage + Linge', $ligne?->getLibelle());
        self::assertSame(40.0, (float) $ligne?->getPrixUnitaire());
        // L'ancien « Ménage Standard ≤45m² » est repris (même ligne), renommé et au nouveau prix.
        self::assertNull($repo->findOneBy(['nom' => 'Ménage Standard ≤45m²']));
        self::assertSame(count(TarifCatalog::ITEMS) + 6, $repo->count([]), 'rien n\'est supprimé');

        // Prestations à planifier et durées.
        $services = $this->em->getRepository(CleaningService::class);
        self::assertSame(90, $services->findOneBy(['name' => 'Ménage + linge — 45 à 65 m²'])?->getDuration());
        self::assertTrue((bool) $services->findOneBy(['name' => 'Ménage approfondi'])?->isDureeAFixer());

        self::assertStringContainsString('déjà à jour', $this->commande(['--appliquer' => true])->getDisplay(), 'relançable sans doublon');
    }

    /** Lot 11, partie 3 : nouveau nom du tarif du dimanche, même prix ; un devis déjà fait garde son libellé. */
    public function testLeTarifDuDimancheEstRenommeSansChangerDePrix(): void
    {
        $this->commande(['--appliquer' => true]);
        $repo = $this->em->getRepository(TarifPrestation::class);
        $t = $repo->findOneBy(['code' => 'urgence_dimanche']);
        self::assertNotNull($t);
        $t->setNom('Intervention urgente dimanche ou jour férié'); // base installée avant le changement
        $devis = $this->createDevis($this->createLead());
        $this->em->persist((new DevisLigne())->setDevis($devis)->setTarifPrestation($t)->setQuantite(1)->setPrixUnitaire(50.0)
            ->setLibelle('Intervention urgente dimanche ou jour férié')->setUnite('à partir de'));
        $this->em->flush();

        $sim = $this->commande()->getDisplay();
        self::assertStringContainsString('Intervention le dimanche ou un jour férié', $sim);
        $this->commande(['--appliquer' => true]);
        $this->em->clear();
        $t = $repo->findOneBy(['code' => 'urgence_dimanche']);
        self::assertSame('Intervention le dimanche ou un jour férié', $t?->getNom());
        self::assertSame(50.0, (float) $t?->getPrix());
        self::assertSame('à partir de', $t?->getUnite());
        $l = $this->em->getRepository(DevisLigne::class)->findOneBy(['tarifPrestation' => $t]);
        self::assertSame('Intervention urgente dimanche ou jour férié', $l?->getLibelle());
    }

    public function testUnTarifRenommeNeChangePasUnDevisDejaFait(): void
    {
        $this->login($this->createUser('ROLE_ADMIN'));
        $lead = $this->createLead();
        $tarif = $this->createTarif(35.0);
        $this->client->request('POST', '/acquisition/devis/nouveau/'.$lead->getId(), [
            '_token' => $this->csrf('devis_nouveau'.$lead->getId()), 'tarif_id' => [$tarif->getId()], 'quantite' => [$tarif->getId() => 1],
        ]);
        $devis = $this->em->getRepository(Devis::class)->findOneBy(['lead' => $lead->getId()]);
        self::assertNotNull($devis);
        $ancienNom = (string) $tarif->getNom();
        $tarif = $this->reload($tarif);
        $tarif->setNom('Nom changé après le devis')->setUnite('par heure');
        $this->em->flush();

        $this->client->request('GET', '/acquisition/devis/apercu/'.$devis->getId());
        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString($ancienNom, $html);
        self::assertStringNotContainsString('Nom changé après le devis', $html);
    }

    public function testUnTarifDesactiveNestPlusProposeNiAccepte(): void
    {
        $this->login($this->createUser('ROLE_ADMIN'));
        $lead = $this->createLead();
        $tarif = $this->createTarif(30.0);
        $tarif->setNom('Tarif à désactiver')->setActif(false);
        $this->em->flush();

        $crawler = $this->client->request('GET', '/acquisition/devis/nouveau/'.$lead->getId());
        self::assertNotContains('Tarif à désactiver', $crawler->filter('[data-devis-ligne] .aq-nom')->each(fn ($n) => $n->text()));
        $this->client->request('POST', '/acquisition/devis/nouveau/'.$lead->getId(), [
            '_token' => $this->csrf('devis_nouveau'.$lead->getId()), 'tarif_id' => [$tarif->getId()], 'quantite' => [$tarif->getId() => 1],
        ]);
        self::assertCount(0, $this->em->getRepository(Devis::class)->findBy(['lead' => $lead->getId()]), 'refusé même si le formulaire est modifié');
    }

    public function testLadminAjouteModifieEtDesactiveUnTarif(): void
    {
        $this->login($this->createUser('ROLE_ADMIN'));
        $this->client->request('GET', '/admin/tarifs/nouveau');
        self::assertResponseIsSuccessful();
        $this->client->submitForm('Ajouter le tarif', [
            'tarif_prestation[nom]' => 'Tarif de test ajouté', 'tarif_prestation[categorie]' => 'achats',
            'tarif_prestation[prix]' => '12.50', 'tarif_prestation[unite]' => 'par demande', 'tarif_prestation[actif]' => true,
        ]);
        self::assertResponseRedirects('/admin/tarifs');
        $t = $this->em->getRepository(TarifPrestation::class)->findOneBy(['nom' => 'Tarif de test ajouté']);
        self::assertNotNull($t);
        self::assertSame(12.5, (float) $t->getPrix());
        self::assertTrue($t->isActif());

        $this->client->request('GET', '/admin/tarifs/'.$t->getId().'/modifier');
        $this->client->submitForm('Enregistrer', ['tarif_prestation[prix]' => '14']);
        self::assertResponseRedirects('/admin/tarifs');
        self::assertSame(14.0, (float) $this->reload($t)->getPrix());

        // Désactivation : jeton obligatoire.
        $this->client->request('POST', '/admin/tarifs/'.$t->getId().'/activer', ['_token' => 'faux']);
        self::assertTrue($this->reload($t)->isActif());
        $this->client->request('POST', '/admin/tarifs/'.$t->getId().'/activer', ['_token' => $this->csrf('tarif_toggle'.$t->getId())]);
        self::assertFalse($this->reload($t)->isActif());

        $this->client->request('GET', '/admin/tarifs');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Désactivé');
    }

    public function testSeulLadminVoitLesTarifs(): void
    {
        $owner = $this->createUser('ROLE_OWNER');
        $this->login($owner);
        $this->client->request('GET', '/admin/tarifs');
        self::assertResponseStatusCodeSame(403);
    }

    public function testDureeAFixerObligatoireEtDureeDuneSeuleMission(): void
    {
        $service = $this->createService('Plus de 90 m²', 0);
        $service->setDureeAFixer(true);
        $mission = $this->createMission($this->createProperty($this->createUser('ROLE_OWNER')), null, 'validated', null, $service);
        self::assertNull($mission->getDureeEffective());
        $mission->setDureeMinutes(200);
        self::assertSame(200, $mission->getDureeEffective());

        $normal = $this->createService('Normal', 90);
        $m2 = $this->createMission($this->createProperty($this->createUser('ROLE_OWNER')), null, 'validated', null, $normal);
        self::assertSame(90, $m2->getDureeEffective());
        $m2->setDureeMinutes(30);
        self::assertSame(30, $m2->getDureeEffective(), 'l\'admin peut changer la durée d\'une seule mission');
    }

    public function testLeFormulaireDeMissionExigeUneDureeQuandLaPrestationNenAPas(): void
    {
        $this->login($this->createUser('ROLE_ADMIN'));
        $property = $this->createProperty($this->createUser('ROLE_OWNER'));
        $service = $this->createService('Approfondi test', 0)->setDureeAFixer(true);
        $this->em->flush();
        $champs = ['cleaning_request[property]' => $property->getId(), 'cleaning_request[service]' => $service->getId(),
            'cleaning_request[scheduledDate]' => (new \DateTime('+5 days'))->format('Y-m-d'), 'cleaning_request[scheduledTime]' => '09:00'];
        $this->client->request('GET', '/admin/requests/new');
        $this->client->submitForm('Créer la demande', $champs);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('body', 'indiquez la durée de la mission');

        $this->client->submitForm('Créer la demande', $champs + ['cleaning_request[dureeMinutes]' => '210']);
        self::assertResponseRedirects();
        $m = $this->em->getRepository(\App\Entity\CleaningRequest::class)->findOneBy(['service' => $service->getId()]);
        self::assertSame(210, $m?->getDureeEffective());
    }

    public function testLeTempsDeTrajetSepareDeuxMissionsDuMemeAgent(): void
    {
        $agent = $this->createUser('ROLE_CLEANER');
        $owner = $this->createUser('ROLE_OWNER');
        $jour = new \DateTime('+3 days');
        $service = $this->createService('Une heure', 60);
        $a = $this->createMission($this->createProperty($owner), $agent, 'validated', $jour, $service);
        $b = $this->createMission($this->createProperty($owner), $agent, 'validated', $jour, $service);
        $b->setScheduledTime(new \DateTime('11:10'));
        $this->em->flush();

        /** @var OverlapDetector $d */
        $d = static::getContainer()->get(OverlapDetector::class);
        self::assertSame([], $d->overlapsFor($b), 'sans temps de trajet : 10 h–11 h puis 11 h 10, pas de conflit');

        $settings = $this->em->find(CompanySettings::class, CompanySettings::SINGLE_ID);
        if (null === $settings) {
            $settings = new CompanySettings();
            $this->em->persist($settings);
        }
        $settings->setTempsTrajetMinutes(20);
        $this->em->flush();
        self::assertCount(1, $d->overlapsFor($b), '20 min de trajet : 10 minutes ne suffisent pas');
        self::assertStringContainsString('trajet de 20 min compris', (string) $d->warningFor($b));
        self::assertNotNull($a->getId());
    }
}
