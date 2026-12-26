<?php

namespace App\Service\Owner;

use App\Entity\CleaningRequest;
use App\Entity\MissionPhoto;
use App\Entity\User;
use App\Repository\MissionPhotoRepository;
use App\Service\Mission\MissionPhotoPolicy;
use Doctrine\ORM\EntityManagerInterface;

/**
 * A3 (27/12/2026) : « Votre logement est prêt ».
 *
 * Un ménage est « prêt » quand l'admin a validé la fin (statut terminé). Le serveur retient deux moments
 * par ménage : l'ouverture plein écran déjà montrée (une seule fois, même sur un autre appareil) et les
 * photos ouvertes (la carte dorée de l'accueil disparaît ensuite). Seulement les ménages des logements
 * du propriétaire connecté ; jamais avant la validation. Les ménages validés avant cette mise à jour sont
 * marqués « déjà vus » par la migration : rien ne s'affiche pour eux.
 */
final class OwnerReady
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly MissionPhotoRepository $photos,
        private readonly MissionPhotoPolicy $policy,
    ) {
    }

    /**
     * Ménages prêts dont les photos n'ont pas encore été ouvertes, le plus récent d'abord.
     *
     * @return list<array{m: CleaningRequest, photo: ?MissionPhoto, ouvrir: bool}>
     */
    public function prets(User $owner): array
    {
        /** @var list<CleaningRequest> $missions */
        $missions = $this->em->getRepository(CleaningRequest::class)->createQueryBuilder('m')
            ->addSelect('p')->join('m.property', 'p')
            ->where('p.owner = :o')->andWhere('m.status = :st')->andWhere('m.ownerPhotosSeenAt IS NULL')
            ->setParameter('o', $owner)->setParameter('st', CleaningRequest::STATUS_COMPLETED)
            ->orderBy('m.completedAt', 'DESC')->addOrderBy('m.scheduledDate', 'DESC')
            ->setMaxResults(12)
            ->getQuery()->getResult();

        $prets = [];
        foreach ($missions as $m) {
            // Contrôle LOT 3 répété : la règle des photos reste celle du serveur.
            $photos = $this->policy->canView($owner, $m) ? $this->photos->forMission($m) : [];
            $prets[] = ['m' => $m, 'photo' => $photos[0] ?? null, 'ouvrir' => null === $m->getOwnerReadyShownAt()];
        }

        return $prets;
    }

    /**
     * Retient que l'ouverture a été montrée, pour ces ménages seulement s'ils sont à ce propriétaire et terminés.
     *
     * @param list<int> $ids
     */
    public function marquerMontre(User $owner, array $ids): int
    {
        if ([] === $ids) {
            return 0;
        }

        return (int) $this->em->createQuery(
            'UPDATE '.CleaningRequest::class.' m SET m.ownerReadyShownAt = :now
             WHERE m.id IN (:ids) AND m.status = :st AND m.ownerReadyShownAt IS NULL
             AND m.property IN (SELECT p.id FROM App\Entity\Property p WHERE p.owner = :o)'
        )->setParameter('now', new \DateTimeImmutable())->setParameter('ids', $ids)
            ->setParameter('st', CleaningRequest::STATUS_COMPLETED)->setParameter('o', $owner)
            ->execute();
    }

    /** Le propriétaire ouvre le suivi d'un ménage prêt : photos vues, l'ouverture ne reviendra pas. */
    public function marquerPhotosVues(User $owner, CleaningRequest $m): void
    {
        if (CleaningRequest::STATUS_COMPLETED !== $m->getStatus() || $m->getProperty()?->getOwner()?->getId() !== $owner->getId()) {
            return;
        }
        if (null !== $m->getOwnerPhotosSeenAt()) {
            return;
        }
        $now = new \DateTimeImmutable();
        $m->setOwnerPhotosSeenAt($now);
        if (null === $m->getOwnerReadyShownAt()) {
            $m->setOwnerReadyShownAt($now);
        }
        $this->em->flush();
    }
}
