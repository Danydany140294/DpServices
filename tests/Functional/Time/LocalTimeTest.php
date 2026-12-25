<?php

namespace App\Tests\Functional\Time;

use App\Entity\CleaningRequest;
use App\Entity\Sector;
use App\Repository\SectorRepository;
use App\Service\Mission\OwnerCancellationPolicy;
use App\Service\Property\AccessCodePolicy;
use App\Service\Time\LocalTime;
use App\Tests\Support\AppWebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

/**
 * Lot 2 (partie 6, point 7) : « aujourd'hui » et les heures prévues suivent le fuseau du secteur
 * du logement (Europe/Paris ou Indian/Reunion), autour de minuit et aux changements d'heure.
 */
final class LocalTimeTest extends AppWebTestCase
{
    use ClockSensitiveTrait;

    private function reunion(): Sector
    {
        $s = new Sector('Saint-Denis Réunion', 'Indian/Reunion');
        $this->em->persist($s);
        $this->em->flush();
        static::getContainer()->get(SectorRepository::class)->forget();

        return $s;
    }

    private function time(): LocalTime
    {
        return static::getContainer()->get(LocalTime::class);
    }

    public function testCurrentSectorsAreOnParisTime(): void
    {
        $repo = static::getContainer()->get(SectorRepository::class);
        self::assertSame('Europe/Paris', $repo->findOneByLooseName('nîmes')?->getTimezone());
        self::assertSame('Europe/Paris', $repo->findOneByLooseName('MONTPELLIER')?->getTimezone());
    }

    public function testZoneComesFromSectorThenCityThenParis(): void
    {
        $this->reunion();
        $owner = $this->createUser('ROLE_OWNER');
        self::assertSame('Indian/Reunion', $this->time()->zoneForProperty($this->createProperty($owner, ['sector' => 'saint-denis reunion']))->getName());
        self::assertSame('Indian/Reunion', $this->time()->zoneForProperty($this->createProperty($owner, ['sector' => null, 'city' => 'Saint-Denis Réunion']))->getName());
        self::assertSame('Europe/Paris', $this->time()->zoneForProperty($this->createProperty($owner, ['sector' => 'montpellier']))->getName());
        self::assertSame('Europe/Paris', $this->time()->zoneForProperty($this->createProperty($owner, ['sector' => 'Inconnu', 'city' => 'Ailleurs']))->getName());
        self::assertSame('Europe/Paris', $this->time()->zoneForProperty(null)->getName());
    }

