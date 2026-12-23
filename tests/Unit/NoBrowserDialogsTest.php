<?php

namespace App\Tests\Unit;

use PHPUnit\Framework\TestCase;

/** Session 3, points 13, 24 et 35 : plus aucune fenêtre confirm() / prompt() / alert() du navigateur dans les gabarits. */
final class NoBrowserDialogsTest extends TestCase
{
    public function testTemplatesUseSiteDialog(): void
    {
        $offenders = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(__DIR__.'/../../templates', \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            if (!str_ends_with($file->getFilename(), '.twig')) {
                continue;
            }
            foreach (file($file->getPathname()) ?: [] as $n => $line) {
                if (preg_match('/(?<![.\w])(confirm|prompt|alert)\s*\(/', $line)) {
                    $offenders[] = basename($file->getPathname()).':'.($n + 1).' '.trim($line);
                }
            }
        }
        self::assertSame([], $offenders);
    }
}
