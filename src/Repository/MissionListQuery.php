<?php

namespace App\Repository;

use App\Entity\CleaningRequest;
use App\Entity\User;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;

/**
 * Session 3, point 12 : listes de demandes (admin et propriétaire).
 *
 * Ordre, calculé EN BASE avant le découpage en pages :
 *   0. missions du jour encore actives, par heure ;
 *   1. missions à venir encore actives, de la plus proche à la plus lointaine ;
 *   2. missions du jour ou à venir terminées ou annulées (jamais devant une active) ;
 *   3. missions passées, de la plus récente à la plus ancienne.
 * Égalité de date et d'heure : numéro de mission croissant (ordre stable d'une page à l'autre).
 *
 * Onglets : « À traiter », « Aujourd'hui », « À venir », « Passées », « Toutes » (par défaut).
 */
final class MissionListQuery
{
    public const TAB_TODO = 'a-traiter';
    public const TAB_TODAY = 'aujourdhui';
    public const TAB_UPCOMING = 'a-venir';
    public const TAB_PAST = 'passees';
    public const TAB_ALL = 'toutes';

    public const TABS = [
        self::TAB_TODO => 'À traiter',
        self::TAB_TODAY => 'Aujourd\'hui',
        self::TAB_UPCOMING => 'À venir',
        self::TAB_PAST => 'Passées',
        self::TAB_ALL => 'Toutes',
    ];

    /** Paramètres de liste gardés après une action (point 17). */
    public const KEPT_PARAMS = ['tab', 'status', 'date', 'page', 'overdue', 'unassigned', 'pastPending', 'inactiveOwner', 'logement'];

    private const CLOSED = [CleaningRequest::STATUS_COMPLETED, CleaningRequest::STATUS_CANCELLED];

    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    public static function normalizeTab(?string $tab): string
    {
        return isset(self::TABS[(string) $tab]) ? (string) $tab : self::TAB_ALL;
    }

    /**
     * @param array{status?: ?string, date?: ?string, overdue?: bool, unassigned?: bool, pastPending?: bool, inactiveOwner?: bool, logement?: int} $filters
     */
    public function builder(string $tab, array $filters = [], ?User $owner = null, ?\DateTimeInterface $today = null): QueryBuilder
    {
        return $this->sorted($this->base($tab, $filters, $owner, $today), $today);
    }

    private function sorted(QueryBuilder $qb, ?\DateTimeInterface $today): QueryBuilder
    {
        $day = $this->day($today);

        $qb->addSelect('CASE WHEN r.scheduledDate = :sToday AND r.status NOT IN (:sClosed) THEN 0 WHEN r.scheduledDate > :sToday AND r.status NOT IN (:sClosed) THEN 1 WHEN r.scheduledDate >= :sToday THEN 2 ELSE 3 END AS HIDDEN sortBucket')
            ->addSelect('CASE WHEN r.scheduledDate >= :sToday THEN r.scheduledDate ELSE :sFar END AS HIDDEN sortFutureDate')
            ->addSelect('CASE WHEN r.scheduledDate >= :sToday THEN r.scheduledTime ELSE :sMidnight END AS HIDDEN sortFutureTime')
            ->addSelect('CASE WHEN r.scheduledDate < :sToday THEN r.scheduledDate ELSE :sEpoch END AS HIDDEN sortPastDate')
            ->addSelect('CASE WHEN r.scheduledDate < :sToday THEN r.scheduledTime ELSE :sMidnight END AS HIDDEN sortPastTime')
            ->setParameter('sToday', $day, Types::DATE_MUTABLE)
            ->setParameter('sClosed', self::CLOSED)
            ->setParameter('sFar', new \DateTime('9999-12-31'), Types::DATE_MUTABLE)
            ->setParameter('sEpoch', new \DateTime('1970-01-01'), Types::DATE_MUTABLE)
            ->setParameter('sMidnight', new \DateTime('00:00:00'), Types::TIME_MUTABLE)
            ->orderBy('sortBucket', 'ASC')
            ->addOrderBy('sortFutureDate', 'ASC')
            ->addOrderBy('sortFutureTime', 'ASC')
            ->addOrderBy('sortPastDate', 'DESC')
            ->addOrderBy('sortPastTime', 'DESC')
            ->addOrderBy('r.id', 'ASC');

        return $qb;
    }

    /**
     * Nombre de demandes par onglet, avec les mêmes filtres.
     *
     * @return array<string, int>
     */
    public function counts(array $filters = [], ?User $owner = null, ?\DateTimeInterface $today = null): array
    {
        $counts = [];
        foreach (array_keys(self::TABS) as $tab) {
            $counts[$tab] = (int) $this->base($tab, $filters, $owner, $today)->select('COUNT(r.id)')->getQuery()->getSingleScalarResult();
        }

        return $counts;
    }

