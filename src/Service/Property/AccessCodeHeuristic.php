<?php

namespace App\Service\Property;

/**
 * Session 3, point 3 : repère un texte qui RESSEMBLE à un code d'accès (digicode,
 * boîte à clés, alarme, Wi-Fi…) écrit dans les consignes, qui ne sont pas chiffrées.
 * Sert seulement à prévenir, jamais à bloquer : une fausse alerte est sans gravité.
 * Le même motif est repris côté navigateur (attribut data-code-pattern).
 */
final class AccessCodeHeuristic
{
    /** Mot-clé, puis au plus 25 caractères sans chiffre, puis un jeton d'au moins 3 caractères commençant par un chiffre. */
    public const PATTERN = '(digicode|code(?!\s+postal)|cadenas|bo[iî]te\s*(?:à|a|aux)\s*cl[ée]s?|alarme|mot\s+de\s+passe|wi-?fi)[^0-9\n]{0,25}?[#*]?[0-9][0-9A-Za-z#*]{2,}';

    public static function looksLikeCode(?string $text): bool
    {
        return null !== $text && '' !== trim($text) && 1 === preg_match('/'.self::PATTERN.'/iu', $text);
    }
}
