<?php

namespace App\Tests\Functional\Prospection;

use App\Entity\Lead;
use App\Entity\LeadActivity;
use App\Entity\ProspectionSend;
use App\Entity\ProspectOpposition;
use App\Service\Prospection\ProspectionSender;
use App\Service\Prospection\UnsubscribeSigner;
use App\Tests\Support\AppWebTestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Décision 5 : prospection réservée aux professionnels, plafonds quotidiens,
 * opposition durable, désinscription signée, traçabilité.
 */
final class ProspectionRulesTest extends AppWebTestCase
{
    use \Symfony\Component\Clock\Test\ClockSensitiveTrait;

    /** Session 4, point A4 : les SMS de prospection ne partent que de 8 h à 22 h hors dimanche et jours fériés : heure fixée (mardi 10 h) pour que le test ne dépende pas de l'heure réelle. */
    protected function setUp(): void
    {
        parent::setUp();
        self::mockTime('2026-12-22 10:00:00 Europe/Paris');
    }

    private function sender(): ProspectionSender
    {
        return static::getContainer()->get(ProspectionSender::class);
    }

    private function sends(string $status): array
    {
        return $this->em->getRepository(ProspectionSend::class)->findBy(['status' => $status], ['id' => 'ASC']); // ordre fixé (session 4)
    }

    public function testIndividualOrUnknownTypeIsBlocked(): void
    {
        $individual = $this->createLead(['type' => Lead::TYPE_INDIVIDUAL]);
        $unknown = $this->createLead(['type' => Lead::TYPE_UNKNOWN]);

        self::assertSame(ProspectionSend::STATUS_BLOCKED, $this->sender()->sendEmail($individual, 'Objet', 'Bonjour')->getStatus());
        self::assertSame(ProspectionSend::STATUS_BLOCKED, $this->sender()->sendSms($unknown, 'Bonjour')->getStatus());
        self::assertStringContainsString('Particulier', $this->sends(ProspectionSend::STATUS_BLOCKED)[0]->getReason());
        self::assertEmailCount(0);
        self::assertSame([], $this->sms()->getSent());
    }

    public function testProfessionalEmailCarriesInformationAndSignedUnsubscribeLink(): void
    {
        $lead = $this->createLead(['company' => 'Conciergerie Test']);
        $send = $this->sender()->sendEmail($lead, 'Nos services', 'Bonjour,');

        self::assertSame(ProspectionSend::STATUS_SENT, $send->getStatus());
        self::assertEmailCount(1);
        $email = self::getMailerMessage();
        $sig = static::getContainer()->get(UnsubscribeSigner::class)->sign($send->getId());
        self::assertStringContainsString('/stop/'.$send->getId().'/'.$sig, $email->getTextBody());
        self::assertStringContainsString('Conciergerie Test est référencée publiquement comme professionnel', $email->getTextBody());
        self::assertSame('<http://localhost/stop/'.$send->getId().'/'.$sig.'>', $email->getHeaders()->get('List-Unsubscribe')->getBodyAsString());
    }

    public function testSmsContainsStopLink(): void
    {
        $send = $this->sender()->sendSms($this->createLead(), 'Bonjour, ménage pro ?');
        self::assertSame(ProspectionSend::STATUS_SENT, $send->getStatus());
        // Session 4, point A4 : mention STOP de Brevo puis lien de désinscription.
        self::assertStringContainsString('STOP au [STOP_CODE] ou : http://localhost/stop/'.$send->getId().'/', $this->sms()->getSent()[0]['message']);
    }

    public function testDailyCapsAreEnforced(): void
    {
        for ($i = 0; $i < 10; ++$i) {
            self::assertSame(ProspectionSend::STATUS_SENT, $this->sender()->sendEmail($this->createLead(), 'Objet', 'Message')->getStatus());
        }
        $eleventh = $this->sender()->sendEmail($this->createLead(), 'Objet', 'Message');
        self::assertSame(ProspectionSend::STATUS_BLOCKED, $eleventh->getStatus());
        self::assertStringContainsString('Plafond quotidien', $eleventh->getReason());
        self::assertEmailCount(10);

        for ($i = 0; $i < 15; ++$i) {
            $this->sender()->sendSms($this->createLead(), 'Message');
        }
        self::assertSame(ProspectionSend::STATUS_BLOCKED, $this->sender()->sendSms($this->createLead(), 'Message')->getStatus());
        self::assertCount(15, $this->sms()->getSent());
        self::assertSame(0, $this->sender()->remainingToday(ProspectionSend::CHANNEL_SMS));
    }

    public function testScheduledFollowUpRespectsCapAndRules(): void
    {
        for ($i = 0; $i < 12; ++$i) {
            $this->createLead(['status' => 'TO_FOLLOW_UP']);
        }
        $this->createLead(['status' => 'TO_FOLLOW_UP', 'type' => Lead::TYPE_INDIVIDUAL]);

        $tester = new CommandTester((new Application(self::$kernel))->find('app:monthly-follow-up'));
        // SUITE B8 : sans --envoyer, rien ne part.
        $tester->execute([]);
        self::assertEmailCount(0);
        self::assertStringContainsString('Aperçu seulement', $tester->getDisplay());
        $tester->execute(['--envoyer' => true]);
        $tester->assertCommandIsSuccessful();

        self::assertEmailCount(10);
        self::assertCount(10, $this->sends(ProspectionSend::STATUS_SENT));
        self::assertStringContainsString('Plafond quotidien atteint', $tester->getDisplay());
    }

