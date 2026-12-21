<?php

namespace App\Tests\Functional\Security;

use App\Service\DevisPdfService;
use App\Tests\Support\AppWebTestCase;

final class DevisPdfTest extends AppWebTestCase
{
    public function testPdfOptionsForbidRemoteAndEmbeddedCode(): void
    {
        $options = static::getContainer()->get(DevisPdfService::class)->createOptions();
        self::assertFalse($options->getIsRemoteEnabled());
        self::assertFalse($options->getIsPhpEnabled());
        self::assertFalse($options->getIsJavascriptEnabled());
        foreach ($options->getChroot() as $dir) {
            self::assertStringEndsWith('public', rtrim(strtr($dir, DIRECTORY_SEPARATOR, '/'), '/'));
        }
    }

    public function testPdfIsGeneratedWithHostileNotes(): void
    {
        $lead = $this->createLead();
        $devis = $this->createDevis($lead);
        $devis->setNotes('<img src="http://exemple.invalid/traceur.png"><script>alert(1)</script>');
        $this->em->flush();

        $pdf = static::getContainer()->get(DevisPdfService::class)->generer($devis);
        self::assertStringStartsWith('%PDF-', $pdf);
    }
}
