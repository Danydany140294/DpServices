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
        $css = str_replace("\r\n", "\n", \App\Tests\Support\ServedCss::read());
        self::assertMatchesRegularExpression('/@media \(min-width: 769px\) and \(max-width: 1279px\) \{[^@]*\.users-table \.row-actions \{ flex-direction: column;/', $css);
        self::assertMatchesRegularExpression('/@media \(min-width: 769px\) \{\s*\.users-card \{ overflow-x: auto; \}/', $css);
        // LOT 4 : calendrier sans FullCalendar ; jours du mois et boutons de vue à 44 px au moins.
        $cal = (string) file_get_contents(\dirname(__DIR__, 2).'/assets/styles/ecrans/calendrier-lot4.css');
        self::assertMatchesRegularExpression('/\.cal-jour-num \{[^}]*min-height: 48px;/', $cal);
        self::assertMatchesRegularExpression('/\.cal-vues a \{[^}]*min-height: 44px;/', $cal);
        self::assertDoesNotMatchRegularExpression('/font-size:\s*(?:[0-9]|1[0-3])px/', $cal);
        // Connexion sur téléphone (après le test sur iPhone) : plus compacte, mais saisie à 16 px et zones de 44 px.
        self::assertMatchesRegularExpression('/@media \(max-width: 767px\) \{[^@]*\.cx-colonne \{ width: min\(300px, 100%\);[^@]*\.cx-form \.champ input \{ min-height: 44px;[^}]*font-size: 16px; \}[^@]*\.mdp \.icone-btn \{ width: 44px; height: 44px;/', $css);
        // Lot 2 : plus aucun texte sous 14 px (l'ancienne règle téléphone à 10 px est relevée).
        self::assertDoesNotMatchRegularExpression('/font-size:\s*(?:[0-9]|1[0-3])px/', $css);
    }
}
