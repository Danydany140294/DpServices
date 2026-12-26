<?php

namespace App\Service\Time;

/**
 * LOT 4 : une seule règle d'affichage de l'heure, partout (calendrier, tableau de bord, listes).
 *
 * 1. L'heure du logement d'abord (« 14:00 »).
 * 2. Puis « soit 11:00 à votre heure » seulement si l'heure de la personne qui regarde est différente.
 *
 * Le décalage n'est jamais écrit en dur : il vient des fuseaux (celui du secteur du logement et celui
 * de la personne), calculé à la date de la mission. L'heure d'été et l'heure d'hiver sont donc prises
 * en compte, et une mission proche de minuit peut tomber la veille ou le lendemain « à votre heure ».
 */
final class MissionTime
{
    /**
     * @return array{heure: string, autre: ?string, decale: bool}
     *                                                            heure : « 14:00 » (heure du logement) ;
     *                                                            autre : « soit 11:00 à votre heure » (ou « soit 23:30 la veille à votre heure »), sinon null
     */
    public static function pourLecteur(\DateTimeImmutable $debutLocal, \DateTimeZone $zoneLecteur): array
    {
        $chezLui = $debutLocal->setTimezone($zoneLecteur);
        $heure = $debutLocal->format('H:i');
        if ($chezLui->format('Y-m-d H:i') === $debutLocal->format('Y-m-d H:i')) {
            return ['heure' => $heure, 'autre' => null, 'decale' => false];
        }

        $jours = (int) (new \DateTimeImmutable($debutLocal->format('Y-m-d')))->diff(new \DateTimeImmutable($chezLui->format('Y-m-d')))->format('%r%a');
        $quand = match (true) {
            0 === $jours => '',
            -1 === $jours => ' la veille',
            1 === $jours => ' le lendemain',
            default => ' le '.$chezLui->format('d/m'),
        };

        return ['heure' => $heure, 'autre' => sprintf('soit %s%s à votre heure', $chezLui->format('H:i'), $quand), 'decale' => true];
    }
}