    /** @return iterable<string, array{string, string, string}> instant UTC, date du jour à Paris, à La Réunion */
    public static function aroundMidnight(): iterable
    {
        // Été (Paris UTC+2, Réunion UTC+4).
        yield 'été, 21 h 59 UTC' => ['2026-06-15 21:59:00', '2026-06-15', '2026-06-16'];
        yield 'été, 22 h 00 UTC = minuit à Paris' => ['2026-06-15 22:00:00', '2026-06-16', '2026-06-16'];
        yield 'été, 19 h 59 UTC = 23 h 59 à La Réunion' => ['2026-06-15 19:59:00', '2026-06-15', '2026-06-15'];
        yield 'été, 20 h 00 UTC = minuit à La Réunion' => ['2026-06-15 20:00:00', '2026-06-15', '2026-06-16'];
        // Hiver (Paris UTC+1, Réunion UTC+4).
        yield 'hiver, 22 h 59 UTC = 23 h 59 à Paris' => ['2026-01-15 22:59:00', '2026-01-15', '2026-01-16'];
        yield 'hiver, 23 h 00 UTC = minuit à Paris' => ['2026-01-15 23:00:00', '2026-01-16', '2026-01-16'];
        // Nuits des changements d'heure à Paris (La Réunion n'en a pas).
        yield 'passage à l\'heure d\'été' => ['2026-03-28 23:30:00', '2026-03-29', '2026-03-29'];
        yield 'passage à l\'heure d\'hiver' => ['2026-10-24 22:30:00', '2026-10-25', '2026-10-25'];
        yield 'veille du passage à l\'heure d\'hiver' => ['2026-10-24 21:30:00', '2026-10-24', '2026-10-25'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('aroundMidnight')]
    public function testTodayAroundMidnight(string $utc, string $paris, string $reunion): void
    {
        self::mockTime(new \DateTimeImmutable($utc, new \DateTimeZone('UTC')));
        self::assertSame($paris, $this->time()->todayString(new \DateTimeZone('Europe/Paris')));
        self::assertSame($reunion, $this->time()->todayString(new \DateTimeZone('Indian/Reunion')));
        self::assertSame('00:00', $this->time()->today(new \DateTimeZone('Indian/Reunion'))->format('H:i'));
    }

    public function testScheduledTimeFollowsDaylightSavingOnlyInParis(): void
    {
        $sector = $this->reunion();
        $owner = $this->createUser('ROLE_OWNER');
        $paris = $this->createProperty($owner, ['sector' => 'Nimes']);
        $run = $this->createProperty($owner, ['sector' => $sector->getName()]);
        $utc = fn (CleaningRequest $m): string => $this->time()->scheduledAt($m)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i');

        foreach (['2026-03-28' => ['09:00', '06:00'], '2026-03-29' => ['08:00', '06:00'], '2026-10-24' => ['08:00', '06:00'], '2026-10-25' => ['09:00', '06:00']] as $day => [$parisUtc, $runUtc]) {
            self::assertSame($day.' '.$parisUtc, $utc($this->createMission($paris, null, CleaningRequest::STATUS_VALIDATED, new \DateTime($day))), 'Paris, 10 h le '.$day);
            self::assertSame($day.' '.$runUtc, $utc($this->createMission($run, null, CleaningRequest::STATUS_VALIDATED, new \DateTime($day))), 'La Réunion, 10 h le '.$day);
        }
    }

    public function testAccessCodesFollowTheLocalDayOfTheProperty(): void
    {
        $sector = $this->reunion();
        $owner = $this->createUser('ROLE_OWNER');
        $agent = $this->createUser('ROLE_CLEANER');
        $run = $this->createProperty($owner, ['sector' => $sector->getName()]);
        $paris = $this->createProperty($owner, ['sector' => 'Montpellier']);
        $this->createMission($run, $agent, CleaningRequest::STATUS_VALIDATED, new \DateTime('2026-06-16'));
        $this->createMission($paris, $agent, CleaningRequest::STATUS_VALIDATED, new \DateTime('2026-06-16'));
        $policy = static::getContainer()->get(AccessCodePolicy::class);

        // 20 h 30 UTC : déjà le 16 à La Réunion (0 h 30), encore le 15 à Paris (22 h 30).
        self::mockTime(new \DateTimeImmutable('2026-06-15 20:30:00', new \DateTimeZone('UTC')));
        self::assertTrue($policy->canSee($agent, $run), 'jour de la mission à La Réunion');
        self::assertFalse($policy->canSee($agent, $paris), 'veille de la mission à Paris');

        // 22 h 30 UTC : le 16 aux deux endroits.
        self::mockTime(new \DateTimeImmutable('2026-06-15 22:30:00', new \DateTimeZone('UTC')));
        self::assertTrue($policy->canSee($agent, $paris));

        // 20 h 30 UTC le 16 : le 17 à La Réunion, plus de code ; encore le 16 à Paris.
        self::mockTime(new \DateTimeImmutable('2026-06-16 20:30:00', new \DateTimeZone('UTC')));
        self::assertFalse($policy->canSee($agent, $run), 'lendemain à La Réunion');
        self::assertTrue($policy->canSee($agent, $paris));
    }

    public function testOwnerCancellationUsesTheLocalTimeOfTheProperty(): void
    {
        $sector = $this->reunion();
        $owner = $this->createUser('ROLE_OWNER');
        $m = $this->createMission($this->createProperty($owner, ['sector' => $sector->getName()]), null, CleaningRequest::STATUS_VALIDATED, new \DateTime('2026-06-17'));
        // 10 h à La Réunion le 17 = 6 h UTC le 17. Limite : 6 h UTC le 16.
        $at = $this->time()->scheduledAt($m);
        self::assertTrue(OwnerCancellationPolicy::allows($at, new \DateTimeImmutable('2026-06-16 06:00:00', new \DateTimeZone('UTC'))));
        self::assertFalse(OwnerCancellationPolicy::allows($at, new \DateTimeImmutable('2026-06-16 06:01:00', new \DateTimeZone('UTC'))));
        // Avec l'ancienne heure de Paris écrite en dur, l'annulation aurait été acceptée 2 h de trop.
        self::assertTrue(OwnerCancellationPolicy::allows($m->getScheduledAt(new \DateTimeZone('Europe/Paris')), new \DateTimeImmutable('2026-06-16 07:00:00', new \DateTimeZone('UTC'))));
    }

    public function testAgentCannotFinishBeforeTheLocalDay(): void
    {
        $sector = $this->reunion();
        $owner = $this->createUser('ROLE_OWNER');
        $agent = $this->createUser('ROLE_CLEANER', ['sector' => $sector->getName()]);
        $m = $this->createMission($this->createProperty($owner, ['sector' => $sector->getName()]), $agent, CleaningRequest::STATUS_VALIDATED, new \DateTime('2026-06-16'));
        $workflow = static::getContainer()->get(\App\Service\Mission\MissionWorkflow::class);

        self::mockTime(new \DateTimeImmutable('2026-06-15 19:30:00', new \DateTimeZone('UTC'))); // 23 h 30 à La Réunion
        self::assertFalse($workflow->can(\App\Service\Mission\MissionWorkflow::AGENT_COMPLETE, $m, $agent));
        self::mockTime(new \DateTimeImmutable('2026-06-15 20:30:00', new \DateTimeZone('UTC'))); // 0 h 30 à La Réunion
        self::assertTrue($workflow->can(\App\Service\Mission\MissionWorkflow::AGENT_COMPLETE, $m, $agent));
    }
}
