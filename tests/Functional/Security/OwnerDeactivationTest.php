<?php

namespace App\Tests\Functional\Security;

use App\Entity\CleaningRequest;
use App\Entity\Notification;
use App\Tests\Support\AppWebTestCase;

/** Session 3, point 10 (décision) : propriétaire désactivé avec des missions à venir : rien n'est annulé, l'admin est prévenu et les retrouve dans « À traiter ». */
final class OwnerDeactivationTest extends AppWebTestCase
{
    public function testUpcomingMissionsAreKeptAndFlaggedToAdmin(): void
    {
        $admin = $this->createUser('ROLE_ADMIN');
        $owner = $this->createUser('ROLE_OWNER', ['firstname' => 'Gaston', 'lastname' => 'Exemple']);
        $agent = $this->createUser('ROLE_CLEANER');
        $p = $this->createProperty($owner, ['name' => 'Villa Partie']);
        $upcoming = $this->createMission($p, $agent, CleaningRequest::STATUS_VALIDATED, new \DateTime('+3 days'));
        $pending = $this->createMission($p, null, CleaningRequest::STATUS_PENDING, new \DateTime('+5 days'));
        $done = $this->createMission($p, $agent, CleaningRequest::STATUS_COMPLETED, new \DateTime('-3 days'));
        $other = $this->createMission($this->createProperty($this->createUser('ROLE_OWNER'), ['name' => 'Villa Restée']), $agent, CleaningRequest::STATUS_VALIDATED, new \DateTime('+3 days'));

        $this->login($admin);
        $this->client->request('POST', '/admin/users/'.$owner->getId().'/toggle', ['_token' => $this->csrf('toggle'.$owner->getId())]);
        self::assertResponseRedirects();

        self::assertSame(CleaningRequest::STATUS_VALIDATED, $this->reload($upcoming)->getStatus(), 'rien n\'est annulé');
        self::assertSame($agent->getId(), $this->reload($upcoming)->getAssignedCleaner()?->getId(), 'l\'agent reste assigné');
        self::assertSame(CleaningRequest::STATUS_PENDING, $this->reload($pending)->getStatus());

        $messages = array_map(fn (Notification $n) => $n->getMessage(), $this->em->getRepository(Notification::class)->findBy(['recipient' => $admin->getId()]));
        self::assertNotEmpty(array_filter($messages, fn ($m) => str_contains($m, 'Gaston Exemple') && str_contains($m, '2 mission(s) à venir') && str_contains($m, 'rien n\'est annulé')), implode(' | ', $messages));

        $crawler = $this->client->request('GET', '/admin');
        self::assertStringContainsString('2 missions à venir d\'un propriétaire désactivé', $crawler->filter('.dash-todo')->text());
        self::assertCount(1, $crawler->filter('.dash-todo a[href="/admin/requests?inactiveOwner=1"]'));

        $crawler = $this->client->request('GET', '/admin/requests?inactiveOwner=1');
        $html = $crawler->filter('.dem-cartes')->text();
        self::assertSame(2, substr_count($html, 'Villa Partie'), 'les deux missions à venir, pas la mission terminée');
        self::assertStringNotContainsString('Villa Restée', $html);
        unset($done, $other);
    }
}
