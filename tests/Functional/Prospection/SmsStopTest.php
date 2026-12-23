<?php

namespace App\Tests\Functional\Prospection;

use App\Entity\CleaningRequest;
use App\Entity\ProspectionSend;
use App\Entity\ProspectOpposition;
use App\Service\NotificationService;
use App\Service\Prospection\ProspectionSender;
use App\Service\Prospection\SmsStopWebhookHandler;
use App\Tests\Support\AppWebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/** Session 4, point A4 : STOP par SMS (mention, horaires, webhook Brevo). */
final class SmsStopTest extends AppWebTestCase
{
    use ClockSensitiveTrait;

    private const SECRET = 'secret-de-test-webhook-sms-0123456789';

    private function sender(): ProspectionSender
    {
        return static::getContainer()->get(ProspectionSender::class);
    }

    public function testProspectionSmsIsMarketingWithStopMentionAndLink(): void
    {
        self::mockTime('2026-12-22 10:00:00 Europe/Paris'); // mardi
        $send = $this->sender()->sendSms($this->createLead(), 'Bonjour, ménage pro ?');
        self::assertSame(ProspectionSend::STATUS_SENT, $send->getStatus());
        $sent = $this->sms()->getSent()[0];
        self::assertTrue($sent['marketing']);
        self::assertStringContainsString('STOP au [STOP_CODE]', $sent['message']);
        self::assertStringContainsString('http://localhost/stop/'.$send->getId().'/', $sent['message']);
    }

    /** @return iterable<string, array{string, bool}> */
    public static function hours(): iterable
    {
        yield 'mardi 8 h' => ['2026-12-22 08:00:00', true];
        yield 'mardi 21 h 59' => ['2026-12-22 21:59:00', true];
        yield 'mardi 22 h' => ['2026-12-22 22:00:00', false];
        yield 'mardi 7 h 59' => ['2026-12-22 07:59:00', false];
        yield 'samedi midi' => ['2026-12-26 12:00:00', true];
        yield 'dimanche midi' => ['2026-12-27 12:00:00', false];
        yield 'Noël (vendredi)' => ['2026-12-25 12:00:00', false];
        yield '1er janvier' => ['2027-01-01 12:00:00', false];
        yield 'lundi de Pâques 2027' => ['2027-03-29 12:00:00', false];
        yield 'Ascension 2027' => ['2027-05-06 12:00:00', false];
        yield 'lundi de Pentecôte 2027' => ['2027-05-17 12:00:00', false];
        yield '14 juillet 2027 (mercredi)' => ['2027-07-14 12:00:00', false];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('hours')]
    public function testMarketingHours(string $when, bool $allowed): void
    {
        self::mockTime($when.' Europe/Paris');
        $send = $this->sender()->sendSms($this->createLead(), 'Bonjour');
        if ($allowed) {
            self::assertSame(ProspectionSend::STATUS_SENT, $send->getStatus());
        } else {
            self::assertSame(ProspectionSend::STATUS_BLOCKED, $send->getStatus());
            self::assertStringContainsString('horaires', (string) $send->getReason());
            self::assertSame([], $this->sms()->getSent());
        }
    }

    public function testMissionSmsStaysTransactionalAndIsNeverBlockedByStop(): void
    {
        self::mockTime('2026-12-27 23:30:00 Europe/Paris'); // dimanche soir
        $agent = $this->createUser('ROLE_CLEANER', ['phone' => '0612345678']);
        $this->post(['msg_status' => 'replied', 'reply' => 'STOP', 'to' => '33612345678']);
        self::assertSame(1, $this->em->getRepository(ProspectOpposition::class)->count([]));

        $mission = $this->createMission($this->createProperty($this->createUser('ROLE_OWNER')), $agent, CleaningRequest::STATUS_VALIDATED, new \DateTime('+1 day'));
        static::getContainer()->get(NotificationService::class)->notifyMissionAssigned($agent, $mission, '/calendar');
        $sent = $this->sms()->getSent();
        self::assertCount(1, $sent);
        self::assertFalse($sent[0]['marketing']);
        self::assertStringNotContainsString('STOP', $sent[0]['message']);
    }

