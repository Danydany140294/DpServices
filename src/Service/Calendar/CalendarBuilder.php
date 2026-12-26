<?php

namespace App\Service\Calendar;

use App\Entity\CleaningRequest;
use App\Entity\Lead;
use App\Entity\Sector;
use App\Entity\User;
use App\Service\Google\CalendarGatewayInterface;
use App\Service\Google\GoogleEventTitle;
use App\Service\Time\LocalTime;
use App\Service\Time\MissionTime;
use Doctrine\ORM\EntityManagerInterface;

/**
 * LOT 4 : tout ce qu'affiche le calendrier, calculé par le serveur pour un lecteur donné.
 *
 * - le mois (points par jour, jours chargés), la liste du jour choisi et la grille de la semaine ;
 * - chaque mission à l'heure de SON logement, puis « soit … à votre heure » si elle diffère ;
 * - les droits : un propriétaire ne reçoit que ses logements, un agent que ses missions ;
 *   les filtres (agent, propriétaire, logement, statut, secteur) ne s'appliquent qu'à l'admin ;
 * - une seule requête pour les missions de la période (logement, prestation, agent chargés avec).
 */
final class CalendarBuilder
{
    /** À partir de ce nombre de missions, un jour est marqué « Chargé » (À DÉCIDER : voir compte rendu). */
    public const SEUIL_CHARGE = 4;
    /** Durée prise quand la prestation n'en indique pas (minutes). */
    public const DUREE_DEFAUT = 90;
    private const JOURS = ['lundi', 'mardi', 'mercredi', 'jeudi', 'vendredi', 'samedi', 'dimanche'];
    private const JOURS_COURTS = ['lun.', 'mar.', 'mer.', 'jeu.', 'ven.', 'sam.', 'dim.'];
    private const MOIS = ['janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly LocalTime $localTime,
        private readonly CalendarGatewayInterface $google,
    ) {
    }