    public function testUnsubscribeLinkAddsToOppositionListThatSurvivesDeletionAndReimport(): void
    {
        $lead = $this->createLead(['email' => 'Patron@Exemple.test', 'phone' => '06 39 98 00 42']);
        $send = $this->sender()->sendEmail($lead, 'Objet', 'Message');
        $url = '/stop/'.$send->getId().'/'.static::getContainer()->get(UnsubscribeSigner::class)->sign($send->getId());

        // Un aperçu (GET) ne désinscrit pas.
        $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();
        self::assertSame(0, $this->em->getRepository(ProspectOpposition::class)->count([]));

        $this->client->request('POST', $url);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'vous ne recevrez plus');
        self::assertTrue($this->reload($lead)->isDoNotContact());
        self::assertSame(2, $this->em->getRepository(ProspectOpposition::class)->count([]));

        // Suppression puis réimport : toujours bloqué, et marqué d'office.
        $this->em->remove($this->reload($lead));
        $this->em->flush();
        $again = $this->createLead(['email' => 'patron@exemple.test', 'phone' => '+33639980042']);
        self::assertTrue($again->isDoNotContact());
        $again->setDoNotContact(false);
        $this->em->flush();
        $blocked = $this->sender()->sendSms($again, 'Message');
        self::assertSame(ProspectionSend::STATUS_BLOCKED, $blocked->getStatus());
        self::assertStringContainsString('opposition', $blocked->getReason());
    }

    public function testForgedUnsubscribeLinkIsRejected(): void
    {
        $send = $this->sender()->sendEmail($this->createLead(), 'Objet', 'Message');
        $this->client->request('POST', '/stop/'.$send->getId().'/0000000000000000');
        self::assertResponseStatusCodeSame(404);
        self::assertSame(0, $this->em->getRepository(ProspectOpposition::class)->count([]));
    }

    public function testAdminDoNotContactButton(): void
    {
        $admin = $this->createUser('ROLE_ADMIN');
        $lead = $this->createLead();
        $this->login($admin);
        $this->client->request('POST', '/acquisition/leads/'.$lead->getId().'/do-not-contact');
        self::assertResponseStatusCodeSame(403, 'Sans jeton CSRF');

        $this->client->request('POST', '/acquisition/leads/'.$lead->getId().'/do-not-contact', ['_token' => $this->csrf('lead_do_not_contact'.$lead->getId())]);
        self::assertResponseRedirects();
        self::assertTrue($this->reload($lead)->isDoNotContact());
        self::assertSame(ProspectionSend::STATUS_BLOCKED, $this->sender()->sendEmail($this->reload($lead), 'Objet', 'Message')->getStatus());
    }

    public function testCampaignScreenUsesTheGuardAndTracesTheSend(): void
    {
        $admin = $this->createUser('ROLE_ADMIN');
        $individual = $this->createLead(['type' => Lead::TYPE_INDIVIDUAL]);
        $this->login($admin);

        $this->client->request('GET', '/acquisition/campaign/email/'.$individual->getId());
        self::assertSelectorTextContains('body', 'Envoi impossible');

        $this->client->request('POST', '/acquisition/campaign/email/'.$individual->getId(), [
            '_token' => $this->csrf('campaign_email'.$individual->getId()),
            'subject' => 'Objet', 'body' => 'Bonjour', 'confirmed' => '1',
        ]);
        self::assertEmailCount(0);
        self::assertCount(1, $this->sends(ProspectionSend::STATUS_BLOCKED));
        self::assertCount(0, $this->em->getRepository(LeadActivity::class)->findBy(['lead' => $individual]));

        $this->client->request('GET', '/acquisition/prospection/journal');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Bloqué');
    }

    public function testSimulationModeSendsNothingButTraces(): void
    {
        $sender = new ProspectionSender(
            $this->em,
            static::getContainer()->get(\App\Repository\ProspectionSendRepository::class),
            static::getContainer()->get(\App\Repository\ProspectOppositionRepository::class),
            static::getContainer()->get(\App\Service\LeadEmailService::class),
            static::getContainer()->get(\App\Service\LeadSmsService::class),
            static::getContainer()->get(UnsubscribeSigner::class),
            static::getContainer()->get('router'),
            new \App\Service\AppMode(false, false),
            new \Psr\Log\NullLogger(),
            10, 15, true,
            static::getContainer()->get(\App\Service\Sms\MarketingSmsHours::class),
        );
        self::assertSame(ProspectionSend::STATUS_SIMULATED, $sender->sendEmail($this->createLead(), 'Objet', 'Message')->getStatus());
        self::assertEmailCount(0);
        self::assertSame(9, $sender->remainingToday(ProspectionSend::CHANNEL_EMAIL), 'Un envoi simulé compte dans le plafond');
    }
}
