<?php

namespace App\Service\Privacy;

use App\Entity\ActivityLog;
use App\Entity\CleaningRequest;
use App\Entity\Incident;
use App\Entity\Notification;
use App\Entity\Property;
use App\Entity\User;
use App\Service\ActivityLogService;
use App\Service\UserDeactivationService;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Partie 2 h : export et anonymisation des données d'une personne (admin).
 *
 * L'export ne contient jamais de mot de passe, de jeton ni de code d'accès.
 * L'anonymisation est DÉFINITIVE : elle efface l'identité (nom, e-mail,
 * téléphone, secteur), rend la connexion impossible, supprime les
 * notifications et remplace le nom et l'e-mail dans l'historique. Les
 * missions, logements et signalements restent (historique de l'activité),
 * rattachés au compte anonyme.
 */
final class PersonalDataService
{
    public const ANONYMOUS_DOMAIN = 'anonyme.invalid';
    public const REPLACEMENT = '[personne anonymisée]';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ActivityLogService $journal,
        private readonly UserDeactivationService $deactivation,
    ) {
    }

    public static function isAnonymized(User $user): bool
    {
        return str_ends_with((string) $user->getEmail(), '@'.self::ANONYMOUS_DOMAIN);
    }

    /** Raison du refus, ou null si l'anonymisation est permise. */
    public function refusal(User $user, ?User $actor): ?string
    {
        return match (true) {
            self::isAnonymized($user) => 'Ce compte est déjà anonymisé.',
            in_array('ROLE_ADMIN', $user->getRoles(), true) => 'Un compte administrateur ne peut pas être anonymisé ici.',
            null !== $actor && $actor->getId() === $user->getId() => 'Vous ne pouvez pas anonymiser votre propre compte.',
            default => null,
        };
    }

    /** @return array<string, mixed> */
    public function export(User $user): array
    {
        $date = static fn (?\DateTimeInterface $d, string $f = 'Y-m-d H:i'): ?string => $d?->format($f);
        $roles = array_values(array_diff($user->getRoles(), ['ROLE_USER']));

        $properties = $this->em->getRepository(Property::class)->findBy(['owner' => $user], ['id' => 'ASC']);
        $missions = $this->em->createQueryBuilder()
            ->select('m', 'p')->from(CleaningRequest::class, 'm')->join('m.property', 'p')
            ->where('p.owner = :u OR m.assignedCleaner = :u')->setParameter('u', $user)
            ->orderBy('m.scheduledDate', 'ASC')->getQuery()->getResult();
        $notifications = $this->em->getRepository(Notification::class)->findBy(['recipient' => $user], ['createdAt' => 'ASC']);
        $incidents = $this->em->getRepository(Incident::class)->findBy(['reporter' => $user], ['createdAt' => 'ASC']);
        $logs = $this->em->getRepository(ActivityLog::class)->findBy(['author' => $user], ['createdAt' => 'ASC']);

        $this->journal->log('Export des données personnelles', null, 'Utilisateur n° '.$user->getId());

        return [
            'exporte_le' => (new \DateTimeImmutable())->format(\DATE_ATOM),
            'compte' => [
                'id' => $user->getId(),
                'prenom' => $user->getFirstname(),
                'nom' => $user->getLastname(),
                'email' => $user->getEmail(),
                'telephone' => $user->getPhone(),
                'secteur' => $user->getSector(),
                'roles' => $roles,
                'actif' => $user->isActive(),
                'cree_le' => $date($user->getCreatedAt()),
            ],
            'logements' => array_map(static fn (Property $p) => [
                'nom' => $p->getName(), 'ville' => $p->getCity(), 'adresse' => $p->getAddress(),
                'secteur' => $p->getSector(), 'consignes' => $p->getInstructions(),
                // Les codes d'accès ne sont jamais exportés (secret partagé avec l'équipe).
            ], $properties),
            'missions' => array_map(static fn (CleaningRequest $m) => [
                'logement' => $m->getProperty()?->getName(),
                'date' => $date($m->getScheduledDate(), 'Y-m-d'),
                'heure' => $date($m->getScheduledTime(), 'H:i'),
                'statut' => $m->getStatus(),
                'role' => $m->getAssignedCleaner()?->getId() === $user->getId() ? 'agent' : 'propriétaire',
                'commentaire' => $m->getComment(),
                'debut_reel' => $date($m->getStartedAt()),
                'fin_reelle' => $date($m->getFinishedAt()),
            ], $missions),
            'notifications' => array_map(static fn (Notification $n) => [
                'date' => $date($n->getCreatedAt()), 'message' => $n->getMessage(),
            ], $notifications),
            'problemes_signales' => array_map(static fn (Incident $i) => [
                'date' => $date($i->getCreatedAt()), 'type' => $i->getTypeLabel(), 'description' => $i->getDescription(), 'statut' => $i->getStatusLabel(),
            ], $incidents),
            'actions_enregistrees' => array_map(static fn (ActivityLog $l) => [
                'date' => $date($l->getCreatedAt()), 'action' => $l->getAction(), 'objet' => $l->getSubject(),
            ], $logs),
        ];
    }

    public function anonymize(User $user, ?User $actor): void
    {
        if (null !== ($why = $this->refusal($user, $actor))) {
            throw new \LogicException($why);
        }
        if ($user->isActive()) {
            // Désassigne les missions à venir et prévient les admins, comme une désactivation.
            $this->deactivation->deactivate($user);
        }

        $needles = array_values(array_filter([
            trim($user->getFirstname().' '.$user->getLastname()),
            (string) $user->getEmail(),
            (string) $user->getPhone(),
        ], static fn (string $s) => mb_strlen($s) >= 4));

        $id = (int) $user->getId();
        $user->setFirstname('Anonyme')
            ->setLastname('n° '.$id)
            ->setEmail(sprintf('anonyme-%d@%s', $id, self::ANONYMOUS_DOMAIN))
            ->setPhone(null)
            ->setSector(null)
            ->setActive(false)
            ->setActivationTokenHash(null)
            ->setActivationTokenExpiresAt(null)
            ->setPasswordResetTokenHash(null)
            ->setPasswordResetExpiresAt(null)
            // Valeur qui n'est pas une empreinte valide : aucune connexion possible.
            ->setPassword('!anonymise-'.bin2hex(random_bytes(16)));

        $this->em->createQueryBuilder()->delete(Notification::class, 'n')
            ->where('n.recipient = :u')->setParameter('u', $user)->getQuery()->execute();
        $this->scrubHistory($needles);
        $this->em->flush();

        $this->journal->log('Données personnelles anonymisées', null, 'Utilisateur n° '.$id);
    }

    /** Remplace nom, e-mail et téléphone dans le détail et les valeurs de l'historique. @param list<string> $needles */
    private function scrubHistory(array $needles): void
    {
        if ([] === $needles) {
            return;
        }
        /** @var ActivityLog $log */
        foreach ($this->em->getRepository(ActivityLog::class)->findAll() as $log) {
            $description = $log->getDescription();
            $newDescription = null === $description ? null : str_ireplace($needles, self::REPLACEMENT, $description);
            $changes = $log->getChanges();
            $newChanges = array_map(static fn (array $c) => [
                'field' => $c['field'],
                'old' => null === $c['old'] ? null : str_ireplace($needles, self::REPLACEMENT, $c['old']),
                'new' => null === $c['new'] ? null : str_ireplace($needles, self::REPLACEMENT, $c['new']),
            ], $changes);
            if ($newDescription !== $description) {
                $log->setDescription($newDescription);
            }
            if ($newChanges !== $changes) {
                $log->setChanges($newChanges);
            }
        }
    }
}