    /** Position (à partir de 0) d'une mission dans la liste ordonnée, ou null si elle n'y est pas. */
    public function positionOf(int $id, string $tab, array $filters = [], ?User $owner = null): ?int
    {
        $ids = array_map('intval', array_column($this->sorted($this->base($tab, $filters, $owner, null)->select('r.id'), null)->getQuery()->getScalarResult(), 'id'));
        $pos = array_search($id, $ids, true);

        return false === $pos ? null : (int) $pos;
    }

    private function base(string $tab, array $filters, ?User $owner, ?\DateTimeInterface $today): QueryBuilder
    {
        $day = $this->day($today);
        $qb = $this->em->createQueryBuilder()
            ->select('r')
            ->from(CleaningRequest::class, 'r')
            ->join('r.property', 'lp')
            ->join('lp.owner', 'lo');

        if (null !== $owner) {
            $qb->andWhere('lp.owner = :listOwner')->setParameter('listOwner', $owner);
        }

        switch (self::normalizeTab($tab)) {
            case self::TAB_TODAY:
                $qb->andWhere('r.scheduledDate = :tDay');
                break;
            case self::TAB_UPCOMING:
                $qb->andWhere('r.scheduledDate > :tDay');
                break;
            case self::TAB_PAST:
                $qb->andWhere('r.scheduledDate < :tDay');
                break;
            case self::TAB_TODO:
                if (null !== $owner) {
                    // Propriétaire : ses demandes qui attendent encore la réponse de l'entreprise.
                    $qb->andWhere('r.scheduledDate >= :tDay')
                        ->andWhere('r.status IN (:tWaiting) OR r.needsConfirmation = true')
                        ->setParameter('tWaiting', [CleaningRequest::STATUS_PENDING, CleaningRequest::STATUS_PENDING_MODIFICATION]);
                } else {
                    // Admin : tout ce qui attend une action de sa part.
                    $qb->andWhere(implode(' OR ', [
                        'r.status IN (:tWaiting)',
                        'r.needsConfirmation = true',
                        'r.status = :tAwaiting',
                        '(r.status = :tValidated AND r.scheduledDate < :tDay)',
                        '(r.status = :tValidated AND r.assignedCleaner IS NULL AND r.scheduledDate >= :tDay)',
                        '(lo.active = false AND r.scheduledDate >= :tDay AND r.status IN (:tActive))',
                    ]))
                        ->setParameter('tWaiting', [CleaningRequest::STATUS_PENDING, CleaningRequest::STATUS_PENDING_MODIFICATION])
                        ->setParameter('tAwaiting', CleaningRequest::STATUS_AWAITING_VALIDATION)
                        ->setParameter('tValidated', CleaningRequest::STATUS_VALIDATED)
                        ->setParameter('tActive', CleaningRequestRepository::ACTIVE_STATUSES);
                }
                break;
        }
        if (str_contains((string) $qb->getDQLPart('where'), ':tDay')) {
            $qb->setParameter('tDay', $day, Types::DATE_MUTABLE);
        }

        // LOT 5 : filtre par logement (toujours combiné avec la limite au propriétaire ci-dessus).
        if (!empty($filters['logement'])) {
            $qb->andWhere('lp.id = :fLogement')->setParameter('fLogement', (int) $filters['logement']);
        }
        $status = $filters['status'] ?? null;
        if (!empty($filters['unassigned'])) {
            $status = CleaningRequest::STATUS_VALIDATED;
            $qb->andWhere('r.assignedCleaner IS NULL')->andWhere('r.scheduledDate >= :fDay');
        }
        if (!empty($filters['overdue'])) {
            $status = CleaningRequest::STATUS_VALIDATED;
            $qb->andWhere('r.scheduledDate < :fDay');
        }
        if (!empty($filters['pastPending'])) {
            $status = CleaningRequest::STATUS_PENDING;
            $qb->andWhere('r.scheduledDate < :fDay');
        }
        if (!empty($filters['inactiveOwner'])) {
            $qb->andWhere('lo.active = false')->andWhere('r.scheduledDate >= :fDay')->andWhere('r.status IN (:fActive)')
                ->setParameter('fActive', CleaningRequestRepository::ACTIVE_STATUSES);
        }
        if (str_contains((string) $qb->getDQLPart('where'), ':fDay')) {
            $qb->setParameter('fDay', $day, Types::DATE_MUTABLE);
        }
        if (is_string($status) && isset(CleaningRequest::STATUS_LABELS[$status])) {
            $qb->andWhere('r.status = :fStatus')->setParameter('fStatus', $status);
        }
        $date = $filters['date'] ?? null;
        $parsed = is_string($date) && '' !== $date ? \DateTime::createFromFormat('!Y-m-d', $date) : false;
        if ($parsed) {
            $qb->andWhere('r.scheduledDate = :fDate')->setParameter('fDate', $parsed, Types::DATE_MUTABLE);
        }

        return $qb;
    }

    private function day(?\DateTimeInterface $today): \DateTime
    {
        return new \DateTime(($today ?? new \DateTimeImmutable('today', new \DateTimeZone('Europe/Paris')))->format('Y-m-d'));
    }
}
