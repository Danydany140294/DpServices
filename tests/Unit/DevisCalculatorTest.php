<?php

namespace App\Tests\Unit;

use App\Entity\TarifPrestation;
use App\Service\Devis\DevisCalculator;
use PHPUnit\Framework\TestCase;

/** Point E25 : calcul des devis. */
final class DevisCalculatorTest extends TestCase
{
    private DevisCalculator $calc;

    protected function setUp(): void
    {
        $this->calc = new DevisCalculator();
    }

    public function testLinesAndQuantitiesAddUpInCents(): void
    {
        $r = $this->calc->calculer([[$this->tarif(35), 2], [$this->tarif(9), '3']], '0');
        self::assertNull($r->erreur);
        self::assertCount(2, $r->lignes);
        self::assertSame(7000, $r->lignes[0]['totalCentimes']);
        self::assertSame(2700, $r->lignes[1]['totalCentimes']);
        self::assertSame(9700, $r->sousTotalCentimes);
        self::assertSame(9700, $r->totalCentimes());
    }

    public function testNoFloatingPointDrift(): void
    {
        // 0,10 + 0,20 en flottants = 0,30000000000000004 ; ici 30 centimes exacts.
        $r = $this->calc->calculer([[$this->tarif(0.1), 1], [$this->tarif(0.2), 1]], '');
        self::assertSame(30, $r->sousTotalCentimes);
        // 3 × 33,33 = 99,99 exactement.
        self::assertSame(9999, $this->calc->calculer([[$this->tarif(33.33), 3]], '0')->sousTotalCentimes);
    }

    public function testRoundingToNearestCentHalfUp(): void
    {
        self::assertSame(1235, DevisCalculator::centimes(12.345));
        self::assertSame(1234, DevisCalculator::centimes(12.344));
        $r = $this->calc->calculer([[$this->tarif(19.999), 2]], '1,005');
        self::assertSame(2000, $r->lignes[0]['prixCentimes']);
        self::assertSame(101, $r->remiseCentimes);
        self::assertSame(3899, $r->totalCentimes());
    }

    public function testDiscountRules(): void
    {
        self::assertSame(1050, $this->calc->calculer([[$this->tarif(50), 1]], '10,50')->remiseCentimes);
        self::assertSame(0, $this->calc->calculer([[$this->tarif(50), 1]], '50')->totalCentimes(), 'remise égale au total : acceptée');
        self::assertNotNull($this->calc->calculer([[$this->tarif(50), 1]], '50.01')->erreur, 'au-dessus du total');
        self::assertNotNull($this->calc->calculer([[$this->tarif(50), 1]], '-5')->erreur, 'négative');
        self::assertNotNull($this->calc->calculer([[$this->tarif(50), 1]], 'abc')->erreur, 'pas un nombre');
        self::assertNotNull($this->calc->calculer([[$this->tarif(50), 1]], 'INF')->erreur, 'infini');
    }

    public function testInvalidQuantitiesAreIgnoredAndEmptyQuoteRefused(): void
    {
        foreach ([0, -3, 1000, '2.5', 'x', null] as $bad) {
            $r = $this->calc->calculer([[$this->tarif(50), $bad]], '0');
            self::assertNotNull($r->erreur, var_export($bad, true));
        }
        self::assertCount(1, $this->calc->calculer([[$this->tarif(50), 999], [null, 2]], '0')->lignes);
    }

    public function testSurDevisServiceIsRefused(): void
    {
        $t = $this->tarif(0);
        $t->setSurDevis(true);
        $r = $this->calc->calculer([[$this->tarif(50), 1], [$t, 1]], '0');
        self::assertStringContainsString('sur devis', (string) $r->erreur);
        self::assertSame([], $r->lignes);
    }

    private function tarif(float $prix): TarifPrestation
    {
        return (new TarifPrestation())->setNom('T'.$prix)->setCategorie('c')->setPrix($prix)->setUnite('forfait')->setSurDevis(false);
    }
}
