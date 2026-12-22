<?php

namespace App\Service\Google;

use App\Entity\CleaningRequest;

/**
 * Titre de l'événement Google d'une mission (décision B16) :
 * « Ménage <logement> », précédé une seule fois de « ANNULÉ - » si la mission
 * est annulée dans l'application (l'événement est conservé, pas supprimé).
 */
final class GoogleEventTitle
{
    public const CANCELLED_PREFIX = 'ANNULÉ - ';

    public static function for(CleaningRequest $mission): string
    {
        $title = sprintf('Ménage %s', $mission->getProperty()?->getName() ?? 'Bien inconnu');

        return CleaningRequest::STATUS_CANCELLED === $mission->getStatus() ? self::CANCELLED_PREFIX.$title : $title;
    }

    /** Vrai pour un titre marqué annulé (avec ou sans accent, quelle que soit la casse). */
    public static function isCancelled(?string $summary): bool
    {
        $s = ltrim((string) $summary);
        $head = mb_strtoupper(mb_substr($s, 0, 6));

        return 'ANNULÉ' === $head || 'ANNULE' === $head;
    }
}
