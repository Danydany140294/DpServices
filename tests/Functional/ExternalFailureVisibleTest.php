<?php

namespace App\Tests\Functional;

use App\Entity\ActivityLog;
use App\Entity\CleaningRequest;
use App\Entity\Devis;
use App\Entity\ProspectionSend;
use App\Service\EmailService;
use App\Service\MistralService;
use App\Service\Sms\SmsSenderInterface;
use App\Tests\Support\AppWebTestCase;

/** Point E26 : une panne externe ne plante pas, n'est pas « envoyée », et se voit. */
final class ExternalFailureVisibleTest extends AppWebTestCase
{
    use \Symfony\Component\Clock\Test\ClockSensitiveTrait;

    /** Session 4, point A4 : les SMS de prospection ne partent que de 8 h à 22 h hors dimanche et jours fériés : heure fixée (mardi 10 h) pour que le test ne dépende pas de l'heure réelle. */
    protected function setUp(): void
    {
        parent::setUp();
        self::mockTime('2026-12-22 10:00:00 Europe/Paris');
    }

    private function failingSms(): void
    {
        static::getContainer()->set(SmsSenderInterface::class, new class implements SmsSenderInterface {
            public function send(string $phone, string $message, bool $marketing = false): void
            {
                throw new \RuntimeException('Échec de l\'envoi du SMS (HTTP 429).');
            }
        });
    }

    private function failingMistral(): void
    {
        $mock = $this->createStub(MistralService::class);
        $mock->method('generate')->willReturn(MistralService::ERROR_RESPONSE);
        static::getContainer()->set(MistralService::class, $mock);
    }

    public function testMissionSmsFailureKeepsNotificationAndIsLoggedForAdmin(): void
    {
        $this->failingSms();
        $agent = $this->createUser('ROLE_CLEANER', ['firstname' => 'Inès']);
        $mission = $this->createMission($this->createProperty($this->createUser('ROLE_OWNER')), null, CleaningRequest::STATUS_PENDING, new \DateTime('+2 days'));
        $this->login($this->createUser('ROLE_ADMIN'));
        $crawler = $this->client->request('GET', '/admin/requests/'.$mission->getId().'/validate');
        $form = $crawler->filter('form[name="cleaning_request"]')->form();
        $form['cleaning_request[assignedCleaner]'] = (string) $agent->getId();
        $this->client->submit($form);

        self::assertSame(CleaningRequest::STATUS_VALIDATED, $this->reload($mission)->getStatus(), 'action faite malgré la panne');
        $logs = $this->em->getRepository(ActivityLog::class)->findBy(['action' => 'Échec d\'envoi SMS']);
        self::assertCount(1, $logs);
        self::assertStringContainsString('Inès', (string) $logs[0]->getDescription());
        self::assertStringContainsString('429', (string) $logs[0]->getDescription());
    }

    public function testProspectionSmsFailureIsRecordedAsErrorNotSent(): void
    {
        $this->failingSms();
        $this->login($this->createUser('ROLE_ADMIN'));
        $lead = $this->createLead(['phone' => '0639980099']);
        $sender = static::getContainer()->get(\App\Service\Prospection\ProspectionSender::class);
        self::assertFalse($sender->isSimulation(), 'PROSPECTION_SIMULATION=0 en test');
        $send = $sender->sendSms($lead, 'Bonjour');
        self::assertSame(ProspectionSend::STATUS_ERROR, $send->getStatus());
        self::assertStringContainsString('429', (string) $send->getReason());
    }

    public function testAiFailureNeverBecomesEmailBody(): void
    {
        $this->failingMistral();
        $this->login($this->createUser('ROLE_ADMIN'));
        $lead = $this->createLead();
        $this->client->request('POST', '/acquisition/campaign/email/'.$lead->getId(), ['_token' => $this->csrf('campaign_email'.$lead->getId()), 'generate_ai' => '1']);
        self::assertResponseRedirects();
        $this->client->followRedirect();
        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('indisponible', $html, 'erreur visible');
        self::assertStringNotContainsString('>'.MistralService::ERROR_RESPONSE.'</textarea>', $html);
    }

    public function testAiInvalidAnswerForQuoteSuggestionIsReported(): void
    {
        $mock = $this->createStub(MistralService::class);
        $mock->method('generate')->willReturn('Voici mes idées : ménage !');
        static::getContainer()->set(MistralService::class, $mock);
        $this->login($this->createUser('ROLE_ADMIN'));
        $lead = $this->createLead();
        $this->client->request('POST', '/acquisition/leads/'.$lead->getId().'/ai-suggest', ['_token' => $this->csrf('lead_ai_suggest'.$lead->getId())]);
        $this->client->followRedirect();
        self::assertStringContainsString('illisible', (string) $this->client->getResponse()->getContent());
    }

    public function testQuoteEmailFailureDoesNotCrashNorMarkSent(): void
    {
        $mock = $this->createStub(EmailService::class);
        $mock->method('sendDevis')->willThrowException(new \RuntimeException('HTTP 500'));
        static::getContainer()->set(EmailService::class, $mock);
        $this->login($this->createUser('ROLE_ADMIN'));
        $lead = $this->createLead();
        $devis = new Devis();
        $devis->setLead($lead)->setStatus('brouillon')->setCreatedAt(new \DateTimeImmutable())->setTotal(50.0);
        $this->em->persist($devis);
        $this->em->flush();
        $this->client->request('POST', '/acquisition/devis/envoyer/'.$devis->getId(), ['_token' => $this->csrf('envoyer'.$devis->getId())]);
        self::assertResponseRedirects();
        $devis = $this->reload($devis);
        self::assertSame('brouillon', $devis->getStatus());
        self::assertNull($devis->getSentAt());
        $this->client->followRedirect();
        self::assertStringContainsString('n&#039;a pas pu être envoyé', (string) $this->client->getResponse()->getContent());
    }
}
