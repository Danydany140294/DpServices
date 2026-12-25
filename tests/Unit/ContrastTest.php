<?php

namespace App\Tests\Unit;

use App\Service\Color\ReadableTextColor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Session 3, point 15 : contraste d'au moins 4,5:1 sur les fonds verts du site
 * (#14474A, #1A5052, #2C6B66), mesuré à partir de la feuille servie (assets/styles).
 */
final class ContrastTest extends TestCase
{
    private const GREENS = ['#14474A', '#1A5052', '#2C6B66'];

    /** @return iterable<string, array{string}> */
    public static function rules(): iterable
    {
        foreach (['.action-btn--edit', '.action-btn--enable', '.action-btn--disable', '.action-btn--delete'] as $sel) {
            yield $sel => [$sel];
        }
    }

    #[DataProvider('rules')]
    public function testButtonsAndPillsReadableOnGreen(string $selector): void
    {
        [$bg, $fg] = $this->rule($selector);
        foreach (self::GREENS as $green) {
            $under = $this->blend($bg, self::rgb($green));
            $ratio = ReadableTextColor::ratio(self::lum($this->blend($fg, $under)), self::lum($under));
            self::assertGreaterThanOrEqual(4.5, $ratio, sprintf('%s sur %s : %.2f', $selector, $green, $ratio));
        }
    }

    /**
     * Lot 2 (retouches) : le compteur d'utilisateurs et la pastille « Confirmée » du tableau de bord
     * suivent désormais les jetons du thème clair (or / encre, bleu « confirmée ») : contraste mesuré
     * sur les valeurs de socle/jetons.css.
     */
    public function testLot2CountersAndPillsReadable(): void
    {
        $css = $this->css();
        self::assertMatchesRegularExpression('/\.users-count[^{]*\{ background: var\(--or\); color: var\(--or-encre\); \}/', $css);
        self::assertMatchesRegularExpression('/\.dash-pill\.gold \{ background: var\(--st-confirmee-f\); color: var\(--st-confirmee-t\);/', $css);
        $jetons = (string) file_get_contents(__DIR__.'/../../assets/styles/socle/jetons.css');
        $val = static function (string $nom) use ($jetons): string {
            preg_match('/'.preg_quote($nom, '/').':\s*(#[0-9A-Fa-f]{6})/', $jetons, $m);
            self::assertNotEmpty($m, $nom);

            return $m[1];
        };
        foreach ([['--or-encre', '--or'], ['--st-confirmee-t', '--st-confirmee-f']] as [$t, $f]) {
            $ratio = ReadableTextColor::ratio(self::lum(self::rgb($val($t))), self::lum(self::rgb($val($f))));
            self::assertGreaterThanOrEqual(4.5, $ratio, $t.' sur '.$f);
        }
    }

    public function testSmallGreyAndLinkTextsReadableOnGreen(): void
    {
        $css = $this->css();
        $vars = ['--text' => '#FFE08A', '--text-dim' => '#D5E2DC'];
        foreach (['.text-secondary', '.dash-link'] as $sel) {
            self::assertMatchesRegularExpression('/^'.preg_quote($sel, '/').' \{[^}]*color: var\((--text(?:-dim)?)\)/m', $css, $sel.' utilise une couleur claire du thème');
            preg_match('/^'.preg_quote($sel, '/').' \{[^}]*color: var\((--text(?:-dim)?)\)/m', $css, $m);
            foreach (self::GREENS as $green) {
                self::assertGreaterThanOrEqual(4.5, ReadableTextColor::ratio(self::lum(self::rgb($vars[$m[1]])), self::lum(self::rgb($green))), $sel.' sur '.$green);
            }
        }
    }

    public function testStatusBadgesReadable(): void
    {
        preg_match_all('/^\.status-badge--\w+\s*\{ background: (#[0-9a-f]{6}); color: (#[0-9a-f]{6}); \}/mi', $this->css(), $all, PREG_SET_ORDER);
        self::assertGreaterThanOrEqual(10, count($all));
        foreach ($all as [$line, $bg, $fg]) {
            self::assertGreaterThanOrEqual(4.5, ReadableTextColor::ratio(self::lum(self::rgb($fg)), self::lum(self::rgb($bg))), $line);
        }
    }

    public function testPropertyColourGetsReadableText(): void
    {
        foreach (['#8e24aa', '#f6bf26', '#33b679', '#ffffff', '#000000', '#e67c73', 'fff'] as $c) {
            $text = ReadableTextColor::on($c);
            self::assertGreaterThanOrEqual(4.5, ReadableTextColor::ratio(self::lum(self::rgb($text)), self::lum(self::rgb($c))), $c);
        }
        self::assertSame(ReadableTextColor::DARK, ReadableTextColor::on('#f6bf26'));
        self::assertSame(ReadableTextColor::LIGHT, ReadableTextColor::on('#8e24aa'));
        self::assertSame(ReadableTextColor::LIGHT, ReadableTextColor::on('pas une couleur'));
    }

    /** @return array{0: array{float,float,float,float}, 1: array{float,float,float,float}} */
    private function rule(string $selector): array
    {
        $re = '/^'.preg_quote($selector, '/').'\s*\{\s*background: rgba\(([^)]+)\); color: (var\(--text\)|#[0-9a-f]{6});/mi';
        self::assertMatchesRegularExpression($re, $this->css(), $selector);
        preg_match($re, $this->css(), $m);
        $p = array_map('floatval', array_map('trim', explode(',', $m[1])));
        $fg = 'var(--text)' === $m[2] ? self::rgb('#FFE08A') : self::rgb($m[2]);

        return [[$p[0], $p[1], $p[2], $p[3]], $fg];
    }

    private function css(): string
    {
        return str_replace("\r\n", "\n", \App\Tests\Support\ServedCss::read());
    }

    /** @return array{float,float,float,float} */
    private static function rgb(string $hex): array
    {
        $hex = ltrim($hex, '#');
        if (3 === strlen($hex)) {
            $hex = $hex[0].$hex[0].$hex[1].$hex[1].$hex[2].$hex[2];
        }

        return [(float) hexdec(substr($hex, 0, 2)), (float) hexdec(substr($hex, 2, 2)), (float) hexdec(substr($hex, 4, 2)), 1.0];
    }

    /** @param array{float,float,float,float} $top @param array{float,float,float,float} $under @return array{float,float,float,float} */
    private function blend(array $top, array $under): array
    {
        $a = $top[3];

        return [$top[0] * $a + $under[0] * (1 - $a), $top[1] * $a + $under[1] * (1 - $a), $top[2] * $a + $under[2] * (1 - $a), 1.0];
    }

    /** @param array{float,float,float,float} $c */
    private static function lum(array $c): float
    {
        return ReadableTextColor::luminance($c[0], $c[1], $c[2]);
    }
}
