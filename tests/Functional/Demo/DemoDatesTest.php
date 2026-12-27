<?php

namespace App\Tests\Functional\Demo;

use App\Command\DemoResetCommand;
use App\Entity\CleaningRequest;
use App\Entity\User;
use App\Service\AppMode;
use App\Service\Demo\DemoDataSeeder;
use App\Service\Mission\OverlapDetector;
use App\Service\Time\LocalTime;
use App\Tests\Support\AppWebTestCase;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * LOT 12 (partie 3) : dates de la démo recalculées à chaque remise à zéro (toutes les 6 h, nuit comprise),
 * à l'heure de Paris et, pour La Réunion, à l'heure de l'île.
 */
final class DemoDatesTest extends AppWebTestCase
{
    use ClockSensitiveTrait;

    /** @return iterable<string, array{string}> */
    public static function heures(): iterable
    {
        yield 'minuit' => ['2027-03-10 00:00:00'];
        yield '6 h' => ['2027-03-10 06:00:00'];
        yield 'midi' => ['2027-03-10 12:00:00'];
        yield '18 h' => ['2027-03-10 18:00:00'];
        yield '21 h' => ['2027-03-10 21:00:00'];
        yield 'changement de mois, 21 h' => ['2027-01-31 21:00:00'];
        yield 'changement de mois, minuit' => ['2027-02-01 00:00:00'];
        yield 'changement d’heure, 6 h' => ['2027-03-28 06:00:00'];
    }

    #[DataProvider('heures')]
    public function testDatesDeLaDemoSelonLHeureDeRemiseAZero(string $heure): void
    {
        self::mockTime($heure.' Europe/Paris');
        $c = static::getContainer();
        $t = new CommandTester(new DemoResetCommand(new AppMode(true, true), $c->get(Connection::class), $c->get(DemoDataSeeder::class), 'mot-de-passe-demo', 'test', ''));
        self::assertSame(0, $t->execute([]), $t->getDisplay());
        $this->em->clear();

        $temps = $c->get(LocalTime::class);
        $chevauchements = $c->get(OverlapDetector::class);
        $maintenant = $temps->now();
        $h = (int) $maintenant->format('G');
        $missions = $this->em->getRepository(CleaningRequest::class)->findAll();
        self::assertGreaterThan(40, \count($missions));
        $enCours = [];
        $aCommencerLea = 0;
        $controles = [];

        foreach ($missions as $m) {
            $zone = $temps->zoneForMission($m);
            $ici = $temps->now($zone);
            $debut = $m->getScheduledAt($zone);
            $nom = sprintf('%s le %s', $m->getProperty()?->getName(), $debut?->format('d/m H:i'));
            self::assertNotNull($debut);
            self::assertSame([], $chevauchements->overlapsFor($m), 'aucun chevauchement (durée et trajet) : '.$nom);
            $statut = $m->getStatus();

            if (\in_array($statut, [CleaningRequest::STATUS_PENDING, CleaningRequest::STATUS_VALIDATED], true) && null !== $m->getStartedAt()) {
                $enCours[] = $m;
                self::assertSame($ici->format('Y-m-d'), $debut->format('Y-m-d'), 'en cours : aujourd’hui');
                self::assertLessThanOrEqual($maintenant, $m->getStartedAt());
                continue;
            }
            if (\in_array($statut, [CleaningRequest::STATUS_PENDING, CleaningRequest::STATUS_VALIDATED], true)) {
                // À venir : jamais dans le passé, donc jamais « en retard ».
                self::assertGreaterThan($ici, $debut, 'à venir : '.$nom);
                $hIci = (int) $ici->format('G');
                if ($hIci >= 20) {
                    self::assertGreaterThanOrEqual($ici->modify('+1 day')->setTime(11, 0), $debut, 'après 20 h : le lendemain à 11 h au plus tôt : '.$nom);
                } elseif ($debut->format('Y-m-d') === $ici->format('Y-m-d')) {
                    self::assertGreaterThanOrEqual($ici->setTime(11, 0), $debut, 'le jour même : pas avant 11 h : '.$nom);
                }
                if ('menage1@'.DemoDataSeeder::DEFAULT_DOMAIN === $m->getAssignedCleaner()?->getEmail() && $debut->format('Y-m-d') === $ici->format('Y-m-d') && CleaningRequest::STATUS_VALIDATED === $statut) {
                    ++$aCommencerLea;
                }
                continue;
            }
            // Historique : tout est passé.
            self::assertNotNull($m->getFinishedAt(), $nom);
            self::assertLessThanOrEqual($maintenant, $m->getFinishedAt(), 'fini dans le passé : '.$nom);
            self::assertLessThan($maintenant, $debut, $nom);
            if (CleaningRequest::STATUS_COMPLETED === $statut) {
                self::assertLessThanOrEqual($maintenant, $m->getCompletedAt(), $nom);
            }
            if (CleaningRequest::STATUS_AWAITING_VALIDATION === $statut) {
                $controles[] = $m;
            }
        }

        // Un seul « en cours », pour Léa, et seulement en journée (ni la nuit, ni après 20 h).
        self::assertCount($h >= 8 && $h < 20 ? 1 : 0, $enCours);
        foreach ($enCours as $m) {
            self::assertSame('Léa', $m->getAssignedCleaner()?->getFirstname());
        }
        // Léa a toujours un ménage à commencer dans la journée, sauf après 20 h.
        if ($h < 20) {
            self::assertGreaterThanOrEqual(1, $aCommencerLea, 'Léa a un ménage à commencer aujourd’hui');
        }
        // Un seul « Contrôle en cours », fini dans les dernières heures.
        self::assertCount(1, $controles);
        self::assertGreaterThan($maintenant->modify('-14 hours'), $controles[0]->getFinishedAt());
        // « Votre logement est prêt » : un ménage terminé, pas encore vu par le propriétaire.
        self::assertCount(1, $this->em->getRepository(CleaningRequest::class)->findBy(['status' => CleaningRequest::STATUS_COMPLETED, 'ownerReadyShownAt' => null]));
        // Aucune mission en retard pour aucun agent.
        foreach ($this->em->getRepository(User::class)->findAll() as $u) {
            if (\in_array('ROLE_CLEANER', $u->getRoles(), true)) {
                self::assertSame([], $this->em->getRepository(CleaningRequest::class)->findOverdueForCleaner($u, $temps->todayForQuery($temps->zoneForUser($u))), (string) $u->getFirstname());
            }
        }
    }
}
