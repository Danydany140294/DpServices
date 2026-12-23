<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * Session 4, point A1 : trace de l'envoi AUTOMATIQUE d'un rapport mensuel.
 * La contrainte d'unicité (propriétaire, mois) garantit qu'un même rapport
 * ne part jamais deux fois tout seul, même si la tâche est relancée.
 * Les envois manuels de l'admin sont notés dans l'historique, pas ici.
 */
#[ORM\Entity]
#[ORM\Table(name: 'owner_report_dispatch')]
#[ORM\UniqueConstraint(name: 'uniq_owner_report_period', columns: ['owner_id', 'period'])]
class OwnerReportDispatch
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private User $owner;

    /** Mois concerné, « AAAA-MM ». */
    #[ORM\Column(length: 7)]
    private string $period;

    #[ORM\Column]
    private \DateTimeImmutable $sentAt;

    public function __construct(User $owner, string $period)
    {
        $this->owner = $owner;
        $this->period = $period;
        $this->sentAt = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getOwner(): User
    {
        return $this->owner;
    }

    public function getPeriod(): string
    {
        return $this->period;
    }

    public function getSentAt(): \DateTimeImmutable
    {
        return $this->sentAt;
    }
}
