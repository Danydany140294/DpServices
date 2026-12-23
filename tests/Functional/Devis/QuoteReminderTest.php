<?php

namespace App\Tests\Functional\Devis;

use App\Entity\Devis;
use App\Entity\Lead;
use App\Entity\ProspectionSend;
use App\Service\Company\CompanySettingsProvider;
use App\Service\Prospection\OppositionService;
use App\Tests\Support\AppWebTestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

/** Session 4, point A2 : relances automatiques des devis sans réponse. */
final class QuoteReminderTest extends AppWebTestCase
{
    private function sentDevis(Lead $lead, string $sentAgo): Devis
    {
        $d = $this->createDevis($lead);
        $d->setStatus('envoye')->setSentAt(new \DateTimeImmutable($sentAgo));
        $this->em->flush();

        return $d;
    }

    private function enable(): void
    {
        $s = static::getContainer()->get(CompanySettingsProvider::class)->get();
        $s->setQuoteReminderEnabled(true);
        if (!$this->em->contains($s)) {
            $this->em->persist($s);
        }
        $this->em->flush();
    }

    private function runCommand(): CommandTester
    {
        $t = new CommandTester((new Application(static::$kernel))->find('app:quote-reminders:send'));
        $t->execute([]);
        self::assertSame(0, $t->getStatusCode(), $t->getDisplay());

        return $t;
    }

    /** @return list<ProspectionSend> */
    private function reminders(): array
    {
        return $this->em->getRepository(ProspectionSend::class)->findBy(['origin' => 'relance'], ['id' => 'ASC']);
    }

    public function testDisabledByDefault(): void
    {
        $this->sentDevis($this->createLead(), '-8 days');
        self::assertStringContainsString('désactivé', $this->runCommand()->getDisplay());
        self::assertSame([], $this->reminders());
        self::assertEmailCount(0);
    }

    public function testFirstThenSecondThenNothing(): void
    {
        $this->enable();
        $d = $this->sentDevis($this->createLead(), '-8 days');
        $young = $this->sentDevis($this->createLead(), '-3 days');

        $this->runCommand();
        self::assertCount(1, $this->reminders());
        self::assertSame(1, $d->getReminderCount());
        self::assertSame(0, $young->getReminderCount());
        self::assertEmailCount(1);

        $this->runCommand(); // même jour : rien de plus
        self::assertCount(1, $this->reminders());

        $d->setSentAt(new \DateTimeImmutable('-15 days'));
        $this->em->flush();
        $this->runCommand();
        self::assertSame(1, $d->getReminderCount(), 'la seconde garde l\'écart prévu après la première');

        // Première relance il y a 8 jours : la seconde part.
        $this->em->getConnection()->executeStatement('UPDATE devis SET first_reminder_at = :d WHERE id = :id', ['d' => (new \DateTimeImmutable('-8 days'))->format('Y-m-d H:i:s'), 'id' => $d->getId()]);
        $this->em->refresh($d);
        $this->runCommand();
        self::assertSame(2, $d->getReminderCount());
        self::assertNotNull($d->getSecondReminderAt());
        $d->setSentAt(new \DateTimeImmutable('-60 days'));
        $this->em->flush();
        $this->runCommand();
        self::assertSame(2, $d->getReminderCount(), 'deux relances au plus');
        self::assertCount(2, $this->reminders());
    }

    public function testDelaysComeFromSettings(): void
    {
        $this->enable();
        $s = static::getContainer()->get(CompanySettingsProvider::class)->get();
        $s->setQuoteReminderFirstDays(3)->setQuoteReminderSecondDays(5);
        $this->em->flush();
        $d = $this->sentDevis($this->createLead(), '-4 days');
        $this->runCommand();
        self::assertSame(1, $d->getReminderCount());
    }

