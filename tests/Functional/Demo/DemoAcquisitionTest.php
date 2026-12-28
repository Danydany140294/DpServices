<?php

namespace App\Tests\Functional\Demo;

use App\Command\DemoResetCommand;
use App\Entity\CompanySettings;
use App\Entity\Lead;
use App\Entity\ModeleMessage;
use App\Entity\User;
use App\EventSubscriber\DemoGuardSubscriber;
use App\Service\Acquisition\AFaireAujourdhui;
use App\Service\AppMode;
use App\Service\Demo\DemoDataSeeder;
use App\Service\Demo\DemoSite;
use App\Tests\Support\AppWebTestCase;
use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Étape 2 (28/12/2026) : la démonstration couvre les nouvelles routes de l'acquisition. Réglages en consultation
 * seule, aucune suppression ni création de compte par un visiteur, aucun appel extérieur. Un test par route.
 */
final class DemoAcquisitionTest extends AppWebTestCase
{
    private const JSON = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];

    protected function setUp(): void
    {
        parent::setUp();
        static::getContainer()->get('cache.demo_limiter_test')->clear();
        $c = static::getContainer();
        $t = new CommandTester(new DemoResetCommand(new AppMode(true, true), $c->get(Connection::class), $c->get(DemoDataSeeder::class), 'mot-de-passe-demo', 'test', ''));
        self::assertSame(0, $t->execute([]), $t->getDisplay());
        $this->em->clear();
        (new \ReflectionProperty(DemoSite::class, 'actif'))->setValue($c->get(DemoSite::class), true);
        $admin = $this->em->getRepository(User::class)->findOneBy(['email' => DemoDataSeeder::ADMIN_EMAIL]);
        self::assertInstanceOf(User::class, $admin);
        $this->login($admin);
    }

    private function prospect(): Lead
    {
        $lead = $this->em->getRepository(Lead::class)->findOneBy([], ['id' => 'ASC']);
        self::assertInstanceOf(Lead::class, $lead);

        return $lead;
    }

    private function lectureSeule(): void
    {
        // Retour à la page d'origine ; le message s'affiche sur la page suivante.
        self::assertResponseRedirects();
        $this->client->request('GET', '/acquisition/leads');
        self::assertStringContainsString('rien n’a été modifié', (string) $this->client->getResponse()->getContent());
    }

    public function testReglagesDuScoreEnConsultationSeule(): void
    {
        $avant = $this->em->find(CompanySettings::class, CompanySettings::SINGLE_ID)?->getScoreReglages();
        $this->client->request('GET', '/acquisition/score/reglages');
        self::assertResponseIsSuccessful();
        $this->client->request('POST', '/acquisition/score/reglages', [], [], self::JSON + ['HTTP_X-CSRF-Token' => $this->csrf('score_reglages')], (string) json_encode(['points_ville' => 99]));
        self::assertResponseStatusCodeSame(403);
        self::assertSame(DemoGuardSubscriber::MESSAGE_LECTURE, json_decode((string) $this->client->getResponse()->getContent(), true)['message']);
        $this->em->clear();
        self::assertSame($avant, $this->em->find(CompanySettings::class, CompanySettings::SINGLE_ID)?->getScoreReglages());
    }

    public function testModelesDeMessagesEnConsultationSeule(): void
    {
        $n = $this->em->getRepository(ModeleMessage::class)->count([]);
        $this->client->request('GET', '/acquisition/modeles');
        self::assertResponseIsSuccessful();
        $this->client->request('POST', '/acquisition/modeles', [], [], self::JSON + ['HTTP_X-CSRF-Token' => $this->csrf('modeles')], (string) json_encode(['nom' => 'Visiteur', 'canal' => 'email', 'corps' => 'Bonjour']));
        self::assertResponseStatusCodeSame(403);
        self::assertSame($n, $this->em->getRepository(ModeleMessage::class)->count([]));
    }

    public function testSuppressionDUnModeleRefusee(): void
    {
        $m = (new ModeleMessage())->setNom('Modèle de la démo (fictif)')->setCorps('Bonjour {prenom}');
        $this->em->persist($m);
        $this->em->flush();
        $this->client->request('POST', '/acquisition/modeles/'.$m->getId().'/supprimer', ['_token' => $this->csrf('modeles')]);
        $this->lectureSeule();
        $this->em->clear();
        self::assertNotNull($this->em->find(ModeleMessage::class, $m->getId()));
    }

    public function testPageDesModelesEnConsultationSeule(): void
    {
        $this->client->request('GET', '/acquisition/modeles');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-demo-lecture]');
    }

    public function testCreationDUnModeleParLaPageRefusee(): void
    {
        $n = $this->em->getRepository(ModeleMessage::class)->count([]);
        $this->client->request('GET', '/acquisition/modeles/nouveau');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-demo-lecture]');
        $this->client->request('POST', '/acquisition/modeles/nouveau', ['_token' => $this->csrf('modeles'), 'nom' => 'Visiteur', 'canal' => 'email', 'corps' => 'Bonjour']);
        $this->lectureSeule();
        self::assertSame($n, $this->em->getRepository(ModeleMessage::class)->count([]));
    }

    public function testModificationDUnModeleParLaPageRefusee(): void
    {
        $m = (new ModeleMessage())->setNom('Modèle de la démo (fictif)')->setCorps('Bonjour {prenom}');
        $this->em->persist($m);
        $this->em->flush();
        $this->client->request('GET', '/acquisition/modeles/'.$m->getId().'/modifier');
        self::assertResponseIsSuccessful();
        $this->client->request('POST', '/acquisition/modeles/'.$m->getId().'/modifier', ['_token' => $this->csrf('modeles'), 'nom' => 'Changé', 'canal' => 'email', 'corps' => 'Autre']);
        $this->lectureSeule();
        $this->em->clear();
        self::assertSame('Modèle de la démo (fictif)', $this->em->find(ModeleMessage::class, $m->getId())?->getNom());
    }

    public function testPageDeConservationSimulationSeulement(): void
    {
        $n = $this->em->getRepository(Lead::class)->count([]);
        $this->client->request('GET', '/admin/parametres/conservation-prospects?mois=6');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-demo-lecture]');
        self::assertSelectorExists('[data-cons-simulation]');
        self::assertSame($n, $this->em->getRepository(Lead::class)->count([]));
    }

    public function testActivationDeLaConservationRefusee(): void
    {
        $this->client->request('POST', '/admin/parametres/conservation-prospects', ['_token' => $this->csrf('conservation_prospects'), 'mois' => 24]);
        $this->lectureSeule();
        $this->em->clear();
        self::assertNull($this->em->find(CompanySettings::class, CompanySettings::SINGLE_ID)?->getProspectConservationMois());
    }

    public function testSimulationDeConservationSansEffacement(): void
    {
        $n = $this->em->getRepository(Lead::class)->count([]);
        $this->client->request('GET', '/acquisition/donnees/conservation.json?mois=6');
        self::assertResponseIsSuccessful();
        self::assertSame($n, $this->em->getRepository(Lead::class)->count([]), 'simulation seulement');
    }

    public function testEffacementDUnProspectRefuse(): void
    {
        $lead = $this->prospect();
        $this->client->request('POST', '/acquisition/leads/'.$lead->getId().'/effacer', ['_token' => $this->csrf('lead_effacer'.$lead->getId()), 'opposition' => '1'], [], ['HTTP_REFERER' => 'http://localhost/acquisition/leads/'.$lead->getId()]);
        self::assertResponseRedirects('/acquisition/leads/'.$lead->getId());
        $this->lectureSeule();
        $this->em->clear();
        self::assertSame($lead->getCompanyName(), $this->em->find(Lead::class, $lead->getId())?->getCompanyName());
    }

    public function testExportDesDonneesDUnProspectFictif(): void
    {
        $lead = $this->prospect();
        $this->client->request('GET', '/acquisition/leads/'.$lead->getId().'/donnees');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString((string) $lead->getCompanyName(), (string) $this->client->getResponse()->getContent());
    }

    public function testFusionRefuseeApercuVisible(): void
    {
        $leads = $this->em->getRepository(Lead::class)->findBy([], ['id' => 'ASC'], 2);
        self::assertCount(2, $leads);
        [$a, $b] = $leads;
        $this->client->request('GET', '/acquisition/leads/'.$a->getId().'/fusion/'.$b->getId());
        self::assertResponseIsSuccessful();
        $this->client->request('POST', '/acquisition/leads/'.$a->getId().'/fusion/'.$b->getId(), ['_token' => $this->csrf('lead_fusion'.$a->getId().'-'.$b->getId())]);
        $this->lectureSeule();
        $this->em->clear();
        self::assertNotNull($this->em->find(Lead::class, $b->getId()));
    }

    public function testConversionEnClientRefuseeAucunCompteCree(): void
    {
        $lead = $this->prospect();
        $comptes = $this->em->getRepository(User::class)->count([]);
        $this->client->request('GET', '/acquisition/leads/'.$lead->getId().'/convert/apercu');
        self::assertResponseIsSuccessful();
        $this->client->request('POST', '/acquisition/leads/'.$lead->getId().'/convert', ['_token' => $this->csrf('lead_convert'.$lead->getId()), 'email' => 'visiteur@exemple.test']);
        $this->lectureSeule();
        self::assertSame($comptes, $this->em->getRepository(User::class)->count([]), 'aucune coordonnée d’un visiteur gardée dans un compte');
    }

    public function testJeuDeDemoVivantPourChaqueEcran(): void
    {
        $this->client->request('GET', '/acquisition/a-faire.json');
        self::assertResponseIsSuccessful();
        $types = array_unique(array_column(json_decode((string) $this->client->getResponse()->getContent(), true)['lignes'] ?? json_decode((string) $this->client->getResponse()->getContent(), true), 'type'));
        foreach ([AFaireAujourdhui::VITRINE, AFaireAujourdhui::RELANCE_RETARD, AFaireAujourdhui::RELANCE_JOUR, AFaireAujourdhui::DEVIS_SANS_REPONSE, AFaireAujourdhui::DEVIS_EXPIRE, AFaireAujourdhui::SANS_ACTION] as $t) {
            self::assertContains($t, $types, $t);
        }
        $etapes = array_count_values(array_map(static fn (Lead $l) => $l->getStatus(), $this->em->getRepository(Lead::class)->findAll()));
        foreach (Lead::STATUSES as $e) {
            self::assertArrayHasKey($e, $etapes, 'au moins un prospect à l’étape '.$e);
        }
        self::assertNotEmpty($this->em->getRepository(Lead::class)->findBy(['status' => 'LOST'])[0]->getLostReason());
        $this->client->request('GET', '/acquisition/chiffres.json');
        $c = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertGreaterThan(0, $c['devis_envoyes']);
        self::assertGreaterThan(0, $c['montant_en_attente']);
    }

    public function testRechercheDeLieuxSansAppelExterieur(): void
    {
        // En démo, AppMode simule tout : le service rend des exemples fictifs sans appeler OpenStreetMap.
        $this->client->request('GET', '/acquisition/leads/search', ['query' => 'conciergerie airbnb', 'city' => 'Ville fictive']);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('(exemple)', (string) $this->client->getResponse()->getContent());
    }
}
