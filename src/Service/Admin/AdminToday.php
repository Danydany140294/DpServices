<?php

namespace App\Service\Admin;

use App\Entity\CleaningRequest;
use App\Entity\User;
use App\Service\Time\LocalTime;
use App\Service\Time\MissionTime;
use Doctrine\ORM\EntityManagerInterface;

/**
 * LOT 6, choix 6.2 B : « Aujourd'hui » du tableau de bord, liste par heure avec la ligne dorée « maintenant ».
 *
 * Une mission est « aujourd'hui » quand sa date est celle du jour DANS LE FUSEAU DE SON LOGEMENT
 * (Paris et La Réunion n'ont pas toujours le même jour). La liste est triée par l'instant réel,
 * et la ligne « maintenant » se place entre ce qui a commencé et ce qui n'a pas commencé.
 * L'heure affichée est celle du logement, puis « soit … à votre heure » seulement si elle diffère.
 */
final class AdminToday
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly LocalTime $time,
    ) {
    }

    /**
     * @return array{items: list<array{m: CleaningRequest, heure: string, autre: ?string, passe: bool, fin: ?string}>, maintenant: string, index: int}
     *                                                                                                                                                 index : position de la ligne « maintenant » (avant l'élément d'index donné)
     */
    public function build(User $admin): array
    {
        $debut = $this->time->earliestTodayForQuery();
        $fin = (clone $debut)->modify('+2 days');
        $candidats = $this->em->getRepository(CleaningRequest::class)->createQueryBuilder('m')
            ->addSelect('p', 'a', 's')
            ->join('m.property', 'p')
            ->leftJoin('m.assignedCleaner', 'a')
            ->leftJoin('m.service', 's')
            ->andWhere('m.scheduledDate >= :d AND m.scheduledDate <= :f')
            ->andWhere('m.status <> :annulee')
            ->setParameter('d', $debut->format('Y-m-d'))
            ->setParameter('f', $fin->format('Y-m-d'))
            ->setParameter('annulee', CleaningRequest::STATUS_CANCELLED)
            ->getQuery()->getResult();

        $zoneAdmin = $this->time->zoneForUser($admin);
        $now = $this->time->now();
        $items = [];
        foreach ($candidats as $m) {
            $zone = $this->time->zoneForMission($m);
            $at = $m->getScheduledAt($zone);
            if (null === $at || $at->format('Y-m-d') !== $this->time->todayString($zone)) {
                continue;
            }
            $lecteur = MissionTime::pourLecteur($at, $zoneAdmin);
            $duree = $m->getService()?->getDuration();
            $items[] = [
                'm' => $m,
                'heure' => $lecteur['heure'],
                'autre' => $lecteur['autre'],
                'passe' => $at <= $now,
                'fin' => $duree ? $at->modify('+'.$duree.' minutes')->format('H:i') : null,
                't' => $at->getTimestamp(),
            ];
        }
        usort($items, fn ($x, $y) => [$x['t'], $x['m']->getId()] <=> [$y['t'], $y['m']->getId()]);
        $index = count(array_filter($items, fn ($i) => $i['passe']));

        return [
            'items' => array_map(fn ($i) => array_diff_key($i, ['t' => 0]), $items),
            'maintenant' => $now->setTimezone($zoneAdmin)->format('H:i'),
            'index' => $index,
        ];
    }
}