    public function testSecondDelayMustFollowFirst(): void
    {
        $s = (new \App\Entity\CompanySettings())->setQuoteReminderFirstDays(10)->setQuoteReminderSecondDays(10);
        $errors = static::getContainer()->get(\Symfony\Component\Validator\Validator\ValidatorInterface::class)->validate($s);
        self::assertCount(1, $errors);
        self::assertSame('quoteReminderSecondDays', $errors[0]->getPropertyPath());
        self::assertCount(0, static::getContainer()->get(\Symfony\Component\Validator\Validator\ValidatorInterface::class)->validate($s->setQuoteReminderSecondDays(11)));
    }

    public function testStopsWhenAnsweredOptedOutOrClient(): void
    {
        $this->enable();
        $accepted = $this->sentDevis($this->createLead(), '-8 days')->setStatus('accepte');
        $refused = $this->sentDevis($this->createLead(), '-8 days')->setStatus('refuse');
        $dnc = $this->sentDevis($this->createLead(['setters' => ['setDoNotContact' => true]]), '-8 days');
        $client = $this->sentDevis($this->createLead(['status' => 'CLIENT']), '-8 days');
        $optedLead = $this->createLead();
        $opted = $this->sentDevis($optedLead, '-8 days');
        static::getContainer()->get(OppositionService::class)->opposeHashes(
            \App\Service\Prospection\ProspectionSender::emailHash($optedLead->getEmail()), null, 'test');
        $this->em->flush();

        $this->runCommand();
        self::assertSame([], $this->reminders());
        self::assertEmailCount(0);
        foreach ([$dnc, $client, $opted] as $d) {
            self::assertNotNull($d->getReminderStoppedAt(), 'relances arrêtées');
        }
        self::assertSame(0, $accepted->getReminderCount() + $refused->getReminderCount());
    }

    public function testIndividualOrUnknownGoesToManualFollowUp(): void
    {
        $this->enable();
        $ind = $this->createLead(['type' => Lead::TYPE_INDIVIDUAL, 'status' => 'QUOTE_SENT']);
        $unk = $this->createLead(['type' => Lead::TYPE_UNKNOWN, 'status' => 'QUOTE_SENT']);
        $d1 = $this->sentDevis($ind, '-8 days');
        $d2 = $this->sentDevis($unk, '-8 days');
        $this->runCommand();
        self::assertEmailCount(0);
        self::assertSame([], $this->reminders());
        self::assertSame('TO_FOLLOW_UP', $ind->getStatus());
        self::assertSame('TO_FOLLOW_UP', $unk->getStatus());
        self::assertNotNull($d1->getReminderStoppedAt());
        self::assertNotNull($d2->getReminderStoppedAt());
    }

    public function testDailyCapPostponesWithoutConsumingTheReminder(): void
    {
        $this->enable();
        $lead = $this->createLead();
        $d = $this->sentDevis($lead, '-8 days');
        for ($i = 0; $i < 10; ++$i) {
            $this->em->persist((new ProspectionSend($lead, ProspectionSend::CHANNEL_EMAIL, 'manual'))->setOutcome(ProspectionSend::STATUS_SENT));
        }
        $this->em->flush();
        $this->runCommand();
        self::assertSame(0, $d->getReminderCount());
        self::assertNull($d->getReminderStoppedAt(), 'reporté, pas arrêté');
    }

    public function testQuotePageShowsDatesAndStopButton(): void
    {
        $d = $this->sentDevis($this->createLead(), '-2 days');
        $this->login($this->createUser('ROLE_ADMIN'));
        $crawler = $this->client->request('GET', '/acquisition/devis/apercu/'.$d->getId());
        $text = $crawler->filter('[data-quote-reminders]')->text();
        self::assertStringContainsString((new \DateTimeImmutable('-2 days +7 days'))->format('d/m/Y'), $text);
        self::assertStringContainsString((new \DateTimeImmutable('-2 days +14 days'))->format('d/m/Y'), $text);

        $this->client->request('POST', '/acquisition/devis/relances/'.$d->getId().'/arreter');
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/acquisition/devis/relances/'.$d->getId().'/arreter', ['_token' => $this->csrf('relances'.$d->getId())]);
        self::assertResponseRedirects();
        $this->em->clear();
        self::assertNotNull($this->em->find(Devis::class, $d->getId())->getReminderStoppedAt());
    }
}
