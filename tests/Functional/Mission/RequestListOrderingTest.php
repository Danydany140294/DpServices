<?php

namespace App\Tests\Functional\Mission;

use App\Entity\CleaningRequest;
use App\Entity\User;
use App\Tests\Support\AppWebTestCase;

/**
 * Session 3, point 12 : dans les listes de demandes, ce qui est utile maintenant
 * est en haut de la PREMIÈRE page. Tri fait en base avant le découpage en pages,
 * stable à égalité de date et d'heure.
 */
final class RequestListOrderingTest extends AppWebTestCase
{
    /** @var list<CleaningRequest> */
    private array $missions = [];

    private ?\App\Entity\Property $property = null;

    private function add(User $owner, ?User $agent, string $status, string $day, string $time): CleaningRequest
    {
        $this->property ??= $this->createProperty($owner, ['name' => 'Logement Tri']);
        $m = $this->createMission($this->property, $agent, $status, new \DateTime($day));
        $m->setScheduledTime(new \DateTime($time));
        $this->em->flush();
        $this->missions[] = $m;

        return $m;
    }

    /** 60 missions de -150 à +120 jours, dont 5 aujourd'hui et deux à égalité parfaite. */
    private function seed(User $owner, User $agent): void
    {
        for ($i = 1; $i <= 30; ++$i) {
            $this->add($owner, $agent, 0 === $i % 3 ? CleaningRequest::STATUS_VALIDATED : CleaningRequest::STATUS_COMPLETED, sprintf('-%d days', 5 * $i), 0 === $i % 2 ? '09:00' : '15:00');
        }
        $this->add($owner, $agent, CleaningRequest::STATUS_VALIDATED, 'today', '16:00');
        $this->add($owner, $agent, CleaningRequest::STATUS_VALIDATED, 'today', '08:00');
        $this->add($owner, null, CleaningRequest::STATUS_PENDING, 'today', '12:00');
        $this->add($owner, $agent, CleaningRequest::STATUS_CANCELLED, 'today', '07:00');
        $this->add($owner, $agent, CleaningRequest::STATUS_COMPLETED, 'today', '06:00');
        for ($i = 1; $i <= 20; ++$i) {
            $this->add($owner, 0 === $i % 4 ? null : $agent, 0 === $i % 4 ? CleaningRequest::STATUS_PENDING : CleaningRequest::STATUS_VALIDATED, sprintf('+%d days', 6 * $i), '10:00');
        }
        $this->add($owner, $agent, CleaningRequest::STATUS_CANCELLED, '+1 day', '09:00');
        $this->add($owner, $agent, CleaningRequest::STATUS_VALIDATED, '+2 days', '10:00');
        $this->add($owner, $agent, CleaningRequest::STATUS_VALIDATED, '+2 days', '10:00');
        $this->add($owner, $agent, CleaningRequest::STATUS_AWAITING_VALIDATION, '-1 day', '11:00');
    }

    /** Ordre attendu, calculé ici sans la base. @return list<int> */
    private function expectedOrder(): array
    {
        $today = (new \DateTimeImmutable('today'))->format('Y-m-d');
        $rows = array_map(function (CleaningRequest $m) use ($today) {
            $d = $m->getScheduledDate()->format('Y-m-d');
            $t = $m->getScheduledTime()->format('H:i');
            $closed = in_array($m->getStatus(), [CleaningRequest::STATUS_COMPLETED, CleaningRequest::STATUS_CANCELLED], true);
            $bucket = $d === $today && !$closed ? 0 : ($d > $today && !$closed ? 1 : ($d >= $today ? 2 : 3));

            return [$bucket, $bucket < 3 ? $d.' '.$t : '', $bucket < 3 ? '' : $d.' '.$t, $m->getId()];
        }, $this->missions);
        usort($rows, fn ($a, $b) => [$a[0], $a[1], $b[2], $a[3]] <=> [$b[0], $b[1], $a[2], $b[3]]);

        return array_map(fn ($r) => (int) $r[3], $rows);
    }

    /** @return list<int> */
    private function idsOn(string $url): array
    {
        $crawler = $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();

        return array_map('intval', $crawler->filter('[data-mission-id]')->each(fn ($n) => $n->attr('data-mission-id')));
    }

    public function testAdminFirstPageStartsWithTodayThenNextAndPagesAreStable(): void
    {
        $owner = $this->createUser('ROLE_OWNER');
        $this->seed($owner, $this->createUser('ROLE_CLEANER'));
        self::assertGreaterThan(50, count($this->missions));
        $this->login($this->createUser('ROLE_ADMIN'));

        $expected = $this->expectedOrder();
        $page1 = $this->idsOn('/admin/requests');
        self::assertSame(array_slice($expected, 0, count($page1)), $page1);
        self::assertGreaterThanOrEqual(10, count($page1));

        // Page 1 : d'abord les 3 missions actives du jour, par heure (08:00, 12:00, 16:00).
        $times = array_map(fn ($id) => $this->em->find(CleaningRequest::class, $id)->getScheduledTime()->format('H:i'), array_slice($page1, 0, 3));
        self::assertSame(['08:00', '12:00', '16:00'], $times);
        foreach (array_slice($page1, 3) as $id) {
            $m = $this->em->find(CleaningRequest::class, $id);
            self::assertGreaterThan((new \DateTime('today'))->format('Y-m-d'), $m->getScheduledDate()->format('Y-m-d'), 'puis les prochaines');
            self::assertNotContains($m->getStatus(), [CleaningRequest::STATUS_CANCELLED, CleaningRequest::STATUS_COMPLETED], 'aucune close devant une active');
        }

        // Toutes les pages : chaque mission une fois, dans l'ordre attendu.
        $all = [];
        for ($page = 1; $page <= 20; ++$page) {
            $ids = $this->idsOn('/admin/requests?page='.$page);
            if ([] === $ids || ($page > 1 && $ids === $this->idsOn('/admin/requests?page='.($page - 1)))) {
                break;
            }
            $all = array_merge($all, $ids);
        }
        self::assertSame($expected, $all);
    }