    /**
     * @param array{agent?: int, proprio?: int, logement?: int, statut?: string, secteur?: string} $filtres
     *
     * @return array<string, mixed>
     */
    public function build(User $lecteur, bool $admin, ?string $date, array $filtres = []): array
    {
        $zoneLecteur = $this->localTime->zoneForUser($lecteur);
        $aujourdhui = $this->localTime->todayString($zoneLecteur);
        $choisi = $this->dateValide($date) ?? $aujourdhui;
        $jour = new \DateTimeImmutable($choisi);

        $debutMois = $jour->modify('first day of this month');
        $finMois = $jour->modify('last day of this month');
        $debutGrille = $debutMois->modify('-'.((int) $debutMois->format('N') - 1).' days');
        $finGrille = $finMois->modify('+'.(7 - (int) $finMois->format('N')).' days');
        $debutSemaine = $jour->modify('-'.((int) $jour->format('N') - 1).' days');
        $finSemaine = $debutSemaine->modify('+6 days');

        $filtres = $admin ? $filtres : [];
        $missions = $this->missions($lecteur, $admin, min($debutGrille, $debutSemaine), max($finGrille, $finSemaine), $filtres);

        $parJour = [];
        foreach ($missions as $m) {
            $item = $this->item($m, $zoneLecteur);
            $parJour[$item['date']][] = $item;
        }
        foreach ($parJour as &$liste) {
            usort($liste, fn (array $a, array $b) => [$a['minutes'], $a['nom']] <=> [$b['minutes'], $b['nom']]);
        }
        unset($liste);

        // Autres éléments de l'admin (sans filtre de mission) : événements Google non rattachés, relances.
        $autres = ($admin && [] === array_filter($filtres)) ? $this->autres($debutSemaine, $finSemaine, $zoneLecteur) : [];

        $semaine = [];
        $hMin = 7;
        $hMax = 20;
        for ($d = $debutSemaine; $d <= $finSemaine; $d = $d->modify('+1 day')) {
            $cle = $d->format('Y-m-d');
            $items = array_merge($parJour[$cle] ?? [], array_values(array_filter($autres, fn (array $a) => $a['date'] === $cle && null !== $a['minutes'])));
            foreach ($items as $i) {
                $hMin = min($hMin, intdiv($i['minutes'], 60));
                $hMax = max($hMax, (int) ceil(min(1440, $i['minutes'] + $i['duree']) / 60));
            }
            $semaine[] = ['date' => $cle, 'libelle' => self::JOURS_COURTS[(int) $d->format('N') - 1], 'num' => (int) $d->format('j'),
                'aujourdhui' => $cle === $aujourdhui, 'choisi' => $cle === $choisi, 'items' => $this->couloirs($items),
                'journee' => array_values(array_filter($autres, fn (array $a) => $a['date'] === $cle && null === $a['minutes']))];
        }

        $mois = [];
        for ($d = $debutGrille; $d <= $finGrille; $d = $d->modify('+1 day')) {
            $cle = $d->format('Y-m-d');
            $items = $parJour[$cle] ?? [];
            $mois[] = ['date' => $cle, 'num' => (int) $d->format('j'), 'dansMois' => $d->format('m') === $jour->format('m'),
                'aujourdhui' => $cle === $aujourdhui, 'choisi' => $cle === $choisi, 'nombre' => count($items),
                'charge' => $admin && count($items) >= self::SEUIL_CHARGE, 'points' => array_slice(array_map(fn (array $i) => $i['statut'], $items), 0, 3),
                'libelle' => $this->dateLongue($d)];
        }

        $duJour = $parJour[$choisi] ?? [];
        $decale = false;
        foreach ($semaine as $j) {
            foreach ($j['items'] as $i) {
                $decale = $decale || ($i['decale'] ?? false);
            }
        }
        $maintenant = $this->localTime->now($zoneLecteur);

        return [
            'choisi' => $choisi,
            'aujourdhui' => $aujourdhui,
            'titreJour' => $this->dateLongue($jour),
            'titreMois' => self::MOIS[(int) $jour->format('n') - 1].' '.$jour->format('Y'),
            'titreSemaine' => $this->titreSemaine($debutSemaine, $finSemaine),
            'precedentMois' => $jour->modify('first day of previous month')->format('Y-m-d'),
            'suivantMois' => $jour->modify('first day of next month')->format('Y-m-d'),
            'precedenteSemaine' => $jour->modify('-7 days')->format('Y-m-d'),
            'suivanteSemaine' => $jour->modify('+7 days')->format('Y-m-d'),
            'veille' => $jour->modify('-1 day')->format('Y-m-d'),
            'lendemain' => $jour->modify('+1 day')->format('Y-m-d'),
            'mois' => $mois,
            'jour' => $duJour,
            'jourAutres' => array_values(array_filter($autres, fn (array $a) => $a['date'] === $choisi)),
            'jourCharge' => $admin && count($duJour) >= self::SEUIL_CHARGE,
            // Ligne « maintenant » de la liste : après la dernière mission déjà commencée, chacune à l'heure de son logement.
            'maintenantApres' => $choisi === $aujourdhui ? $this->indexMaintenant($duJour) : null,
            'semaine' => $semaine,
            'heureMin' => $hMin,
            'heureMax' => max($hMax, $hMin + 1),
            'maintenantMinutes' => (int) $maintenant->format('G') * 60 + (int) $maintenant->format('i'),
            'maintenantHeure' => $maintenant->format('H:i'),
            'maintenantVotreHeure' => $decale,
            'total' => count($missions),
        ];
    }

    /** @return list<CleaningRequest> */
    private function missions(User $lecteur, bool $admin, \DateTimeImmutable $de, \DateTimeImmutable $a, array $filtres): array
    {
        $qb = $this->em->createQueryBuilder()
            ->select('m', 'p', 's', 'c', 'o')
            ->from(CleaningRequest::class, 'm')
            ->join('m.property', 'p')
            ->join('m.service', 's')
            ->join('p.owner', 'o')
            ->leftJoin('m.assignedCleaner', 'c')
            ->where('m.scheduledDate BETWEEN :de AND :a')
            ->andWhere('m.status <> :annulee')
            ->setParameter('de', new \DateTime($de->format('Y-m-d')))
            ->setParameter('a', new \DateTime($a->format('Y-m-d')))
            ->setParameter('annulee', CleaningRequest::STATUS_CANCELLED)
            ->orderBy('m.scheduledDate')->addOrderBy('m.scheduledTime');

        if (!$admin) {
            if (in_array('ROLE_CLEANER', $lecteur->getRoles(), true)) {
                $qb->andWhere('m.assignedCleaner = :moi');
            } else {
                $qb->andWhere('p.owner = :moi');
            }
            $qb->setParameter('moi', $lecteur);
        } else {
            if (!empty($filtres['agent'])) {
                $qb->andWhere('c.id = :agent')->setParameter('agent', (int) $filtres['agent']);
            }
            if (!empty($filtres['proprio'])) {
                $qb->andWhere('o.id = :proprio')->setParameter('proprio', (int) $filtres['proprio']);
            }
            if (!empty($filtres['logement'])) {
                $qb->andWhere('p.id = :logement')->setParameter('logement', (int) $filtres['logement']);
            }
            if (!empty($filtres['statut']) && isset(CleaningRequest::STATUS_LABELS[$filtres['statut']])) {
                $qb->andWhere('m.status = :statut')->setParameter('statut', $filtres['statut']);
            }
        }

        /** @var list<CleaningRequest> $liste */
        $liste = $qb->getQuery()->getResult();
        if ($admin && !empty($filtres['secteur'])) {
            $voulu = Sector::normalize((string) $filtres['secteur']);
            $liste = array_values(array_filter($liste, fn (CleaningRequest $m) => Sector::normalize((string) $m->getProperty()?->getSector()) === $voulu));
        }

        return $liste;
    }

