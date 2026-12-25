<?php

namespace App\Repository;

use App\Entity\Sector;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<Sector> */
class SectorRepository extends ServiceEntityRepository
{
    /** @var array<string, Sector>|null secteurs par nom normalisé (le temps d'une requête) */
    private ?array $byName = null;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Sector::class);
    }

    /** @return list<Sector> */
    public function findAllOrdered(): array
    {
        return $this->findBy([], ['name' => 'ASC']);
    }

    /** @return array<string, Sector> */
    public function byNormalizedName(): array
    {
        if (null === $this->byName) {
            $this->byName = [];
            foreach ($this->findAllOrdered() as $s) {
                $this->byName[Sector::normalize($s->getName())] = $s;
            }
        }

        return $this->byName;
    }

    public function findOneByLooseName(?string $name): ?Sector
    {
        if (null === $name || '' === trim($name)) {
            return null;
        }

        return $this->byNormalizedName()[Sector::normalize($name)] ?? null;
    }

    public function forget(): void
    {
        $this->byName = null;
    }
}
