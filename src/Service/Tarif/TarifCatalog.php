<?php

namespace App\Service\Tarif;

/**
 * Session 4, point B8 : grille tarifaire de référence (reprise de la version en
 * ligne). Utilisée par la commande app:tarifs:install (vrai site, ne remplace
 * jamais une grille existante), les fixtures et la démo.
 */
final class TarifCatalog
{
    /** Libellés des catégories, dans l'ordre d'affichage du formulaire de devis. */
    public const CATEGORIES = [
        'menage_standard' => 'Ménage Standard',
        'formule_rotation' => 'Formule Rotation — Ménage + Linge',
        'option' => 'Options Recommandées',
        'specifique' => 'Niveaux de prestation',
        'intervention' => 'Interventions & services',
        'conciergerie' => 'Options Conciergerie',
        'frais' => 'Frais & organisation',
    ];

    /** @var list<array{nom: string, categorie: string, prix: int, unite: string, surface_min: ?int, surface_max: ?int, sur_devis: bool, description?: string}> */
    public const ITEMS = [
        ['nom' => 'Ménage Standard ≤45m²', 'categorie' => 'menage_standard', 'prix' => 35, 'unite' => 'par prestation', 'surface_min' => 0, 'surface_max' => 45, 'sur_devis' => false],
        ['nom' => 'Ménage Standard 45-65m²', 'categorie' => 'menage_standard', 'prix' => 45, 'unite' => 'par prestation', 'surface_min' => 45, 'surface_max' => 65, 'sur_devis' => false],
        ['nom' => 'Ménage Standard 65-90m²', 'categorie' => 'menage_standard', 'prix' => 55, 'unite' => 'par prestation', 'surface_min' => 65, 'surface_max' => 90, 'sur_devis' => false],
        ['nom' => 'Ménage Standard 90m²+', 'categorie' => 'menage_standard', 'prix' => 0, 'unite' => 'par prestation', 'surface_min' => 90, 'surface_max' => null, 'sur_devis' => true],
        ['nom' => 'Formule Rotation — Ménage + Linge', 'categorie' => 'formule_rotation', 'prix' => 40, 'unite' => 'par rotation', 'surface_min' => null, 'surface_max' => null, 'sur_devis' => false,
            'description' => 'Lavage, séchage, pliage, préparation, lits et serviettes inclus'],
        ['nom' => 'Ménage renforcé', 'categorie' => 'specifique', 'prix' => 45, 'unite' => 'à partir de', 'surface_min' => null, 'surface_max' => null, 'sur_devis' => false],
        ['nom' => 'Logement très sale', 'categorie' => 'specifique', 'prix' => 60, 'unite' => 'à partir de', 'surface_min' => null, 'surface_max' => null, 'sur_devis' => false],
        ['nom' => 'Ménage approfondi', 'categorie' => 'specifique', 'prix' => 80, 'unite' => 'à partir de', 'surface_min' => null, 'surface_max' => null, 'sur_devis' => false,
            'description' => 'Nettoyage en profondeur, vitres, détartrage, plinthes, placards'],
        ['nom' => 'Nettoyage textile', 'categorie' => 'specifique', 'prix' => 60, 'unite' => 'à partir de', 'surface_min' => null, 'surface_max' => null, 'sur_devis' => false,
            'description' => 'Canapé, matelas, tapis — shampouineuse, détachage'],
        ['nom' => 'Remise en état importante', 'categorie' => 'specifique', 'prix' => 0, 'unite' => 'sur devis', 'surface_min' => null, 'surface_max' => null, 'sur_devis' => true],
        ['nom' => 'Intervention sur site (≤30 min)', 'categorie' => 'intervention', 'prix' => 30, 'unite' => 'minimum', 'surface_min' => null, 'surface_max' => null, 'sur_devis' => false],
        ['nom' => 'Temps supplémentaire', 'categorie' => 'intervention', 'prix' => 40, 'unite' => 'par heure', 'surface_min' => null, 'surface_max' => null, 'sur_devis' => false],
        ['nom' => 'Intervention urgente', 'categorie' => 'intervention', 'prix' => 40, 'unite' => 'minimum', 'surface_min' => null, 'surface_max' => null, 'sur_devis' => false],
        ['nom' => 'Check-in / Check-out', 'categorie' => 'conciergerie', 'prix' => 25, 'unite' => 'par passage', 'surface_min' => null, 'surface_max' => null, 'sur_devis' => false],
        ['nom' => 'Réception / livraison (≤30 min)', 'categorie' => 'intervention', 'prix' => 25, 'unite' => 'par prestation', 'surface_min' => null, 'surface_max' => null, 'sur_devis' => false],
        ['nom' => 'Temps d\'attente', 'categorie' => 'frais', 'prix' => 15, 'unite' => 'par 30 min', 'surface_min' => null, 'surface_max' => null, 'sur_devis' => false],
        ['nom' => 'Gestion consommables', 'categorie' => 'conciergerie', 'prix' => 7, 'unite' => 'par mois', 'surface_min' => null, 'surface_max' => null, 'sur_devis' => false,
            'description' => 'Jusqu\'à 25 rotations'],
        ['nom' => 'Achats / matériel', 'categorie' => 'frais', 'prix' => 0, 'unite' => 'sur justificatif', 'surface_min' => null, 'surface_max' => null, 'sur_devis' => true,
            'description' => 'Remboursés sur justificatif'],
    ];

    /** @return list<\App\Entity\TarifPrestation> */
    public static function entities(): array
    {
        $out = [];
        foreach (self::ITEMS as $t) {
            $out[] = (new \App\Entity\TarifPrestation())
                ->setNom($t['nom'])->setCategorie($t['categorie'])->setPrix($t['prix'])->setUnite($t['unite'])
                ->setSurfaceMin($t['surface_min'])->setSurfaceMax($t['surface_max'])
                ->setSurDevis($t['sur_devis'])->setDescription($t['description'] ?? null);
        }

        return $out;
    }
}
