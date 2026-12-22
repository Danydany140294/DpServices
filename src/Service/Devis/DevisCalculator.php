<?php

namespace App\Service\Devis;

use App\Entity\TarifPrestation;

/**
 * Point E25 : calcul d'un devis, en centimes entiers (jamais d'addition de flottants).
 *
 * - Prix unitaire : celui du tarif AU MOMENT du calcul ; il est ensuite recopié dans
 *   la ligne (DevisLigne::prixUnitaire), donc un changement de tarif ne modifie
 *   jamais un devis déjà créé.
 * - Quantité : entier de 1 à MAX_QUANTITE.
 * - Prestation « sur devis » : pas de prix connu, refusée (à chiffrer à part).
 * - Remise : montant en euros, arrondi au centime, entre 0 et le sous-total.
 * - Arrondi : chaque prix est ramené au centime le plus proche (0,5 → au-dessus).
 */
final class DevisCalculator
{
    public const MAX_QUANTITE = 999;

    /**
     * @param list<array{0: ?TarifPrestation, 1: mixed}> $lignes paires (tarif, quantité brute)
     */
    public function calculer(array $lignes, mixed $remise): DevisCalcul
    {
        $retenues = [];
        $sousTotal = 0;
        foreach ($lignes as [$tarif, $quantiteBrute]) {
            $quantite = filter_var($quantiteBrute, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => self::MAX_QUANTITE]]);
            if (null === $tarif || false === $quantite) {
                continue;
            }
            if ($tarif->isSurDevis()) {
                return DevisCalcul::erreur(sprintf('« %s » est une prestation sur devis : elle n\'a pas de prix et ne peut pas être ajoutée telle quelle.', $tarif->getNom()));
            }
            $prixCentimes = self::centimes((float) $tarif->getPrix());
            if ($prixCentimes < 0) {
                return DevisCalcul::erreur(sprintf('Le tarif « %s » a un prix négatif.', $tarif->getNom()));
            }
            $retenues[] = ['tarif' => $tarif, 'quantite' => $quantite, 'prixCentimes' => $prixCentimes, 'totalCentimes' => $prixCentimes * $quantite];
            $sousTotal += $prixCentimes * $quantite;
        }
        if ([] === $retenues) {
            return DevisCalcul::erreur('Ajoutez au moins une prestation avec une quantité valide (1 à '.self::MAX_QUANTITE.').');
        }

        $texte = trim(str_replace(',', '.', (string) ($remise ?? '')));
        if ('' === $texte) {
            $texte = '0';
        }
        if (!is_numeric($texte)) {
            return DevisCalcul::erreur('La remise doit être un montant en euros.');
        }
        $remiseCentimes = self::centimes((float) $texte);
        if ($remiseCentimes < 0) {
            return DevisCalcul::erreur('La remise doit être un montant positif.');
        }
        if ($remiseCentimes > $sousTotal) {
            return DevisCalcul::erreur('La remise ne peut pas dépasser le total du devis.');
        }

        return new DevisCalcul($retenues, $sousTotal, $remiseCentimes, null);
    }

    public static function centimes(float $euros): int
    {
        // round(…, 2) d'abord : 1,005 € vaut 100,4999… centimes en binaire, on veut 101.
        return (int) round(round($euros, 2, PHP_ROUND_HALF_UP) * 100);
    }
}