    /** @return array<string, mixed> */
    private function item(CleaningRequest $m, \DateTimeZone $zoneLecteur): array
    {
        $zone = $this->localTime->zoneForMission($m);
        $debut = $m->getScheduledAt($zone) ?? $this->localTime->now($zone);
        $duree = max(30, (int) ($m->getService()?->getDuration() ?: self::DUREE_DEFAUT));
        $h = MissionTime::pourLecteur($debut, $zoneLecteur);
        $maintenant = $this->localTime->now($zone);
        $fin = $debut->modify('+'.$duree.' minutes');
        $etat = match (true) {
            in_array($m->getStatus(), [CleaningRequest::STATUS_COMPLETED, CleaningRequest::STATUS_AWAITING_VALIDATION], true) => 'finie',
            null !== $m->getStartedAt() => 'encours',
            CleaningRequest::STATUS_VALIDATED === $m->getStatus() && $debut->format('Y-m-d') < $maintenant->format('Y-m-d') => 'retard',
            $debut <= $maintenant && $maintenant < $fin => 'maintenant',
            $debut < $maintenant => 'passee',
            default => 'avenir',
        };
        $agent = $m->getAssignedCleaner();

        return [
            'type' => 'mission',
            'id' => $m->getId(),
            'm' => $m,
            'nom' => (string) $m->getProperty()?->getName(),
            'date' => $debut->format('Y-m-d'),
            'minutes' => (int) $debut->format('G') * 60 + (int) $debut->format('i'),
            'duree' => $duree,
            'heure' => $h['heure'],
            'heureFin' => $fin->format('H:i'),
            'autre' => $h['autre'],
            'decale' => $h['decale'],
            'debutTs' => $debut->getTimestamp(),
            'statut' => (string) $m->getStatus(),
            'etat' => $etat,
            'couleur' => $m->getProperty()?->getColor() ?: '#5A8670',
            'prestation' => (string) $m->getService()?->getName(),
            'agent' => $agent ? trim($agent->getFirstname().' '.$agent->getLastname()) : null,
            'urgent' => $m->isUrgent(),
        ];
    }

    /** Côte à côte : chaque mission reçoit un couloir (col) et le nombre de couloirs de son groupe (cols). */
    private function couloirs(array $items): array
    {
        usort($items, fn (array $a, array $b) => $a['minutes'] <=> $b['minutes']);
        $groupes = [];
        $groupe = [];
        $finGroupe = -1;
        foreach ($items as $i) {
            if ($i['minutes'] >= $finGroupe && [] !== $groupe) {
                $groupes[] = $groupe;
                $groupe = [];
            }
            $pris = [];
            foreach ($groupe as $g) {
                if ($g['minutes'] + $g['duree'] > $i['minutes']) {
                    $pris[$g['col']] = true;
                }
            }
            $col = 0;
            while (isset($pris[$col])) {
                ++$col;
            }
            $i['col'] = $col;
            $groupe[] = $i;
            $finGroupe = max($finGroupe, $i['minutes'] + $i['duree']);
        }
        if ([] !== $groupe) {
            $groupes[] = $groupe;
        }

        $sortie = [];
        foreach ($groupes as $g) {
            $cols = max(array_map(fn (array $x) => $x['col'] + 1, $g));
            foreach ($g as $x) {
                $x['cols'] = $cols;
                $sortie[] = $x;
            }
        }

        return $sortie;
    }

