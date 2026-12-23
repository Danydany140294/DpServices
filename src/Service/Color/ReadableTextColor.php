<?php

namespace App\Service\Color;

/**
 * Session 3, point 15 : sur une couleur de logement claire (jaune, vert clair…),
 * le texte blanc devient illisible. On choisit blanc ou gris très foncé,
 * celui qui contraste le plus avec le fond.
 */
final class ReadableTextColor
{
    public const LIGHT = '#ffffff';
    public const DARK = '#111827';

    public static function on(?string $background): string
    {
        if (null === $background || !preg_match('/^#?([0-9a-f]{6}|[0-9a-f]{3})$/i', trim($background), $m)) {
            return self::LIGHT;
        }
        $hex = 3 === strlen($m[1]) ? preg_replace('/(.)/', '$1$1', $m[1]) : $m[1];
        $bg = self::luminance(...array_map('hexdec', str_split((string) $hex, 2)));

        return self::ratio($bg, 1.0) >= self::ratio($bg, self::luminance(17, 24, 39)) ? self::LIGHT : self::DARK;
    }

    public static function ratio(float $a, float $b): float
    {
        return (max($a, $b) + 0.05) / (min($a, $b) + 0.05);
    }

    public static function luminance(int|float $r, int|float $g, int|float $b): float
    {
        $lin = static fn ($c) => ($c /= 255) <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;

        return 0.2126 * $lin($r) + 0.7152 * $lin($g) + 0.0722 * $lin($b);
    }
}
