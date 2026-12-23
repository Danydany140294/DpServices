<?php

namespace App\Tests\Functional;

use App\Entity\ActivityLog;
use App\Entity\CleaningRequest;
use App\Service\ActivityLogService;
use App\Service\Mission\MissionWorkflow;
use App\Tests\Support\AppWebTestCase;

/** Partie 2 g : qui, quoi, quand, sur quel objet, ancienne et nouvelle valeur, jamais de secret. */
final class ActivityHistoryTest extends AppWebTestCase
{
    public function testDiffKeepsOnlyChangedFields(): void
    {
        $changes = ActivityLogService::diff(['a' => 'x', 'b' => 'y', 'c' => true], ['a' => 'x', 'b' => 'z', 'c' => false], ['b' => 'Ville']);
        self::assertSame([
            ['field' => 'Ville', 'old' => 'y', 'new' => 'z'],
            ['field' => 'c', 'old' => 'oui', 'new' => 'non'],
        ], $changes);
    }

    public function testSecretFieldsAreNeverStored(): void
    {
        $service = static::getContainer()->get(ActivityLogService::class);
        $service->log('Essai', null, 'Utilisateur n° 1', [
            ['field' => 'Mot de passe', 'old' => 'ancien-secret', 'new' => 'nouveau-secret'],
            ['field' => 'Jeton d\'activation', 'old' => null, 'new' => 'abc123'],
            ['field' => 'Codes d\'accès', 'old' => '4821', 'new' => '9999'],
            ['field' => 'Ville', 'old' => 'Nîmes', 'new' => 'Uzès'],
        ]);
        $raw = (string) $this->em->getConnection()->fetchOne("SELECT changes FROM activity_log WHERE action = 'Essai'");
        foreach (['ancien-secret', 'nouveau-secret', 'abc123', '4821', '9999'] as $secret) {
            self::assertStringNotContainsString($secret, $raw);
        }
        self::assertStringContainsString('Uz', $raw);
    }

    public function testUserEditRecordsOldAndNewValues(): void
    {
        $admin = $this->createUser('ROLE_ADMIN', ['firstname' => 'Alice']);
        $owner = $this->createUser('ROLE_OWNER', ['firstname' => 'Paul']);
        $this->login($admin);
        $crawler = $this->client->request('GET', '/admin/users/'.$owner->getId().'/edit');
        $form = $crawler->filter('form:not(.logout-form)')->form();
        $values = $form->getPhpValues();
        $name = array_key_first($values);
        $values[$name]['firstname'] = 'Pierre';
        $this->client->request('POST', '/admin/users/'.$owner->getId().'/edit', $values);
        self::assertResponseRedirects('/admin/users');

        $log = $this->last('Utilisateur modifié');
        self::assertSame('Utilisateur n° '.$owner->getId(), $log->getSubject());
        self::assertSame([['field' => 'Prénom', 'old' => 'Paul', 'new' => 'Pierre']], $log->getChanges());
        self::assertSame('Alice', $log->getAuthor()?->getFirstname());
        self::assertNotNull($log->getCreatedAt());

        $this->client->request('GET', '/admin/logs');
        self::assertSelectorTextContains('.log-changes', 'Prénom');
        self::assertSelectorTextContains('.log-changes__old', 'Paul');
        self::assertSelectorTextContains('.log-changes__new', 'Pierre');
    }

    public function testPropertyEditTracesFieldsButNeverAccessCodeValue(): void
    {
        $this->login($this->createUser('ROLE_ADMIN'));
        $p = $this->createProperty($this->createUser('ROLE_OWNER'), ['name' => 'Mas Ancien']);
        $crawler = $this->client->request('GET', '/admin/properties/'.$p->getId().'/edit');
        $form = $crawler->filter('form[name="property"]')->form();
        $form['property[name]'] = 'Mas Nouveau';
        $form['property[accessCodes]'] = 'Boîte à clés 7731';
        $this->client->submit($form);
        self::assertResponseRedirects('/admin/properties');

        $log = $this->last('Logement modifié');
        self::assertSame('Logement n° '.$p->getId(), $log->getSubject());
        self::assertContains(['field' => 'Nom', 'old' => 'Mas Ancien', 'new' => 'Mas Nouveau'], $log->getChanges());
        $all = (string) json_encode($this->em->getConnection()->fetchAllAssociative('SELECT description, subject, changes FROM activity_log'));
        self::assertStringNotContainsString('7731', $all, 'jamais la valeur des codes');
        self::assertSame(ActivityLogService::MASK, $this->last('Codes d\'accès modifiés')->getChanges()[0]['new']);
    }

    public function testMissionRescheduleAndCancelAreTraced(): void
    {
        $admin = $this->createUser('ROLE_ADMIN');
        $a1 = $this->createUser('ROLE_CLEANER', ['firstname' => 'Léa']);
        $a2 = $this->createUser('ROLE_CLEANER', ['firstname' => 'Marc']);
        $m = $this->createMission($this->createProperty($this->createUser('ROLE_OWNER')), $a1, CleaningRequest::STATUS_VALIDATED, new \DateTime('+5 days'));
        $workflow = static::getContainer()->get(MissionWorkflow::class);
        $before = ['date' => $m->getScheduledDate()->format('Y-m-d'), 'time' => '10:00', 'cleaner' => $a1, 'status' => CleaningRequest::STATUS_VALIDATED];
        $m->setAssignedCleaner($a2);
        $workflow->rescheduled($m, $admin, $before);

        $log = $this->last('Mission modifiée');
        self::assertStringStartsWith('Mission n° '.$m->getId(), (string) $log->getSubject());
        self::assertSame('Agent', $log->getChanges()[0]['field']);
        self::assertStringContainsString('Léa', (string) $log->getChanges()[0]['old']);
        self::assertStringContainsString('Marc', (string) $log->getChanges()[0]['new']);

        // last() vide le gestionnaire : on recharge avant l’action suivante.
        $workflow->cancel($this->em->find(CleaningRequest::class, $m->getId()), $this->em->find(\App\Entity\User::class, $admin->getId()));
        // Session 3, point 18 : statuts en français dans l'historique.
        self::assertSame([['field' => 'Statut', 'old' => 'Validée', 'new' => 'Annulée']], $this->last('Demande annulée')->getChanges());
    }

    private function last(string $action): ActivityLog
    {
        $this->em->clear();
        $log = $this->em->getRepository(ActivityLog::class)->findOneBy(['action' => $action], ['id' => 'DESC']);
        self::assertNotNull($log, $action);

        return $log;
    }
}
