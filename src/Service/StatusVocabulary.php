<?php

namespace App\Service;

use App\Entity\CleaningRequest;
use App\Entity\Incident;

/**
 * Session 3, point 18 : aucun statut en anglais à l'écran, y compris dans
 * l'historique. Les nouvelles lignes sont écrites en français ; les anciennes
 * (« PENDING → CANCELLED ») sont traduites à l'affichage, sans toucher la base.
 */
final class StatusVocabulary
{
    /** Statuts des prospects : un seul endroit pour leur libellé. */
    public const LEAD_LABELS = [
        'NEW' => 'Nouveau',
        'CONTACTED' => 'Contacté',
        'DISCUSSION' => 'En discussion',
        'QUOTE_SENT' => 'Devis envoyé',
        'TO_FOLLOW_UP' => 'À relancer',
        'CLIENT' => 'Client',
        'LOST' => 'Perdu',
        'OUT_OF_AREA' => 'Hors zone',
    ];

    /** Session 3, point 31 : statuts des devis. */
    public const DEVIS_LABELS = [
        'brouillon' => 'Brouillon',
        'envoye' => 'Envoyé',
        'accepte' => 'Accepté',
        'refuse' => 'Refusé',
    ];

    public static function devis(?string $status): string
    {
        return self::DEVIS_LABELS[$status] ?? (string) $status;
    }

    public static function lead(?string $status): string
    {
        return self::LEAD_LABELS[$status] ?? (string) $status;
    }

    /** @return array<string, string> code → libellé, tous domaines confondus */
    public static function all(): array
    {
        return CleaningRequest::STATUS_LABELS + self::LEAD_LABELS + Incident::STATUSES;
    }

    /** Remplace dans un texte libre les codes de statut écrits en entier (mot isolé). */
    public static function translate(?string $text): ?string
    {
        if (null === $text || '' === $text) {
            return $text;
        }
        $codes = array_keys(self::all());
        usort($codes, static fn ($a, $b) => strlen($b) <=> strlen($a));
        $pattern = '/(?<![\p{L}\d_])('.implode('|', array_map(static fn ($c) => preg_quote($c, '/'), $codes)).')(?![\p{L}\d_])/u';

        return preg_replace_callback($pattern, static function (array $m): string {
            $code = $m[1];

            // Les codes en minuscules (« open », « resolved »…) ne sont traduits que
            // s'ils sont seuls : dans une phrase, ce sont des mots ordinaires.
            return $code === strtolower($code) && !ctype_upper($code[0]) ? $code : self::all()[$code];
        }, $text) ?? $text;
    }

    /** Une valeur seule (ancienne / nouvelle valeur d'un changement). */
    public static function value(mixed $value): mixed
    {
        if (!is_string($value)) {
            return $value;
        }

        return self::all()[$value] ?? self::translate($value);
    }
}
