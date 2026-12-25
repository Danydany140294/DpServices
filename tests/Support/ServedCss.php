<?php

namespace App\Tests\Support;

/**
 * Lot 2 : la feuille servie est assets/styles/app.css, construite par Webpack Encore
 * (public/build, ignoré par Git). Ce lecteur suit ses @import dans l'ordre et rend
 * le texte complet, comme le navigateur le reçoit (sans la minification).
 */
final class ServedCss
{
    private static ?string $css = null;

    public static function read(): string
    {
        return self::$css ??= str_replace("\r\n", "\n", self::load(\dirname(__DIR__, 2).'/assets/styles/app.css'));
    }

    private static function load(string $file): string
    {
        $css = (string) file_get_contents($file);

        return (string) preg_replace_callback('/@import\s+["\']([^"\']+)["\'];/', static fn (array $m): string => self::load(\dirname($file).'/'.$m[1]), $css);
    }
}
