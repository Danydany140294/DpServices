<?php

namespace App\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Lot 2 : les pages chargent la feuille construite par Webpack Encore depuis assets/styles/app.css
 * (en-tête commun _interface/_tete.html.twig). Ce test vérifie le branchement et la présence des classes récentes.
 */
final class ServedStylesTest extends TestCase
{
    public function testBaseLayoutServesPublicStylesheet(): void
    {
        $base = (string) file_get_contents(__DIR__.'/../../templates/base.html.twig');
        self::assertStringContainsString('_interface/_tete.html.twig', $base);
        self::assertStringContainsString("encore_entry_link_tags('app')", (string) file_get_contents(__DIR__.'/../../templates/_interface/_tete.html.twig'));
        self::assertStringContainsString("import './styles/app.css'", (string) file_get_contents(__DIR__.'/../../assets/app.js'));
        self::assertFileDoesNotExist(__DIR__.'/../../public/css/app.css', "plus d'ancienne feuille servie à côté");
    }

    public function testClassesUsedByRecentPagesExistInServedStylesheet(): void
    {
        $css = \App\Tests\Support\ServedCss::read();
        foreach ([
            '.score-detail', '.score-detail__stale', '.mission-row__start-btn', '.mission-real-times',
            '.property-access', '.property-access__codes', '.mission-row__incident-link',
            '.incident-status-form', '.incident-filters', '.log-changes', '.log-changes__old',
            '.login-forgot', '.dash-todo', '.action-btn--text', '.logout-form',
        ] as $selector) {
            self::assertStringContainsString($selector.' ', $css, $selector.' absent de la feuille servie');
        }
    }
}
