<?php

namespace App\Tests\Functional;

use App\Entity\ActivityLog;
use App\Entity\CleaningRequest;
use App\Tests\Support\AppWebTestCase;

/** Session 3, point 18 : « Demande à valider », « Fin à valider », aucun statut anglais, même dans l'historique. */
final class VocabularyTest extends AppWebTestCase
{
    public function testStatusLabels(): void
    {
        self::assertSame('Demande à valider', CleaningRequest::statusLabel(CleaningRequest::STATUS_PENDING));
        self::assertSame('Fin à valider', CleaningRequest::statusLabel(CleaningRequest::STATUS_AWAITING_VALIDATION));
    }

    public function testOldHistoryLinesAreTranslatedOnDisplay(): void
    {
        $admin = $this->createUser('ROLE_ADMIN');
        $log = (new ActivityLog())->setAction('Demande annulée')->setDescription('Studio — PENDING → CANCELLED')
            ->setChanges([['field' => 'Statut', 'old' => 'PENDING', 'new' => 'CANCELLED'], ['field' => 'statut', 'old' => 'AWAITING_VALIDATION', 'new' => 'VALIDATED']]);
        $log->setCreatedAt(new \DateTimeImmutable());
        $this->em->persist($log);
        $lead = (new ActivityLog())->setAction('Statut changé via Kanban')->setDescription('Conciergerie Exemple → QUOTE_SENT');
        $lead->setCreatedAt(new \DateTimeImmutable());
        $this->em->persist($lead);
        $this->em->flush();

        $this->login($admin);
        $crawler = $this->client->request('GET', '/admin/logs');
        self::assertResponseIsSuccessful();
        $text = $crawler->filter('.journal')->first()->text();
        foreach (['PENDING', 'CANCELLED', 'AWAITING_VALIDATION', 'VALIDATED', 'QUOTE_SENT'] as $code) {
            self::assertStringNotContainsString($code, $text, $code.' ne doit plus apparaître');
        }
        self::assertStringContainsString('Demande à valider', $text);
        self::assertStringContainsString('Annulée', $text);
        self::assertStringContainsString('Devis envoyé', $text);
    }

    public function testNewCancellationIsLoggedInFrench(): void
    {
        $m = $this->createMission($this->createProperty($this->createUser('ROLE_OWNER')), null, CleaningRequest::STATUS_PENDING, new \DateTime('+3 days'));
        $this->login($this->createUser('ROLE_ADMIN'));
        $this->client->request('POST', '/admin/requests/'.$m->getId().'/cancel', ['_token' => $this->csrf('cancel'.$m->getId())]);
        $this->em->clear();
        $raw = $this->em->getConnection()->fetchOne("SELECT changes::text FROM activity_log WHERE action = 'Demande annulée' ORDER BY id DESC LIMIT 1");
        self::assertIsString($raw);
        self::assertStringNotContainsString('PENDING', $raw);
        self::assertStringContainsString('Demande à valider', json_decode($raw, true)[0]['old']);
    }

    public function testAgentScreenWording(): void
    {
        $agent = $this->createUser('ROLE_CLEANER');
        $this->createMission($this->createProperty($this->createUser('ROLE_OWNER')), $agent, CleaningRequest::STATUS_AWAITING_VALIDATION, new \DateTime('today'));
        $this->login($agent);
        $text = $this->client->request('GET', '/cleaner')->filter('.agent-finie .statut')->text();
        self::assertStringContainsString('Fin à valider', $text);
        self::assertStringNotContainsString('En attente de validation', $text);
    }
}
