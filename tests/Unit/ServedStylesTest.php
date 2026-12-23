<?php

namespace App\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Les pages chargent public/css/app.css (base.html.twig), pas assets/styles/app.scss.
 * Une règle écrite seulement dans le SCSS n'a aucun effet : ce test le détecte.
 */
final class ServedStylesTest extends TestCase
{
    public function testBaseLayoutServesPublicStylesheet(): void
    {
        $base = (string) file_get_contents(__DIR__.'/../../templates/base.html.twig');
        self::assertStringContainsString("asset('css/app.css')", $base);
    }

    public function testClassesUsedByRecentPagesExistInServedStylesheet(): void
    {
        $css = (string) file_get_contents(__DIR__.'/../../public/css/app.css');
        foreach ([
            '.score-detail', '.score-detail__stale', '.mission-row__start-btn', '.mission-real-times',
            '.property-access', '.property-access__codes', '.mission-row__incident-link',
            '.incident-status-form', '.incident-filters', '.log-changes', '.log-changes__old',
            '.login-forgot', '.dash-todo', '.action-btn--text', '.logout-form',
        ] as $selector) {
            self::assertStringContainsString($selector.' ', $css, $selector.' absent de public/css/app.css');
        }
    }
}
