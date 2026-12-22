<?php

namespace App\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Point D23 : réglages vérifiés en lançant les images de production en local.
 * Ce test garde les corrections (le lancement lui-même se refait à la main, voir DEPLOY.md).
 */
final class ProductionImageConfigTest extends TestCase
{
    private const ROOT = __DIR__.'/../..';

    public function testImageShipsTimezoneDataSoCronRunsOnParisTime(): void
    {
        $dockerfile = (string) file_get_contents(self::ROOT.'/docker/prod/Dockerfile');
        self::assertMatchesRegularExpression('/apk add --no-cache [^\n]*\btzdata\b/', $dockerfile);
        self::assertStringContainsString('TZ: Europe/Paris', (string) file_get_contents(self::ROOT.'/compose.prod.yaml'));
    }

    public function testEveryCronLineLoadsEnvironment(): void
    {
        foreach (['crontab', 'crontab.demo'] as $file) {
            foreach (file(self::ROOT.'/docker/prod/'.$file, FILE_IGNORE_NEW_LINES) as $line) {
                if ('' === trim($line) || str_starts_with(ltrim($line), '#')) {
                    continue;
                }
                self::assertStringContainsString('. /run/cron.env && php /var/www/html/bin/console', $line, $file);
            }
        }
    }

    public function testSecretsNeverCopiedIntoImage(): void
    {
        $ignore = (string) file_get_contents(self::ROOT.'/.dockerignore');
        foreach (['.env.local', '.env.*.local', '.env.prod*', 'var/', 'public/uploads/'] as $entry) {
            self::assertStringContainsString($entry, $ignore);
        }
    }
}
