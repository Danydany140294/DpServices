<?php

namespace App\Service\Devis;

use App\Entity\TarifPrestation;

/** Résultat de DevisCalculator (montants en centimes). */
final class DevisCalcul
{
    /**
     * @param list<array{tarif: TarifPrestation, quantite: int, prixCentimes: int, totalCentimes: int}> $lignes
     */
    public function __construct(
        public readonly array $lignes,
        public readonly int $sousTotalCentimes,
        public readonly int $remiseCentimes,
        public readonly ?string $erreur,
    ) {
    }

    public static function erreur(string $message): self
    {
        return new self([], 0, 0, $message);
    }

    public function totalCentimes(): int
    {
        return $this->sousTotalCentimes - $this->remiseCentimes;
    }

    public static function euros(int $centimes): float
    {
        return $centimes / 100;
    }
}
