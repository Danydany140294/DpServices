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

    /**
     * Session 4, point B12 : vu pendant la répétition, le processus web (www-data)
     * pouvait modifier le code (image PHP officielle : /var/www/html en 1777, code
     * copié en www-data). Le code appartient à root ; seuls var/ et les dossiers
     * de photos sont inscriptibles. Fichiers de dev et de test hors de l'image.
     */
    public function testCodeIsReadOnlyForTheWebUser(): void
    {
        $dockerfile = (string) file_get_contents(self::ROOT.'/docker/prod/Dockerfile');
        $app = substr($dockerfile, (int) strpos($dockerfile, 'AS app'), (int) strpos($dockerfile, 'AS web') - (int) strpos($dockerfile, 'AS app'));
        self::assertDoesNotMatchRegularExpression('/COPY --chown=www-data/', $app, 'le code ne doit pas appartenir à www-data');
        self::assertMatchesRegularExpression('/chmod 755 \/var\/www\/html/', $app);
        self::assertMatchesRegularExpression('/chown -R www-data:www-data var public\/uploads/', $app);
        $ignore = (string) file_get_contents(self::ROOT.'/.dockerignore');
        foreach (['.env.dev', '.env.test', 'docker-compose.yml'] as $entry) {
            self::assertStringContainsString($entry, $ignore);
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