    public function testTabsWithCountsAndFilters(): void
    {
        $owner = $this->createUser('ROLE_OWNER');
        $this->seed($owner, $this->createUser('ROLE_CLEANER'));
        $this->login($this->createUser('ROLE_ADMIN'));

        $crawler = $this->client->request('GET', '/admin/requests');
        $tabs = $crawler->filter('.list-tabs a');
        self::assertSame(['À traiter', 'Aujourd\'hui', 'À venir', 'Passées', 'Toutes'], $tabs->each(fn ($a) => trim($a->filter('.list-tabs__label')->text())));
        self::assertSame('Toutes', trim($crawler->filter('.list-tabs a[aria-current="page"] .list-tabs__label')->text()), 'Toutes par défaut');
        $count = fn (string $label) => (int) $tabs->reduce(fn ($a) => trim($a->filter('.list-tabs__label')->text()) === $label)->filter('.list-tabs__count')->text();
        self::assertSame(5, $count('Aujourd\'hui'));
        self::assertSame(23, $count('À venir'));
        self::assertSame(31, $count('Passées'));
        self::assertSame(count($this->missions), $count('Toutes'));
        // À traiter : 1 demande du jour + 5 demandes à venir + 1 fin à valider + 10 validées passées jamais terminées.
        self::assertSame(17, $count('À traiter'));

        $today = $this->idsOn('/admin/requests?tab=aujourdhui');
        self::assertCount(5, $today);
        $statuses = array_map(fn ($id) => $this->em->find(CleaningRequest::class, $id)->getStatus(), $today);
        self::assertSame([CleaningRequest::STATUS_VALIDATED, CleaningRequest::STATUS_PENDING, CleaningRequest::STATUS_VALIDATED, CleaningRequest::STATUS_COMPLETED, CleaningRequest::STATUS_CANCELLED], $statuses, 'actives par heure, puis les closes par heure');

        $past = $this->idsOn('/admin/requests?tab=passees');
        $dates = array_map(fn ($id) => $this->em->find(CleaningRequest::class, $id)->getScheduledDate()->format('Y-m-d'), $past);
        $sorted = $dates;
        rsort($sorted);
        self::assertSame($sorted, $dates, 'passées : la plus récente d\'abord');
    }

    public function testOwnerListUsesSameOrderAndOnlyOwnMissions(): void
    {
        $owner = $this->createUser('ROLE_OWNER');
        $this->seed($owner, $this->createUser('ROLE_CLEANER'));
        $other = $this->createUser('ROLE_OWNER');
        $foreign = $this->createMission($this->createProperty($other), null, CleaningRequest::STATUS_PENDING, new \DateTime('today'));
        $this->login($owner);

        $page1 = $this->idsOn('/owner/requests');
        self::assertNotContains($foreign->getId(), $page1);
        self::assertSame(array_slice($this->expectedOrder(), 0, count($page1)), $page1);
        $crawler = $this->client->request('GET', '/owner/requests');
        self::assertCount(5, $crawler->filter('.list-tabs a'));
    }

    public function testCreatedRequestIsHighlightedOnItsPage(): void
    {
        $owner = $this->createUser('ROLE_OWNER');
        $this->seed($owner, $this->createUser('ROLE_CLEANER'));
        $this->login($this->createUser('ROLE_ADMIN'));

        $crawler = $this->client->request('GET', '/admin/requests/new');
        $form = $crawler->filter('form[name="cleaning_request"]')->form();
        $form['cleaning_request[property]'] = (string) $this->missions[0]->getProperty()->getId();
        $form['cleaning_request[service]'] = (string) $this->missions[0]->getService()->getId();
        $form['cleaning_request[scheduledDate]'] = (new \DateTime('+100 days'))->format('Y-m-d');
        $form['cleaning_request[scheduledTime]'] = '10:00';
        $this->client->submit($form);
        self::assertResponseRedirects();
        $crawler = $this->client->followRedirect();

        $new = $this->em->getRepository(CleaningRequest::class)->findOneBy([], ['id' => 'DESC']);
        $row = $crawler->filter('[data-mission-id="'.$new->getId().'"]');
        self::assertCount(1, $row, 'on arrive sur la page où se trouve la demande créée');
        self::assertStringContainsString('is-highlighted', (string) $row->attr('class'));
    }
}
