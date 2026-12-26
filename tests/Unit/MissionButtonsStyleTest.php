<?php

namespace App\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Session 3, point 2 : « Terminer » recouvrait « Commencer ». Trois définitions
 * contradictoires de .mission-row__complete-btn (pilule, rond 42 px, rond 30 px)
 * : la dernière, un rond de 30 px, laissait déborder le texte « Terminer ».
 */
final class MissionButtonsStyleTest extends TestCase
{
    private function css(): string
    {
        return \App\Tests\Support\ServedCss::read();
    }

    public function testCompleteButtonIsDefinedOnceWithoutFixedSize(): void
    {
        preg_match_all('/(?:^|\})\s*\.mission-row__complete-btn\s*\{([^}]*)\}/m', $this->css(), $m);
        self::assertCount(1, $m[0], 'une seule définition de base de .mission-row__complete-btn');
        self::assertDoesNotMatchRegularExpression('/(^|[;\s])(width|height)\s*:/', $m[1][0], 'pas de taille fixe : le texte doit tenir dans le bouton');
    }

    public function testActionsAreGroupedInAWrappingContainer(): void
    {
        // LOT 3 : les boutons de la mission du moment sont rangés dans une grille (.btn-ligne) : rien ne se chevauche.
        self::assertMatchesRegularExpression('/\.btn-ligne\s*\{[^}]*display:\s*grid/', $this->css());
        $twig = (string) file_get_contents(__DIR__.'/../../templates/cleaner/index.html.twig');
        self::assertStringContainsString('btn-ligne', $twig);
    }
}
