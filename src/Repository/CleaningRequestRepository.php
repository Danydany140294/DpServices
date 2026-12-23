<?php

namespace App\Repository;

use App\Entity\CleaningRequest;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<CleaningRequest>
 */
class CleaningRequestRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, CleaningRequest::class);
    }

    public function findUpcomingForCleaner(mixed $user, \DateTime $from): array
    {
        $qb = $this->createQueryBuilder('r')
            ->join('r.property', 'p')
            ->where('r.assignedCleaner = :user')
            ->andWhere('r.scheduledDate >= :from')
            ->andWhere('r.status != :cancelled')
            ->setParameter('user', $user)
            ->setParameter('from', $from)
            ->setParameter('cancelled', 'CANCELLED')
            ->orderBy('r.scheduledDate', 'ASC')
            ->addOrderBy('r.scheduledTime', 'ASC');

        // Une mission explicitement assignée à l'agent lui est toujours visible,
        // quel que soit le secteur du logement (vide ou différent du sien).

        return $qb->getQuery()->getResult();
    }

    /**
     * Missions validées dont le jour est passé mais jamais terminées : restent
     * visibles de l'agent (« À terminer ») jusqu'à fin ou annulation.
     *
     * @return CleaningRequest[]
     */
    public function findOverdueForCleaner(mixed $user, \DateTime $today): array
    {
        return $this->createQueryBuilder('r')
            ->where('r.assignedCleaner = :user')
            ->andWhere('r.status = :validated')
            ->andWhere('r.scheduledDate < :today')
            ->setParameter('user', $user)
            ->setParameter('validated', CleaningRequest::STATUS_VALIDATED)
            ->setParameter('today', $today)
            ->orderBy('r.scheduledDate', 'ASC')
            ->addOrderBy('r.scheduledTime', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /** Nombre de missions validées dont le jour est passé, jamais terminées (tableau de bord admin). */
    public function countOverdue(\DateTime $today): int
    {
        return (int) $this->createQueryBuilder('r')
            ->select('COUNT(r.id)')
            ->where('r.status = :validated')
            ->andWhere('r.scheduledDate < :today')
            ->setParameter('validated', CleaningRequest::STATUS_VALIDATED)
            ->setParameter('today', $today)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /** Statuts d'une mission encore « vivante » (ni terminée, ni annulée, ni en attente de la validation de fin). */
    public const ACTIVE_STATUSES = [CleaningRequest::STATUS_PENDING, CleaningRequest::STATUS_VALIDATED, CleaningRequest::STATUS_PENDING_MODIFICATION];

    /** Session 3, point 10 : missions à venir encore actives sur les logements d'un propriétaire. */
    public function countUpcomingForOwner(\App\Entity\User $owner, \DateTime $today): int
    {
        return (int) $this->createQueryBuilder('r')
            ->select('COUNT(r.id)')
            ->join('r.property', 'p')
            ->where('p.owner = :owner')
            ->andWhere('r.scheduledDate >= :today')
            ->andWhere('r.status IN (:active)')
            ->setParameter('owner', $owner)
            ->setParameter('today', $today)
            ->setParameter('active', self::ACTIVE_STATUSES)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /** Session 3, point 10 : missions à venir encore actives dont le propriétaire est désactivé. */
    public function countUpcomingForInactiveOwners(\DateTime $today): int
    {
        return (int) $this->createQueryBuilder('r')
            ->select('COUNT(r.id)')
            ->join('r.property', 'p')
            ->join('p.owner', 'o')
            ->where('o.active = false')
            ->andWhere('r.scheduledDate >= :today')
            ->andWhere('r.status IN (:active)')
            ->setParameter('today', $today)
            ->setParameter('active', self::ACTIVE_STATUSES)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /** Session 3, point 4 : demandes jamais validées dont la date est passée. */
    public function countPastPending(\DateTime $today): int
    {
        return (int) $this->createQueryBuilder('r')
            ->select('COUNT(r.id)')
            ->where('r.status = :pending')
            ->andWhere('r.scheduledDate < :today')
            ->setParameter('pending', CleaningRequest::STATUS_PENDING)
            ->setParameter('today', $today)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /** Missions validées à venir sans agent assigné (tableau de bord admin). */
    public function countUpcomingWithoutAgent(\DateTime $today): int
    {
        return (int) $this->createQueryBuilder('r')
            ->select('COUNT(r.id)')
            ->where('r.status = :validated')
            ->andWhere('r.assignedCleaner IS NULL')
            ->andWhere('r.scheduledDate >= :today')
            ->setParameter('validated', CleaningRequest::STATUS_VALIDATED)
            ->setParameter('today', $today)
            ->getQuery()
            ->getSingleScalarResult();
    }

    public function findCompletedForCleaner(mixed $user): array
    {
        return $this->createQueryBuilder('r')
            ->where('r.assignedCleaner = :user')
            ->andWhere('r.status = :completed')
            ->setParameter('user', $user)
            ->setParameter('completed', 'COMPLETED')
            ->orderBy('r.scheduledDate', 'DESC')
            ->getQuery()
            ->getResult();
    }

    public function findWithFilters(?string $status, ?string $date): array
{
    $qb = $this->createQueryBuilder('r')
        ->orderBy('r.scheduledDate', 'ASC');

    if ($status) {
        $qb->andWhere('r.status = :status')
           ->setParameter('status', $status);
    }

    // Date au format AAAA-MM-JJ seulement (une valeur invalide faisait une erreur 500).
    $day = $date ? \DateTime::createFromFormat('!Y-m-d', $date) : false;
    if ($day) {
        $qb->andWhere('r.scheduledDate = :date')
           ->setParameter('date', $day);
    }

    return $qb->getQuery()->getResult();
}

public function findWithFiltersQuery(?string $status, ?string $date, bool $overdue = false, bool $unassigned = false, bool $pastPending = false, bool $inactiveOwner = false): \Doctrine\ORM\Query
{
    $qb = $this->createQueryBuilder('r')
        ->orderBy('r.scheduledDate', 'ASC');

    // Session 3, point 10 : missions à venir d'un propriétaire désactivé.
    if ($inactiveOwner) {
        $qb->join('r.property', 'ip')->join('ip.owner', 'io')
            ->andWhere('io.active = false')
            ->andWhere('r.scheduledDate >= :ioDay')->setParameter('ioDay', new \DateTime('today'))
            ->andWhere('r.status IN (:ioActive)')->setParameter('ioActive', self::ACTIVE_STATUSES);
    }

    // Session 3, point 4 : demandes en attente dont la date est passée.
    if ($pastPending) {
        $status = CleaningRequest::STATUS_PENDING;
        $qb->andWhere('r.scheduledDate < :pastDay')->setParameter('pastDay', new \DateTime('today'));
    }

    // Missions validées à venir sans agent.
    if ($unassigned) {
        $status = CleaningRequest::STATUS_VALIDATED;
        $qb->andWhere('r.assignedCleaner IS NULL')->andWhere('r.scheduledDate >= :fromDay')->setParameter('fromDay', new \DateTime('today'));
    }

    // Missions oubliées : validées, jour passé, jamais terminées.
    if ($overdue) {
        $status = CleaningRequest::STATUS_VALIDATED;
        $qb->andWhere('r.scheduledDate < :today')->setParameter('today', new \DateTime('today'));
    }

    if ($status) {
        $qb->andWhere('r.status = :status')
           ->setParameter('status', $status);
    }

    // Date au format AAAA-MM-JJ seulement (une valeur invalide faisait une erreur 500).
    $day = $date ? \DateTime::createFromFormat('!Y-m-d', $date) : false;
    if ($day) {
        $qb->andWhere('r.scheduledDate = :date')
           ->setParameter('date', $day);
    }

    return $qb->getQuery();
}
}