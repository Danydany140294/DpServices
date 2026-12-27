<?php

namespace App\Tests\Functional\Vitrine;

use App\Entity\CompanySettings;
use App\Entity\Lead;
use App\Entity\LeadActivity;
use App\Entity\ProspectionSend;
use App\Entity\Sector;
use App\Entity\Vitrine;
use App\Service\Prospection\ProspectionSender;
use App\Service\Sector\SecteurChoix;
use App\Service\Vitrine\VitrineRetention;
use App\Tests\Support\AppWebTestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Partie 5 (27/12/2026) : e-mail aux admins (réglable), statut « Hors zone » jamais prospecté,
 * effacement des demandes sans suite après 12 mois (désactivé par défaut, simulation), durée sur la page
 * Confidentialité, secteurs tirés des réglages (aucune ville écrite dans le code).
 */
final class VitrineDecisionsTest extends AppWebTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->em->getConnection()->executeStatement('DELETE FROM vitrine');
        static::getContainer()->get('cache.vitrine_limiter_test')->clear();
    }

    protected function tearDown(): void
    {
        $this->em->getConnection()->executeStatement('DELETE FROM vitrine');
        parent::tearDown();
    }

    private function reglages(bool $email = true, bool $purge = false): void
    {
        $this->em->clear(); // la vitrine lue par la requête précédente ne doit pas gêner celle qu'on recrée
        $c = $this->em->find(CompanySettings::class, CompanySettings::SINGLE_ID) ?? new CompanySettings();
        $c->setPhone('04 00 00 00 00')->setEmail('contact@exemple.test')->setAddress('1 rue de l’Exemple')->setSiret('000 000 000 00000')
            ->setVitrineEmailAdmins($email)->setVitrinePurgeEnabled($purge);
        $this->em->persist($c);
        $v = (new Vitrine())->setEditeur('Entreprise Test')->setDirecteurPublication('Personne Test')->setHebergeurNom('Hébergeur Test')
            ->setHebergeurAdresse('2 rue de l’Hébergeur')->setHebergeurTelephone('01 00 00 00 00')->setZoneCodesPostaux('34')->setPubliee(true);
        $this->em->persist($v);
        $this->em->flush();
        $this->em->clear();
    }

    /** @param array<string, ?string> $o */
    private function envoyer(array $o): void
    {
        $crawler = $this->client->request('GET', '/?cp='.($o['cp'] ?? '34000'));
        $token = $crawler->filter('input[name="_token"]')->attr('value');
        $data = array_merge(['_token' => $token, 't' => (string) (time() - 10), 'cp' => '34000', 'nom' => 'Visiteur Secret', 'telephone' => '', 'email' => '', 'besoin' => 'Ménage.', 'accord' => '1', 'site_web' => ''], $o);
        $this->client->request('POST', '/devis', array_filter($data, static fn ($v) => null !== $v));
    }

    public function testEmailAuxAdminsSansDonneePersonnelleEtReglable(): void
    {
        $admin = $this->createUser('ROLE_ADMIN');
        $this->reglages(true);
        $this->envoyer(['email' => 'demande'.uniqid().'@exemple.test']);
        self::assertResponseRedirects('/#devis');
        $envoyes = array_filter(self::getMailerMessages(), fn ($m) => str_contains((string) $m->getSubject(), 'Vitrine'));
        self::assertNotEmpty($envoyes);
        $pourAdmin = array_filter($envoyes, fn ($m) => $m->getTo()[0]->getAddress() === $admin->getEmail());
        self::assertCount(1, $pourAdmin);
        $texte = (string) array_values($pourAdmin)[0]->getTextBody();
        self::assertStringContainsString('34000', $texte);
        self::assertStringNotContainsString('Visiteur Secret', $texte, 'ni nom, ni coordonnées du visiteur');

        $this->em->getConnection()->executeStatement('DELETE FROM vitrine');
        static::getContainer()->get('cache.vitrine_limiter_test')->clear();
        $this->reglages(false);
        $avant = \count(self::getMailerMessages());
        $this->envoyer(['email' => 'autre'.uniqid().'@exemple.test']);
        self::assertResponseRedirects('/#devis');
        self::assertCount($avant, self::getMailerMessages(), 'option décochée : aucun e-mail');
    }

    public function testHorsZoneStatutAPartJamaisProspecte(): void
    {
        $this->reglages();
        $email = 'loin'.uniqid().'@exemple.test';
        $this->envoyer(['cp' => '75011', 'email' => $email, 'nom' => null]);
        $lead = $this->em->getRepository(Lead::class)->findOneBy(['email' => $email]);
        self::assertSame(Lead::STATUS_HORS_ZONE, $lead?->getStatus());
        $lead->setProspectType(Lead::TYPE_PROFESSIONAL);
        $sender = static::getContainer()->get(ProspectionSender::class);
        self::assertStringContainsString('hors zone', (string) $sender->blockReason($lead, ProspectionSend::CHANNEL_EMAIL, 'Objet', 'Texte'));
        self::assertStringContainsString('hors zone', (string) $sender->blockReason($lead, ProspectionSend::CHANNEL_SMS, null, 'Texte'));

        $this->login($this->createUser('ROLE_ADMIN'));
        $this->client->request('GET', '/acquisition/leads/'.$lead->getId());
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Hors zone');
    }

    private function demande(string $source, string $statut, string $creee): Lead
    {
        $l = $this->createLead(['status' => $statut]);
        $l->setSource($source);
        $this->em->flush();
        $this->em->getConnection()->executeStatement('UPDATE lead SET created_at = ? WHERE id = ?', [(new \DateTimeImmutable($creee))->format('Y-m-d H:i:s'), $l->getId()]);

        return $l;
    }

    public function testEffacementDesDemandesSansSuiteApresDouzeMois(): void
    {
        $this->reglages(true, false);
        $vieille = $this->demande('vitrine', 'NEW', '-13 months');
        $devis = $this->createDevis($vieille);
        $this->em->getConnection()->executeStatement('UPDATE devis SET created_at = ? WHERE id = ?', [(new \DateTimeImmutable('-13 months'))->format('Y-m-d H:i:s'), $devis->getId()]);
        $horsZone = $this->demande('vitrine-hors-zone', Lead::STATUS_HORS_ZONE, '-14 months');
        $client = $this->demande('vitrine', 'CLIENT', '-20 months');
        $recente = $this->demande('vitrine', 'CONTACTED', '-13 months');
        $this->em->persist((new LeadActivity())->setLead($this->reload($recente))->setType('call')->setActivityDate(new \DateTimeImmutable('-2 months'))->setNote('Appel'));
        $autreSource = $this->demande('Démo', 'NEW', '-24 months');
        $this->em->flush();

        $ids = array_column(static::getContainer()->get(VitrineRetention::class)->candidates(), 'id');
        sort($ids);
        $attendu = [$vieille->getId(), $horsZone->getId()];
        sort($attendu);
        self::assertSame($attendu, $ids, 'client, échange récent et autre source : jamais effacés');

        $sim = new CommandTester((new Application(static::$kernel))->find('app:vitrine:purger-demandes'));
        $sim->execute([]);
        self::assertStringContainsString('Simulation', $sim->getDisplay());
        $off = new CommandTester((new Application(static::$kernel))->find('app:vitrine:purger-demandes'));
        $off->execute(['--appliquer' => true]);
        self::assertStringContainsString('Option désactivée', $off->getDisplay());
        $this->em->clear();
        self::assertNotNull($this->em->find(Lead::class, $vieille->getId()));

        $c = $this->em->find(CompanySettings::class, CompanySettings::SINGLE_ID);
        $c->setVitrinePurgeEnabled(true);
        $this->em->flush();
        $on = new CommandTester((new Application(static::$kernel))->find('app:vitrine:purger-demandes'));
        $on->execute(['--appliquer' => true]);
        self::assertStringContainsString('2 demande(s) effacée(s)', $on->getDisplay());
        $this->em->clear();
        self::assertNull($this->em->find(Lead::class, $vieille->getId()));
        self::assertNull($this->em->find(Lead::class, $horsZone->getId()));
        foreach ([$client, $recente, $autreSource] as $l) {
            self::assertNotNull($this->em->find(Lead::class, $l->getId()));
        }
    }

    public function testDureeAfficheeSurLaPageConfidentialiteSeulementSiActive(): void
    {
        $this->reglages(true, false);
        // LOT 12 (A1) : la confidentialité est sur sa propre page.
        $this->client->request('GET', '/mentions-legales');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[data-conservation]');
        $c = $this->em->find(CompanySettings::class, CompanySettings::SINGLE_ID);
        $c->setVitrinePurgeEnabled(true);
        $this->em->flush();
        $this->client->request('GET', '/mentions-legales');
        self::assertSelectorTextContains('[data-conservation]', '12 mois après notre dernier échange');
    }

    public function testLesSecteursViennentDesReglages(): void
    {
        $this->em->persist(new Sector('La Réunion', 'Indian/Reunion'));
        $this->em->flush();
        $choix = static::getContainer()->get(SecteurChoix::class)->choix();
        self::assertSame('la reunion', $choix['La Réunion'] ?? null);
        self::assertContains('secteur-ancien', static::getContainer()->get(SecteurChoix::class)->choix('secteur-ancien'), 'une valeur déjà enregistrée reste proposée');

        $this->login($this->createUser('ROLE_ADMIN'));
        $crawler = $this->client->request('GET', '/admin/properties/new');
        self::assertResponseIsSuccessful();
        self::assertContains('la reunion', $crawler->filter('select[name$="[sector]"] option')->each(fn ($o) => $o->attr('value')));
    }
}
