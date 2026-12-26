<?php

namespace App\Service\Owner;

use App\Entity\CleaningRequest;
use App\Entity\Property;
use App\Entity\User;
use App\Service\Time\LocalTime;
use App\Service\Time\MissionTime;
use Doctrine\ORM\EntityManagerInterface;

/**
 * LOT 5 : données de l'accueil du propriétaire (choix 5.1 B).
 *
 * Une diapositive par logement DU propriétaire (requête limitée à ses logements) :
 * le prochain ménage (ou celui en cours), le dernier ménage terminé, l'heure du logement d'abord.
 * Ordre : le prochain ménage en premier, puis les logements sans ménage prévu (par nom).
 */
final class OwnerHome
{
    private const ACTIFS = [CleaningRequest::STATUS_PENDING, CleaningRequest::STATUS_PENDING_MODIFICATION, CleaningRequest::STATUS_VALIDATED, CleaningRequest::STATUS_AWAITING_VALIDATION];

    public function __construct(private readonly EntityManagerInterface $em, private readonly LocalTime $time)
    {
    }

    /** @return array{bonjour: string, moment: string, date: string, diapos: list<array<string, mixed>>, aValider: int} */
    public function build(User $owner): array
    {
        $zoneLecteur = $this->time->zoneForUser($owner);
        $maintenant = $this->time->now($zoneLecteur);
        $h = (int) $maintenant->format('G');
        [$bonjour, $moment] = match (true) {
            $h >= 5 && $h < 12 => ['Bonjour', 'matin'],
            $h >= 12 && $h < 18 => ['Bonjour', 'journee'],
            $h >= 18 && $h < 22 => ['Bonsoir', 'soir'],
            default => ['Bonsoir', 'nuit'],
        };

        /** @var list<Property> $logements */
        $logements = $this->em->getRepository(Property::class)->findBy(['owner' => $owner], ['name' => 'ASC']);
        if ([] === $logements) {
            return ['bonjour' => $bonjour, 'moment' => $moment, 'date' => $this->jour($maintenant), 'diapos' => [], 'aValider' => 0];
        }

        // Une seule requête pour les missions encore ouvertes et une pour le dernier ménage terminé de chaque logement.
        $ouvertes = $this->em->getRepository(CleaningRequest::class)->createQueryBuilder('m')
            ->addSelect('s', 'c')->leftJoin('m.service', 's')->leftJoin('m.assignedCleaner', 'c')
            ->where('m.property IN (:p)')->andWhere('m.status IN (:st)')
            ->setParameter('p', $logements)->setParameter('st', self::ACTIFS)
            ->orderBy('m.scheduledDate', 'ASC')->addOrderBy('m.scheduledTime', 'ASC')
            ->getQuery()->getResult();
        $terminees = $this->em->getRepository(CleaningRequest::class)->createQueryBuilder('m')
            ->where('m.property IN (:p)')->andWhere('m.status = :st')
            ->setParameter('p', $logements)->setParameter('st', CleaningRequest::STATUS_COMPLETED)
            ->orderBy('m.scheduledDate', 'DESC')->addOrderBy('m.scheduledTime', 'DESC')
            ->getQuery()->getResult();

        $prochain = [];
        $aValider = 0;
        foreach ($ouvertes as $m) {
            \assert($m instanceof CleaningRequest);
            if (CleaningRequest::STATUS_PENDING === $m->getStatus()) {
                ++$aValider;
            }
            $id = $m->getProperty()?->getId();
            if (null === $id || isset($prochain[$id])) {
                continue;
            }
            $zone = $this->time->zoneForMission($m);
            $debut = $m->getScheduledAt($zone);
            // Un ménage d'un jour passé encore « validé » (pas commencé) n'est pas « le prochain » : on le laisse au suivi.
            $enCours = null !== $m->getStartedAt() && CleaningRequest::STATUS_VALIDATED === $m->getStatus();
            if (null === $debut || (!$enCours && CleaningRequest::STATUS_AWAITING_VALIDATION !== $m->getStatus() && $debut->format('Y-m-d') < $this->time->todayString($zone))) {
                continue;
            }
            $prochain[$id] = $m;
        }
        $dernier = [];
        foreach ($terminees as $m) {
            \assert($m instanceof CleaningRequest);
            $dernier[$m->getProperty()?->getId()] ??= $m;
        }

        $diapos = [];
        foreach ($logements as $p) {
            $m = $prochain[$p->getId()] ?? null;
            $diapos[] = ['p' => $p, 'm' => $m, 'quand' => $m ? $this->quand($m, $zoneLecteur) : null, 'dernier' => $dernier[$p->getId()] ?? null,
                'tri' => $m ? $m->getScheduledAt($this->time->zoneForMission($m))?->getTimestamp() : PHP_INT_MAX];
        }
        usort($diapos, fn (array $a, array $b) => [$a['tri'], $a['p']->getName()] <=> [$b['tri'], $b['p']->getName()]);

        return ['bonjour' => $bonjour, 'moment' => $moment, 'date' => $this->jour($maintenant), 'diapos' => $diapos, 'aValider' => $aValider];
    }

