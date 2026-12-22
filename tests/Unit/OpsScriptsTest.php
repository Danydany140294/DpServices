<?php

namespace App\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Point E31 : garde-fous de bin/ops/check-restore.sh (le script lui-même a été
 * essayé sur une vraie sauvegarde, voir DEPLOY.md section 6 bis).
 */
final class OpsScriptsTest extends TestCase
{
    public function testRestoreCheckNeverTouchesMainDatabaseAndAlwaysCleansUp(): void
    {
        $script = (string) file_get_contents(__DIR__.'/../../bin/ops/check-restore.sh');
        self::assertStringContainsString('set -eu', $script);
        self::assertStringContainsString('la base de vérification ne peut pas être la base principale', $script);
        self::assertStringContainsString('trap cleanup EXIT INT TERM', $script);
        self::assertMatchesRegularExpression('/\[ "\$CREATED" = "1" \] \|\| return 0/', $script, 'ne supprime que la base qu\'il a créée');
        self::assertLessThan(strpos($script, 'CREATED=1'), strpos($script, 'createdb'), 'CREATED seulement après la création');
        self::assertStringContainsString('doctrine:migrations:migrate', $script);
        self::assertStringContainsString('doctrine:schema:validate', $script);
        self::assertStringContainsString('--exit-on-error', $script);
    }
}
