<?php

namespace App\Service\Admin;

use App\Entity\CleaningRequest;
use App\Entity\Sector;
use App\Entity\User;
use App\Repository\UserRepository;
use App\Service\Mission\OverlapDetector;
use Doctrine\ORM\EntityManagerInterface;

/**
 * LOT 6, choix 6.3 B : un agent libre est proposé, l'admin valide.
 *
 * Règle (affichée à l'admin) :
 *  1. seuls les agents actifs comptent ;
 *  2. « libre » = aucune mission déjà prévue (non annulée) qui chevauche le créneau de la demande
 *     (même calcul que l'avertissement de chevauchement : heure prévue + durée de la prestation) ;
 *  3. parmi les libres : d'abord ceux du secteur du logement, puis ceux qui ont le moins de missions ce jour-là,
 *     puis l'ordre alphabétique du prénom.
 *
 * Ce n'est qu'une proposition : le serveur revérifie les chevauchements au moment de valider.
 */
final class AgentProposal
{
    public const REGLE = 'Agent actif, sans mission déjà prévue sur ce créneau (temps de trajet de Paramètres compris) ; d’abord ceux du secteur du logement, puis le moins chargé ce jour-là.';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly UserRepository $users,
    ) {
    }

    /**
     * Propositions pour plusieurs demandes à la fois (deux requêtes au total, quel que soit le nombre de demandes).
     *
     * @param list<CleaningRequest> $demandes
     *
     * @return array<int, array{agent: ?User, raison: string}> par id de demande
     */
    public function pourPlusieurs(array $demandes): array
    {
        $agents = array_values(array_filter($this->users->findActiveCleaners(), fn (User $u) => $u->isActive()));
        $jours = array_values(array_unique(array_filter(array_map(fn (CleaningRequest $d) => $d->getScheduledDate()?->format('Y-m-d'), $demandes))));
        $prevues = [];
        if ([] !== $jours && [] !== $agents) {
            $qb = $this->em->getRepository(CleaningRequest::class)->createQueryBuilder('m')
                ->andWhere('m.assignedCleaner IN (:agents)')
                ->andWhere('m.scheduledDate IN (:jours)')
                ->andWhere('m.status <> :annulee')
                ->setParameter('agents', $agents)
                ->setParameter('jours', $jours)
                ->setParameter('annulee', CleaningRequest::STATUS_CANCELLED);
            foreach ($qb->getQuery()->getResult() as $m) {
                $prevues[$m->getAssignedCleaner()?->getId()][$m->getScheduledDate()?->format('Y-m-d')][] = $m;
            }
        }

        $res = [];
        foreach ($demandes as $d) {
            $res[(int) $d->getId()] = $this->choisir($d, $agents, $prevues);
        }

        return $res;
    }

    /** @return array{agent: ?User, raison: string} */
    public function pour(CleaningRequest $d): array
    {
        return $this->pourPlusieurs([$d])[(int) $d->getId()];
    }

    /**
     * @param list<User>                                              $agents
     * @param array<int|string, array<string, list<CleaningRequest>>> $prevues
     *
     * @return array{agent: ?User, raison: string}
     */
    private function choisir(CleaningRequest $d, array $agents, array $prevues): array
    {
        if ([] === $agents) {
            return ['agent' => null, 'raison' => 'Aucun agent actif.'];
        }
        $creneau = OverlapDetector::slot($d);
        if (null === $creneau) {
            return ['agent' => null, 'raison' => 'Pas d’heure prévue : choisissez l’agent vous-même.'];
        }
        $jour = (string) $d->getScheduledDate()?->format('Y-m-d');
        $secteur = Sector::normalize((string) $d->getProperty()?->getSector());

        $trajet = $this->em->find(\App\Entity\CompanySettings::class, \App\Entity\CompanySettings::SINGLE_ID)?->getTempsTrajetMinutes() ?? 0;
        $libres = [];
        foreach ($agents as $a) {
            $autres = array_values(array_filter($prevues[$a->getId()][$jour] ?? [], fn (CleaningRequest $m) => $m->getId() !== $d->getId()));
            foreach ($autres as $m) {
                $s = OverlapDetector::slot($m);
                if (null !== $s && OverlapDetector::seGenent($s, $creneau, $trajet)) {
                    continue 2;
                }
            }
            $libres[] = ['a' => $a, 'meme' => '' !== $secteur && Sector::normalize((string) $a->getSector()) === $secteur, 'nb' => count($autres)];
        }
        if ([] === $libres) {
            return ['agent' => null, 'raison' => 'Aucun agent libre sur ce créneau : tous ont déjà une mission à cette heure-là.'];
        }
        usort($libres, fn ($x, $y) => [$y['meme'], $x['nb'], (string) $x['a']->getFirstname()] <=> [$x['meme'], $y['nb'], (string) $y['a']->getFirstname()]);
        $c = $libres[0];
        $raison = sprintf(
            'Libre sur ce créneau%s, %s ce jour-là.',
            $c['meme'] ? ', même secteur que le logement' : '',
            0 === $c['nb'] ? 'aucune autre mission' : $c['nb'].' autre'.($c['nb'] > 1 ? 's missions' : ' mission'),
        );

        return ['agent' => $c['a'], 'raison' => $raison];
    }
}
