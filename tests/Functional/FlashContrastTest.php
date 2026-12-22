<?php

namespace App\Tests\Functional;

use PHPUnit\Framework\TestCase;

/** Point A11 : chaque bandeau a une couleur de texte lisible sur son fond (WCAG AA, ≥ 4,5). */
final class FlashContrastTest extends TestCase
{
    private static function luminance(string $hex): float
    {
        $c = array_map(fn ($h) => hexdec($h) / 255, str_split(ltrim($hex, '#'), 2));
        $c = array_map(fn ($v) => $v <= 0.03928 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4, $c);

        return 0.2126 * $c[0] + 0.7152 * $c[1] + 0.0722 * $c[2];
    }

    public function testEveryAlertVariantHasReadableTextColor(): void
    {
        $css = file_get_contents(__DIR__.'/../../public/css/app.css');
        foreach (['success', 'danger', 'warning', 'info'] as $type) {
            self::assertMatchesRegularExpression('/\.alert--'.$type.'\s*\{[^}]*\}/', $css);
            preg_match('/\.alert--'.$type.'\s*\{([^}]*)\}/', $css, $m);
            self::assertMatchesRegularExpression('/background:\s*#[0-9a-f]{6}/i', $m[1], $type.' : fond');
            self::assertMatchesRegularExpression('/(?<!-)color:\s*#[0-9a-f]{6}/i', $m[1], $type.' : couleur du texte explicite');
            preg_match('/background:\s*(#[0-9a-f]{6})/i', $m[1], $bg);
            preg_match('/(?<!-)color:\s*(#[0-9a-f]{6})/i', $m[1], $fg);
            $l = [self::luminance($bg[1]), self::luminance($fg[1])];
            $ratio = (max($l) + 0.05) / (min($l) + 0.05);
            self::assertGreaterThanOrEqual(4.5, $ratio, $type.' : contraste '.round($ratio, 2));
        }
    }
}
