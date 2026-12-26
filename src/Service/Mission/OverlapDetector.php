<?php

namespace App\Service\Mission;

use App\Entity\CleaningRequest;
use App\Entity\CompanySettings;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Partie 2 d : un agent a-t-il déjà une mission qui chevauche celle-ci ?
 *
 * Créneau d'une mission = [heure prévue, heure prévue + durée de la prestation[.
 * Durée inconnue (pas de prestation) : DEFAULT_MINUTES. Mission sans heure : non
 * comparée (aucun créneau connu). Les missions annulées ne comptent pas.
 * Sert seulement à AVERTIR l'admin : rien n'est jamais bloqué.
 * Partie 3 : le temps de trajet réglé dans Paramètres doit séparer deux missions d'un même agent
 * (0 par défaut : seules les missions qui se recouvrent sont signalées).
 */
final class OverlapDetector
{
    public const DEFAULT_MINUTES = 60;

    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    /** @return list<CleaningRequest> */
    public function overlapsFor(CleaningRequest $mission): array
    {
        $agent = $mission->getAssignedCleaner();
        $slot = self::slot($mission);
        if (null === $agent || null === $slot || CleaningRequest::STATUS_CANCELLED === $mission->getStatus()) {
            return [];
        }

        $qb = $this->em->getRepository(CleaningRequest::class)->createQueryBuilder('m')
            ->andWhere('m.assignedCleaner = :agent')
            ->andWhere('m.scheduledDate = :day')
            ->andWhere('m.status <> :cancelled')
            ->setParameter('agent', $agent)
            ->setParameter('day', $mission->getScheduledDate()?->format('Y-m-d'))
            ->setParameter('cancelled', CleaningRequest::STATUS_CANCELLED)
            ->orderBy('m.scheduledTime', 'ASC');
        if (null !== $mission->getId()) {
            $qb->andWhere('m.id <> :self')->setParameter('self', $mission->getId());
        }

        $trajet = $this->tempsTrajet();
        $overlaps = [];
        foreach ($qb->getQuery()->getResult() as $other) {
            $o = self::slot($other);
            if (null !== $o && self::seGenent($o, $slot, $trajet)) {
                $overlaps[] = $other;
            }
        }

        return $overlaps;
    }

    /** Message prêt à afficher, ou null s'il n'y a aucun chevauchement. */
    public function warningFor(CleaningRequest $mission): ?string
    {
        $overlaps = $this->overlapsFor($mission);
        if ([] === $overlaps) {
            return null;
        }
        $parts = array_map(static function (CleaningRequest $o): string {
            [$start, $end] = self::slot($o) ?? [0, 0];

            return sprintf('%s–%s (%s)', self::hhmm($start), self::hhmm($end), $o->getProperty()?->getName() ?? 'logement inconnu');
        }, $overlaps);

        return sprintf(
            'Attention : %s a déjà %s ce jour-là sur ce créneau%s : %s. La mission est enregistrée ; vérifiez que c\'est voulu.',
            $mission->getAssignedCleaner()?->getFirstname() ?: 'cet agent',
            count($overlaps) > 1 ? count($overlaps).' missions' : 'une mission',
            ($t = $this->tempsTrajet()) > 0 ? ' (trajet de '.$t.' min compris)' : '',
            implode(', ', $parts),
        );
    }

    /** @return array{int, int}|null minutes depuis minuit : [début, fin[ */
    public static function slot(CleaningRequest $m): ?array
    {
        $time = $m->getScheduledTime();
        if (null === $time || null === $m->getScheduledDate()) {
            return null;
        }
        $start = (int) $time->format('G') * 60 + (int) $time->format('i');
        $duration = $m->getDureeEffective() ?: self::DEFAULT_MINUTES;

        return [$start, $start + max(1, $duration)];
    }

    /** Temps de trajet entre deux missions (Paramètres), en minutes. */
    public function tempsTrajet(): int
    {
        return $this->em->find(CompanySettings::class, CompanySettings::SINGLE_ID)?->getTempsTrajetMinutes() ?? 0;
    }

    /**
     * Deux créneaux se gênent s'ils se recouvrent, ou s'il reste moins que le temps de trajet entre les deux.
     *
     * @param array{int, int} $a
     * @param array{int, int} $b
     */
    public static function seGenent(array $a, array $b, int $trajet = 0): bool
    {
        return $a[0] < $b[1] + $trajet && $b[0] < $a[1] + $trajet;
    }

    private static function hhmm(int $minutes): string
    {
        return sprintf('%02dh%02d', intdiv($minutes, 60) % 24, $minutes % 60);
    }
}
