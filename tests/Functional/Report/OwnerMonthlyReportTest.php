<?php

namespace App\Tests\Functional\Report;

use App\Entity\CleaningRequest;
use App\Entity\Incident;
use App\Entity\User;
use App\Tests\Support\AppWebTestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

/** Session 4, point A1 : rapport mensuel par propriétaire (aperçu, PDF, e-mail, espace propriétaire, envoi automatique). */
final class OwnerMonthlyReportTest extends AppWebTestCase
{
    private User $owner;
    private User $agent;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = $this->createUser('ROLE_OWNER', ['firstname' => 'Claire']);
        $this->agent = $this->createUser('ROLE_CLEANER', ['firstname' => 'Léa', 'lastname' => 'Nomdefamilleagent']);
    }

    /** Novembre 2026 : 2 ménages terminés (un avec heures réelles), 1 annulé ; 1 ménage d'un autre mois ; 1 d'un autre propriétaire. */
    private function seedNovember(): void
    {
        $p = $this->createProperty($this->owner, ['name' => 'Studio Rapport']);
        $p->setInstructions('Consigne visible');
        $p->setAccessCodesEncrypted('CHIFFRE-NE-DOIT-PAS-SORTIR');
        $done = $this->createMission($p, $this->agent, CleaningRequest::STATUS_COMPLETED, new \DateTime('2026-11-05'));
        $done->setStartedAt(new \DateTimeImmutable('2026-11-05 10:00'));
        $done->setFinishedAt(new \DateTimeImmutable('2026-11-05 11:30'));
        $this->createMission($p, $this->agent, CleaningRequest::STATUS_COMPLETED, new \DateTime('2026-11-20'));
        $this->createMission($p, null, CleaningRequest::STATUS_CANCELLED, new \DateTime('2026-11-25'));
        $this->createMission($p, $this->agent, CleaningRequest::STATUS_COMPLETED, new \DateTime('2026-12-02'));
        $this->em->persist((new Incident())->setMission($done)->setReporter($this->agent)->setDescription('Vitre cassée secrète'));
        $other = $this->createProperty($this->createUser('ROLE_OWNER'), ['name' => 'Logement Autre Client']);
        $this->createMission($other, $this->agent, CleaningRequest::STATUS_COMPLETED, new \DateTime('2026-11-06'));
        $this->em->flush();
    }

    public function testAdminPreviewPdfAndEmail(): void
    {
        $this->seedNovember();
        $this->login($this->createUser('ROLE_ADMIN'));

        $crawler = $this->client->request('GET', '/admin/reports?owner='.$this->owner->getId().'&month=2026-11');
        self::assertResponseIsSuccessful();
        $text = $crawler->filter('[data-report]')->text();
        self::assertStringContainsString('Studio Rapport', $text);
        self::assertStringContainsString('05/11/2026', $text);
        self::assertStringContainsString('20/11/2026', $text);
        self::assertStringNotContainsString('02/12/2026', $text, 'autre mois exclu');
        self::assertStringNotContainsString('Logement Autre Client', $text);
        self::assertStringContainsString('1 h 30', $text, 'heures réelles');
        self::assertSame('2', $crawler->filter('[data-report-total-done]')->text());
        self::assertSame('1', $crawler->filter('[data-report-total-cancelled]')->text());
        foreach (['€', 'Nomdefamilleagent', 'CHIFFRE', 'Vitre cassée', 'code'] as $forbidden) {
            self::assertStringNotContainsStringIgnoringCase($forbidden, $text, $forbidden);
        }
        self::assertStringContainsString('Léa', $text);

        $this->client->request('GET', '/admin/reports/'.$this->owner->getId().'/2026-11/pdf');
        self::assertResponseIsSuccessful();
        self::assertStringStartsWith('application/pdf', (string) $this->client->getResponse()->headers->get('Content-Type'));
        self::assertStringStartsWith('%PDF', (string) $this->client->getInternalResponse()->getContent());

        $this->client->request('POST', '/admin/reports/'.$this->owner->getId().'/2026-11/send', ['_token' => $this->csrf('report_send'.$this->owner->getId().'2026-11')]);
        self::assertResponseRedirects();
        self::assertEmailCount(1);
        $email = self::getMailerMessage();
        self::assertNotNull($email);
        self::assertEmailAddressContains($email, 'To', $this->owner->getEmail());
        self::assertCount(1, $email->getAttachments());

        // Sans jeton : refusé.
        $this->client->request('POST', '/admin/reports/'.$this->owner->getId().'/2026-11/send');
        self::assertResponseStatusCodeSame(403);
    }

    public function testEmptyMonthSaysItClearly(): void
    {
        $this->createProperty($this->owner);
        $this->login($this->createUser('ROLE_ADMIN'));
        $crawler = $this->client->request('GET', '/admin/reports?owner='.$this->owner->getId().'&month=2026-10');
        self::assertStringContainsString('Aucun ménage', $crawler->filter('[data-report]')->text());
    }

    public function testOwnerDownloadsOnlyHisOwnReports(): void
    {
        $this->seedNovember();
        $this->login($this->owner);
        $crawler = $this->client->request('GET', '/owner/reports');
        self::assertResponseIsSuccessful();
        self::assertGreaterThan(0, $crawler->filter('a[href="/owner/reports/2026-11/pdf"]')->count() + $crawler->filter('a[href^="/owner/reports/"]')->count());
        $this->client->request('GET', '/owner/reports/2026-11/pdf');
        self::assertResponseIsSuccessful();
        self::assertStringStartsWith('%PDF', (string) $this->client->getInternalResponse()->getContent());

        // Aucune adresse ne permet de demander le rapport d'un autre propriétaire.
        $this->client->request('GET', '/admin/reports/'.$this->owner->getId().'/2026-11/pdf');
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', '/owner/reports/2026-13/pdf');
        self::assertResponseStatusCodeSame(404);

        $this->login($this->agent);
        $this->client->request('GET', '/owner/reports/2026-11/pdf');
        self::assertResponseStatusCodeSame(403);
    }

    public function testAutomaticSendingIsOffByDefaultAndNeverTwice(): void
    {
        $this->seedNovember();
        $tester = new CommandTester((new Application(static::$kernel))->find('app:owner-reports:send-monthly'));

        $tester->execute(['--month' => '2026-11']);
        self::assertStringContainsString('désactivé', $tester->getDisplay());
        self::assertEmailCount(0);

        $settings = static::getContainer()->get(\App\Service\Company\CompanySettingsProvider::class)->get();
        $settings->setMonthlyReportAutoSend(true);
        if (!$this->em->contains($settings)) {
            $this->em->persist($settings);
        }
        $this->em->flush();

        $tester->execute(['--month' => '2026-11']);
        self::assertSame(0, $tester->getStatusCode());
        $tester->execute(['--month' => '2026-11']);
        self::assertSame(0, $tester->getStatusCode());
        // Un seul rapport envoyé : au propriétaire qui a eu des ménages ; jamais deux fois ; l'autre propriétaire en a un aussi.
        self::assertSame(2, $this->em->getRepository(\App\Entity\OwnerReportDispatch::class)->count([]));
        self::assertStringContainsString('déjà envoyé', $tester->getDisplay());
    }
}
