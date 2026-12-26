<?php

namespace App\Service\Mission;

use App\Entity\CleaningRequest;
use App\Entity\MissionChecklistItem;
use App\Repository\MissionChecklistItemRepository;
use App\Repository\MissionPhotoRepository;

/**
 * LOT 3 : contrôle avant d'envoyer la fin d'une mission. Jamais bloquant : s'il reste des tâches
 * non cochées ou s'il manque des photos, l'agent DOIT dire pourquoi (vérifié côté serveur), puis
 * la fin part « à valider » comme avant (MissionWorkflow inchangé).
 */
final class FinishCheck
{
    public const PHOTOS_REQUIRED = 3;

    /** Raisons proposées à l'agent. « Autre » demande une précision écrite. */
    public const REASONS = [
        'no_product' => 'Produit ou matériel manquant',
        'no_access' => 'Pièce fermée ou inaccessible',
        'no_time' => 'Pas assez de temps prévu',
        'not_needed' => 'Pas nécessaire cette fois',
        'no_network' => 'Pas de réseau pour envoyer les photos',
        'other' => 'Autre raison',
    ];

    public function __construct(
        private readonly MissionChecklistItemRepository $items,
        private readonly MissionPhotoRepository $photos,
    ) {
    }

    /**
     * @return array{items: list<MissionChecklistItem>, total: int, done: int, missing: list<MissionChecklistItem>, photos: int, photosRequired: int, missingPhotos: int, reasonRequired: bool}
     */
    public function evaluate(CleaningRequest $m): array
    {
        $items = $this->items->forMission($m);
        $missing = array_values(array_filter($items, fn (MissionChecklistItem $i) => !$i->isDone()));
        $photos = $this->photos->countFor($m);
        $missingPhotos = max(0, self::PHOTOS_REQUIRED - $photos);

        return [
            'items' => $items,
            'total' => \count($items),
            'done' => \count($items) - \count($missing),
            'missing' => $missing,
            'photos' => $photos,
            'photosRequired' => self::PHOTOS_REQUIRED,
            'missingPhotos' => $missingPhotos,
            'reasonRequired' => [] !== $missing || $missingPhotos > 0,
        ];
    }

    /**
     * @return array{reason: ?string, note: ?string}
     *
     * @throws \InvalidArgumentException message lisible si la raison manque alors qu'elle est demandée
     */
    public function checkReason(CleaningRequest $m, ?string $reason, ?string $note): array
    {
        $state = $this->evaluate($m);
        $reason = null !== $reason && isset(self::REASONS[$reason]) ? $reason : null;
        $note = null !== $note ? trim($note) : null;
        if (!$state['reasonRequired']) {
            return ['reason' => null, 'note' => '' === $note ? null : $note];
        }
        if (null === $reason) {
            throw new \InvalidArgumentException(self::summary($state).' : dites pourquoi avant de terminer.');
        }
        if ('other' === $reason && (null === $note || '' === $note)) {
            throw new \InvalidArgumentException('Vous avez choisi « Autre raison » : écrivez-la en quelques mots.');
        }

        return ['reason' => $reason, 'note' => '' === $note ? null : $note];
    }

    /** @param array{total: int, done: int, missing: list<MissionChecklistItem>, photos: int, photosRequired: int, missingPhotos: int} $state */
    public static function summary(array $state): string
    {
        $parts = [];
        if ([] !== $state['missing']) {
            $n = \count($state['missing']);
            $parts[] = sprintf('%d tâche%s non cochée%s', $n, $n > 1 ? 's' : '', $n > 1 ? 's' : '');
        }
        if ($state['missingPhotos'] > 0) {
            $parts[] = sprintf('%d photo%s sur %d', $state['photos'], $state['photos'] > 1 ? 's' : '', $state['photosRequired']);
        }

        return ucfirst(implode(' et ', $parts));
    }

    public static function reasonLabel(?string $reason): ?string
    {
        return null === $reason ? null : (self::REASONS[$reason] ?? $reason);
    }
}
