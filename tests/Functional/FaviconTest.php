<?php

namespace App\Tests\Functional;

use App\Tests\Support\AppWebTestCase;

/** Point A14 : /favicon.ico existe (fichier statique) et les pages le déclarent. */
final class FaviconTest extends AppWebTestCase
{
    public function testFaviconFileIsAValidIcon(): void
    {
        $file = __DIR__.'/../../public/favicon.ico';
        self::assertFileExists($file);
        self::assertSame("\x00\x00\x01\x00", substr((string) file_get_contents($file), 0, 4), 'En-tête ICO');
    }

    public function testPagesDeclareIcon(): void
    {
        $this->client->request('GET', '/login');
        self::assertSelectorExists('link[rel="icon"][href="/favicon.ico"]');
    }
}
