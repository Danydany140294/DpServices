<?php

namespace App\Tests\Functional;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Twig\Environment;

final class ErrorPageTest extends KernelTestCase
{
    public function testGenericErrorPageIsCustomisedAndLeaksNothing(): void
    {
        self::bootKernel();
        $html = static::getContainer()->get(Environment::class)
            ->render('@Twig/Exception/error.html.twig', ['status_code' => 500, 'status_text' => 'Internal Server Error', 'exception' => new \RuntimeException('secret-interne')]);
        self::assertStringContainsString('Une erreur est survenue', $html);
        self::assertStringContainsString('500', $html);
        self::assertStringNotContainsString('secret-interne', $html);
    }
}
