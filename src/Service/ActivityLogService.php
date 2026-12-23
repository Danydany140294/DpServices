<?php

namespace App\Service;

use App\Entity\ActivityLog;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * Historique des actions importantes : qui (auteur connecté, « Système » pour
 * une tâche planifiée), quoi, quand, et (partie 2 g) sur quel objet, avec
 * l'ancienne et la nouvelle valeur de chaque champ changé.
 *
 * Jamais de secret : tout champ dont le nom évoque un mot de passe, un jeton,
 * une clé ou un code d'accès est enregistré « modifié », sans valeur.
 */
class ActivityLogService
{
    /** Motif des champs dont la valeur n'est jamais écrite. */
    public const SECRET_FIELD = '/(pass|mot de passe|token|jeton|secret|cl[ée]|key|code|consigne)/iu';
    public const MASK = '(modifié, valeur non enregistrée)';
    private const MAX_VALUE = 300;

    public function __construct(
        private EntityManagerInterface $em,
        private Security $security,
    ) {
    }

    /**
     * @param list<array{field: string, old: ?string, new: ?string}> $changes
     */
    public function log(string $action, ?string $description = null, ?string $subject = null, array $changes = []): void
    {
        $log = new ActivityLog();
        $log->setAction($action);
        $log->setDescription($description);
        $log->setCreatedAt(new \DateTimeImmutable());
        $log->setAuthor($this->security->getUser());
        $log->setSubject($subject);
        $log->setChanges(self::sanitize($changes));

        $this->em->persist($log);
        $this->em->flush();
    }

    /**
     * Compare deux instantanés (champ => valeur lisible) et renvoie les changements.
     *
     * @param array<string, scalar|null> $before
     * @param array<string, scalar|null> $after
     * @param array<string, string>      $labels champ => libellé affiché
     *
     * @return list<array{field: string, old: ?string, new: ?string}>
     */
    public static function diff(array $before, array $after, array $labels = []): array
    {
        $changes = [];
        foreach ($after as $field => $new) {
            $old = $before[$field] ?? null;
            $o = null === $old ? null : (is_bool($old) ? ($old ? 'oui' : 'non') : (string) $old);
            $n = null === $new ? null : (is_bool($new) ? ($new ? 'oui' : 'non') : (string) $new);
            if ($o !== $n) {
                $changes[] = ['field' => $labels[$field] ?? (string) $field, 'old' => $o, 'new' => $n];
            }
        }

        return $changes;
    }

    /**
     * @param list<array{field: string, old: ?string, new: ?string}> $changes
     *
     * @return list<array{field: string, old: ?string, new: ?string}>
     */
    public static function sanitize(array $changes): array
    {
        $out = [];
        foreach ($changes as $c) {
            $field = mb_substr((string) $c['field'], 0, 80);
            if (preg_match(self::SECRET_FIELD, $field)) {
                $out[] = ['field' => $field, 'old' => null, 'new' => self::MASK];
                continue;
            }
            $cut = static fn (?string $v): ?string => null === $v ? null : mb_substr($v, 0, self::MAX_VALUE);
            $out[] = ['field' => $field, 'old' => $cut($c['old']), 'new' => $cut($c['new'])];
        }

        return $out;
    }
}