    /** @param array<string, mixed> $payload */
    private function post(array $payload, ?string $token = self::SECRET): void
    {
        $headers = ['CONTENT_TYPE' => 'application/json'];
        if (null !== $token) {
            $headers['HTTP_X_WEBHOOK_TOKEN'] = $token;
        }
        $this->client->request('POST', '/webhook/brevo/sms', [], [], $headers, json_encode($payload + ['id' => 1, 'messageId' => 42, 'date' => '2026-12-22 10:00:00']));
    }

    private function oppositions(): int
    {
        return $this->em->getRepository(ProspectOpposition::class)->count(['kind' => ProspectOpposition::KIND_PHONE]);
    }

    public function testWebhookRefusesWrongOrMissingToken(): void
    {
        $this->post(['msg_status' => 'unsubscribed', 'to' => '33612345678'], 'mauvais');
        self::assertResponseStatusCodeSame(403);
        $this->post(['msg_status' => 'unsubscribed', 'to' => '33612345678'], null);
        self::assertResponseStatusCodeSame(403);
        self::assertSame(0, $this->oppositions());
    }

    public function testWebhookDisabledWhenNotConfigured(): void
    {
        static::getContainer()->set(SmsStopWebhookHandler::class, new SmsStopWebhookHandler(
            static::getContainer()->get(\App\Service\Prospection\OppositionService::class),
            static::getContainer()->get(\App\Service\AppMode::class),
            static::getContainer()->get(\App\Service\ActivityLogService::class),
            new \Psr\Log\NullLogger(),
            '',
        ));
        $this->post(['msg_status' => 'unsubscribed', 'to' => '33612345678'], '');
        self::assertResponseStatusCodeSame(404);
        self::assertSame(0, $this->oppositions());
    }

    public function testWebhookDisabledInDemoEvenWithSecret(): void
    {
        static::getContainer()->set(SmsStopWebhookHandler::class, new SmsStopWebhookHandler(
            static::getContainer()->get(\App\Service\Prospection\OppositionService::class),
            new \App\Service\AppMode(true, true),
            static::getContainer()->get(\App\Service\ActivityLogService::class),
            new \Psr\Log\NullLogger(),
            self::SECRET,
        ));
        $this->post(['msg_status' => 'unsubscribed', 'to' => '33612345678']);
        self::assertResponseStatusCodeSame(404);
        self::assertSame(0, $this->oppositions());
    }

    public function testStopReplyAndUnsubscribeAddOppositionOnlyOnce(): void
    {
        $this->post(['msg_status' => 'replied', 'reply' => ' stop ', 'to' => '33612345678']);
        self::assertResponseIsSuccessful();
        $this->post(['msg_status' => 'replied', 'reply' => 'STOP', 'to' => '33612345678']);
        $this->post(['msg_status' => 'unsubscribed', 'to' => '+33612345678']);
        self::assertSame(1, $this->oppositions(), 'un seul enregistrement même si l\'événement arrive plusieurs fois');

        $lead = $this->createLead(['phone' => '06 12 34 56 78']);
        self::mockTime('2026-12-22 10:00:00 Europe/Paris');
        self::assertSame(ProspectionSend::STATUS_BLOCKED, $this->sender()->sendSms($lead, 'Bonjour')->getStatus());

        $this->post(['msg_status' => 'unsubscribed', 'to' => '33699999999']);
        self::assertSame(2, $this->oppositions());
        $this->post(['msg_status' => 'replied', 'reply' => 'Merci, à demain', 'to' => '33688888888']);
        $this->post(['msg_status' => 'delivered', 'to' => '33677777777']);
        self::assertSame(2, $this->oppositions(), 'une autre réponse ou un autre événement ne change rien');
        self::assertResponseIsSuccessful();
    }

    public function testWebhookRejectsInvalidBody(): void
    {
        $this->client->request('POST', '/webhook/brevo/sms', [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_WEBHOOK_TOKEN' => self::SECRET], 'pas du json');
        self::assertResponseStatusCodeSame(400);
    }
}
