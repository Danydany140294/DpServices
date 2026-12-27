<?php

namespace App\Service\Acquisition;

use App\Entity\Devis;
use App\Entity\Lead;
use App\Service\Company\CompanySettingsProvider;
use App\Service\Time\LocalTime;
use Doctrine\ORM\EntityManagerInterface;

/**
 * SUITE B1 : « À faire aujourd'hui » dans l'acquisition, dans cet ordre :
 *  1. nouvelles demandes reçues par la vitrine (jamais traitées) ;
 *  2. relances en retard, puis celles du jour ;
 *  3. devis envoyés restés sans réponse (au moins N jours, N = 1re relance de Paramètres) ;
 *  4. devis qui expirent bientôt (7 jours ou moins) ;
 *  5. prospects en cours sans prochaine action.
 * Chaque ligne dit pourquoi elle est là et propose UNE action. Un même prospect n'apparaît qu'une fois
 * (à la première raison trouvée). Requêtes limitées : jamais tous les prospects en mémoire.
 */
final class AFaireAujourdhui
{
    public const VITRINE = 'vitrine';
    public const RELANCE_RETARD = 'relance_retard';
    public const RELANCE_JOUR = 'relance_jour';
    public const DEVIS_SANS_REPONSE = 'devis_sans_reponse';
    public const DEVIS_EXPIRE = 'devis_expire';
    public const SANS_ACTION = 'sans_action';

    /** Prospects encore « en cours » : ni client, ni perdu, ni hors zone. */
    public const EN_COURS = ['NEW', 'CONTACTED', 'DISCUSSION', 'QUOTE_SENT', 'TO_FOLLOW_UP'];
    public const JOURS_EXPIRATION = 7;
    private const PAR_GROUPE = 50;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly LocalTime $time,
        private readonly CompanySettingsProvider $company,
    ) {
    }

    /**
     * @return list<array{type: string, lead: Lead, devis: ?Devis, raison: string, action: array{libelle: string, route: string, params: array<string, int>}}>
     */
    public function lignes(): array
    {
        $aujourdhui = $this->time->today();
        $lignes = [];
        $vus = [];
        $ajouter = function (string $type, Lead $lead, string $raison, string $libelle, string $route, ?Devis $devis = null) use (&$lignes, &$vus): void {
            if (isset($vus[$lead->getId()])) {
                return;
            }
            $vus[$lead->getId()] = true;
            $lignes[] = ['type' => $type, 'lead' => $lead, 'devis' => $devis, 'raison' => $raison,
                'action' => ['libelle' => $libelle, 'route' => $route, 'params' => ['id' => (int) ($devis ?? $lead)->getId()]]];
        };

        // 1. Demandes de la vitrine pas encore traitées (statut « Nouveau »).
        foreach ($this->leads()->andWhere('l.source = :vitrine')->andWhere('l.status = :nouveau')
            ->setParameter('vitrine', 'vitrine')->setParameter('nouveau', 'NEW')
            ->orderBy('l.createdAt', 'ASC')->getQuery()->getResult() as $lead) {
            $recue = $lead->getCreatedAt() ? ' le '.$lead->getCreatedAt()->format('d/m') : '';
            $ajouter(self::VITRINE, $lead, 'Demande reçue par la vitrine'.$recue.', pas encore de réponse', 'Répondre', 'app_lead_show');
        }

        // 2. Relances en retard, puis du jour.
        foreach ($this->leads()->andWhere('l.status IN (:enCours)')->andWhere('l.nextFollowUp <= :jour')->andWhere('l.doNotContact = false')
            ->setParameter('enCours', self::EN_COURS)->setParameter('jour', $aujourdhui->format('Y-m-d'))
            ->orderBy('l.nextFollowUp', 'ASC')->getQuery()->getResult() as $lead) {
            $date = \DateTimeImmutable::createFromInterface($lead->getNextFollowUp())->setTime(0, 0);
            $retard = (int) $date->diff($aujourdhui)->days;
            $libelle = $lead->getPhone() ? 'Appeler' : 'Écrire';
            if ($date < $aujourdhui) {
                $ajouter(self::RELANCE_RETARD, $lead, sprintf('Relance prévue le %s : %d jour%s de retard', $date->format('d/m'), $retard, $retard > 1 ? 's' : ''), $libelle, 'app_lead_show');
            } else {
                $ajouter(self::RELANCE_JOUR, $lead, 'Relance prévue aujourd’hui', $libelle, 'app_lead_show');
            }
        }

        // 3. Devis envoyés sans réponse depuis au moins N jours.
        $n = max(1, $this->company->get()->getQuoteReminderFirstDays());
        foreach ($this->devis()->andWhere('d.sentAt <= :limite')->setParameter('limite', $aujourdhui->modify('-'.$n.' days')->setTime(23, 59, 59))
            ->orderBy('d.sentAt', 'ASC')->getQuery()->getResult() as $d) {
            $jours = (int) \DateTimeImmutable::createFromInterface($d->getSentAt())->setTime(0, 0)->diff($aujourdhui)->days;
            $ajouter(self::DEVIS_SANS_REPONSE, $d->getLead(), sprintf('Devis %s envoyé il y a %d jours, sans réponse', $d->getNumeroAffiche(), $jours), 'Relancer le devis', 'devis_apercu', $d);
        }

        // 4. Devis qui expirent dans 7 jours ou moins.
        foreach ($this->devis()->andWhere('d.valableJusquAu BETWEEN :jour AND :fin')
            ->setParameter('jour', $aujourdhui)->setParameter('fin', $aujourdhui->modify('+'.self::JOURS_EXPIRATION.' days'))
            ->orderBy('d.valableJusquAu', 'ASC')->getQuery()->getResult() as $d) {
            $ajouter(self::DEVIS_EXPIRE, $d->getLead(), sprintf('Devis %s valable jusqu’au %s', $d->getNumeroAffiche(), $d->getValableJusquAu()->format('d/m')), 'Relancer avant expiration', 'devis_apercu', $d);
        }

        // 5. Prospects en cours sans prochaine action.
        foreach ($this->leads()->andWhere('l.status IN (:enCours)')->andWhere('l.nextFollowUp IS NULL')->andWhere('l.doNotContact = false')
            ->andWhere('l.source IS NULL OR l.source <> :vitrineHz')
            ->setParameter('enCours', self::EN_COURS)->setParameter('vitrineHz', 'vitrine-hors-zone')
            ->orderBy('l.score', 'DESC')->addOrderBy('l.id', 'ASC')->getQuery()->getResult() as $lead) {
            $ajouter(self::SANS_ACTION, $lead, 'Aucune prochaine action prévue', 'Prévoir la prochaine action', 'app_lead_show');
        }

        return $lignes;
    }

    private function leads(): \Doctrine\ORM\QueryBuilder
    {
        return $this->em->getRepository(Lead::class)->createQueryBuilder('l')->setMaxResults(self::PAR_GROUPE);
    }

    private function devis(): \Doctrine\ORM\QueryBuilder
    {
        return $this->em->getRepository(Devis::class)->createQueryBuilder('d')->join('d.lead', 'l')->addSelect('l')
            ->andWhere('d.status = :envoye')->andWhere('l.status NOT IN (:fini)')
            ->setParameter('envoye', 'envoye')->setParameter('fini', ['CLIENT', 'LOST'])->setMaxResults(self::PAR_GROUPE);
    }
}
