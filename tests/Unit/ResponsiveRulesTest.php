<?php

namespace App\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Session 3, point 28 : colonne Actions non coupée sur petit écran d'ordinateur,
 * boutons du calendrier de 44 px sur téléphone. Vérifié à l'écran (1024 et 375 px) ;
 * ce test garde les règles en place.
 */
final class ResponsiveRulesTest extends TestCase
{
    public function testRulesArePresent(): void
    {
        $css = str_replace("\r\n", "\n", (string) file_get_contents(__DIR__.'/../../public/css/app.css'));
        self::assertMatchesRegularExpression('/@media \(min-width: 769px\) and \(max-width: 1279px\) \{[^@]*\.users-table \.row-actions \{ flex-direction: column;/', $css);
        self::assertMatchesRegularExpression('/@media \(min-width: 769px\) \{\s*\.users-card \{ overflow-x: auto; \}/', $css);
        self::assertMatchesRegularExpression('/#calendar \.fc-button \{ min-height: 44px; min-width: 44px; padding: [^;]+ !important; font-size: [^;]+ !important; \}/', $css);
        // La règle téléphone d'origine (10 px, !important) précède la nouvelle : la nouvelle l'emporte.
        self::assertGreaterThan(strpos($css, 'font-size: 10px !important; }'), strpos($css, 'min-height: 44px; min-width: 44px'));
    }
}
