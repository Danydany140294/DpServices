<?php

namespace App\Repository;

use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Security\Core\Exception\UnsupportedUserException;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\PasswordUpgraderInterface;

/**
 * @extends ServiceEntityRepository<User>
 */
class UserRepository extends ServiceEntityRepository implements PasswordUpgraderInterface
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, User::class);
    }

    /**
     * Used to upgrade (rehash) the user's password automatically over time.
     */
    public function upgradePassword(PasswordAuthenticatedUserInterface $user, string $newHashedPassword): void
    {
        if (!$user instanceof User) {
            throw new UnsupportedUserException(sprintf('Instances of "%s" are not supported.', $user::class));
        }

        $user->setPassword($newHashedPassword);
        $this->getEntityManager()->persist($user);
        $this->getEntityManager()->flush();
    }

    //    /**
    //     * @return User[] Returns an array of User objects
    //     */
    //    public function findByExampleField($value): array
    //    {
    //        return $this->createQueryBuilder('u')
    //            ->andWhere('u.exampleField = :val')
    //            ->setParameter('val', $value)
    //            ->orderBy('u.id', 'ASC')
    //            ->setMaxResults(10)
    //            ->getQuery()
    //            ->getResult()
    //        ;
    //    }

    //    public function findOneBySomeField($value): ?User
    //    {
    //        return $this->createQueryBuilder('u')
    //            ->andWhere('u.exampleField = :val')
    //            ->setParameter('val', $value)
    //            ->getQuery()
    //            ->getOneOrNullResult()
    //        ;
    //    }

    /** B18 : vrai si ce compte est le seul administrateur actif (ni suppression, ni désactivation, ni rétrogradation). */
    public function isLastActiveAdmin(User $user): bool
    {
        if (!$user->isActive() || !in_array('ROLE_ADMIN', $user->getRoles(), true)) {
            return false;
        }
        $others = array_filter($this->findByRole('ROLE_ADMIN'), fn (User $u) => $u->getId() !== $user->getId() && $u->isActive());

        return [] === $others;
    }

    public function findByRole(string $role): array
    {
        $conn = $this->getEntityManager()->getConnection();
        // Session 3, point 12 : ordre alphabétique (nom, prénom), stable.
        $sql = 'SELECT id FROM "user" WHERE roles::text LIKE :role ORDER BY lower(lastname) ASC, lower(firstname) ASC, id ASC';
        $ids = $conn->executeQuery($sql, ['role' => '%'.$role.'%'])->fetchAllAssociative();

        $result = [];
        foreach ($ids as $row) {
            $result[] = $this->find($row['id']);
        }

        return $result;
    }

    /**
     * Agents actifs proposables à l'assignation ; l'agent actuel reste dans la
     * liste même s'il a été désactivé, pour ne pas vider le champ à l'édition.
     *
     * @return User[]
     */
    public function findActiveCleaners(?User $keep = null): array
    {
        $cleaners = array_values(array_filter($this->findByRole('ROLE_CLEANER'), fn (User $u) => $u->isActive() || ($keep && $u->getId() === $keep->getId())));

        return $cleaners;
    }
}