    /**
     * Étapes du suivi (choix 5.2 B). Seules les heures réellement enregistrées sont affichées ;
     * une étape franchie sans heure connue s'affiche sans heure.
     *
     * @return list<array{cle: string, titre: string, texte: string, heure: ?string, etat: string}>
     */
    public function etapes(CleaningRequest $m, User $lecteur): array
    {
        $zone = $this->time->zoneForMission($m);
        $f = fn (?\DateTimeInterface $d) => $d ? $this->jourCourt(\DateTimeImmutable::createFromInterface($d)->setTimezone($zone)) : null;
        $st = $m->getStatus();
        $valide = \in_array($st, [CleaningRequest::STATUS_VALIDATED, CleaningRequest::STATUS_AWAITING_VALIDATION, CleaningRequest::STATUS_COMPLETED], true);
        $commence = null !== $m->getStartedAt() || \in_array($st, [CleaningRequest::STATUS_AWAITING_VALIDATION, CleaningRequest::STATUS_COMPLETED], true);
        $fini = \in_array($st, [CleaningRequest::STATUS_AWAITING_VALIDATION, CleaningRequest::STATUS_COMPLETED], true);
        $pret = CleaningRequest::STATUS_COMPLETED === $st;
        $etat = fn (bool $fait, bool $cours) => $fait ? 'fait' : ($cours ? 'cours' : 'avenir');

        $debut = $m->getScheduledAt($zone);
        $duree = max(30, (int) ($m->getService()?->getDuration() ?: 90));

        return [
            ['cle' => 'demande', 'titre' => $valide ? 'Demande confirmée' : 'Demande envoyée', 'texte' => $valide ? 'DP Services a confirmé le créneau.' : 'En attente de confirmation par DP Services.', 'heure' => null, 'etat' => $valide ? 'fait' : 'cours'],
            ['cle' => 'agent', 'titre' => 'Agent prévu', 'texte' => $m->getAssignedCleaner() ? (string) $m->getAssignedCleaner()->getFirstname() : 'L’agent sera choisi par DP Services.', 'heure' => $f($m->getAssignedAt()) ? 'Choisi le '.$f($m->getAssignedAt()) : null, 'etat' => $etat(null !== $m->getAssignedCleaner() && $valide, $valide)],
            ['cle' => 'menage', 'titre' => 'Ménage', 'texte' => $commence
                ? ($fini ? 'Ménage fait par l’agent.' : 'En cours'.($debut ? ', fin prévue vers '.$debut->modify('+'.$duree.' minutes')->format('H:i') : '').'.')
                : ($debut ? 'Prévu le '.$this->jourCourt($debut).'.' : 'Date à confirmer.'), 'heure' => $f($m->getStartedAt()) ? 'Commencé le '.$f($m->getStartedAt()) : null, 'etat' => $etat($fini, $commence)],
            ['cle' => 'controle', 'titre' => 'Contrôle', 'texte' => $pret ? 'Contrôle fait par DP Services.' : 'DP Services vérifie le ménage et les photos.', 'heure' => $f($m->getFinishedAt()) ? 'Ménage terminé le '.$f($m->getFinishedAt()) : null, 'etat' => $etat($pret, $fini)],
            ['cle' => 'pret', 'titre' => 'Logement prêt', 'texte' => $pret ? 'Les photos du ménage sont visibles ci-dessous.' : 'Vous verrez les photos une fois le contrôle fait.', 'heure' => $f($m->getCompletedAt()) ? 'Validé le '.$f($m->getCompletedAt()) : null, 'etat' => $pret ? 'fait' : 'avenir'],
        ];
    }

    /** @return array{texte: string, autre: ?string} */
    public function quand(CleaningRequest $m, \DateTimeZone $zoneLecteur): array
    {
        $zone = $this->time->zoneForMission($m);
        $d = $m->getScheduledAt($zone);
        if (null === $d) {
            return ['texte' => 'Date à confirmer', 'autre' => null];
        }
        $auj = $this->time->today($zone);
        $jours = (int) $auj->diff($d->setTime(0, 0))->format('%r%a');
        $jour = match ($jours) {
            0 => 'Aujourd’hui', 1 => 'Demain', default => ucfirst($this->jour($d))
        };

        return ['texte' => $jour.' à '.$d->format('H:i'), 'autre' => MissionTime::pourLecteur($d, $zoneLecteur)['autre']];
    }

    private const JOURS = ['lundi', 'mardi', 'mercredi', 'jeudi', 'vendredi', 'samedi', 'dimanche'];
    private const MOIS = ['janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];

    private function jour(\DateTimeImmutable $d): string
    {
        return self::JOURS[(int) $d->format('N') - 1].' '.$d->format('j').' '.self::MOIS[(int) $d->format('n') - 1];
    }

    private function jourCourt(\DateTimeImmutable $d): string
    {
        return mb_substr(self::JOURS[(int) $d->format('N') - 1], 0, 3).'. '.$d->format('j').' '.self::MOIS[(int) $d->format('n') - 1].' · '.$d->format('H:i');
    }
}