    private function indexMaintenant(array $items): int
    {
        $n = 0;
        $maintenant = $this->localTime->now()->getTimestamp();
        foreach ($items as $k => $i) {
            if ($i['debutTs'] <= $maintenant) {
                $n = $k + 1;
            }
        }

        return $n;
    }

    /**
     * Événements Google non rattachés à une mission, et relances de prospects (admin seulement).
     *
     * @return list<array<string, mixed>>
     */
    private function autres(\DateTimeImmutable $de, \DateTimeImmutable $a, \DateTimeZone $zone): array
    {
        $autres = [];
        try {
            $connus = array_flip(array_filter(array_column($this->em->createQuery('SELECT m.googleEventId FROM '.CleaningRequest::class.' m WHERE m.googleEventId IS NOT NULL')->getScalarResult(), 'googleEventId')));
            foreach ($this->google->listEvents(new \DateTime($de->format('Y-m-d').' 00:00', $zone), new \DateTime($a->format('Y-m-d').' 23:59', $zone)) as $e) {
                if (isset($connus[$e->getId()]) || 'cancelled' === $e->getStatus() || GoogleEventTitle::isCancelled($e->getSummary())) {
                    continue;
                }
                $debut = $e->getStart()->getDateTime();
                $jourEntier = $e->getStart()->getDate();
                if ($debut) {
                    $d = (new \DateTimeImmutable($debut))->setTimezone($zone);
                    $f = $e->getEnd()->getDateTime() ? (new \DateTimeImmutable($e->getEnd()->getDateTime()))->setTimezone($zone) : $d->modify('+60 minutes');
                    $autres[] = ['type' => 'google', 'nom' => $e->getSummary() ?: '(Sans titre)', 'date' => $d->format('Y-m-d'), 'minutes' => (int) $d->format('G') * 60 + (int) $d->format('i'),
                        'duree' => max(30, (int) (($f->getTimestamp() - $d->getTimestamp()) / 60)), 'heure' => $d->format('H:i'), 'autre' => null, 'decale' => false];
                } elseif ($jourEntier) {
                    $autres[] = ['type' => 'google', 'nom' => $e->getSummary() ?: '(Sans titre)', 'date' => $jourEntier, 'minutes' => null, 'duree' => 0, 'heure' => null, 'autre' => null, 'decale' => false];
                }
            }
        } catch (\Throwable) {
            // Google indisponible : le calendrier s'affiche sans ces événements.
        }

        $leads = $this->em->createQueryBuilder()->select('l')->from(Lead::class, 'l')
            ->where('l.status = :s')->andWhere('l.nextFollowUp BETWEEN :de AND :a')
            ->setParameter('s', 'TO_FOLLOW_UP')->setParameter('de', new \DateTime($de->format('Y-m-d')))->setParameter('a', new \DateTime($a->format('Y-m-d').' 23:59:59'))
            ->getQuery()->getResult();
        foreach ($leads as $l) {
            $autres[] = ['type' => 'relance', 'nom' => 'Relancer : '.$l->getCompanyName(), 'date' => $l->getNextFollowUp()->format('Y-m-d'), 'minutes' => null, 'duree' => 0, 'heure' => null, 'autre' => null, 'decale' => false, 'id' => $l->getId()];
        }

        return $autres;
    }

    private function dateValide(?string $date): ?string
    {
        if (null === $date || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            return null;
        }
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);

        return $d && $d->format('Y-m-d') === $date && (int) $d->format('Y') >= 2000 && (int) $d->format('Y') <= 2100 ? $date : null;
    }

    public function dateLongue(\DateTimeInterface $d): string
    {
        return self::JOURS[(int) $d->format('N') - 1].' '.$d->format('j').' '.self::MOIS[(int) $d->format('n') - 1];
    }

    private function titreSemaine(\DateTimeImmutable $de, \DateTimeImmutable $a): string
    {
        if ($de->format('m') === $a->format('m')) {
            return sprintf('du %d au %d %s %s', $de->format('j'), $a->format('j'), self::MOIS[(int) $a->format('n') - 1], $a->format('Y'));
        }

        return sprintf('du %d %s au %d %s %s', $de->format('j'), self::MOIS[(int) $de->format('n') - 1], $a->format('j'), self::MOIS[(int) $a->format('n') - 1], $a->format('Y'));
    }
}
