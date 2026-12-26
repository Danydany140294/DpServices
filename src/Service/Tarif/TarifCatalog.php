<?php

namespace App\Service\Tarif;

/**
 * Grille tarifaire de référence (mise à jour du 27/12/2026, décidée par le gérant).
 * Utilisée par app:tarifs:install (site neuf), app:tarifs:mettre-a-jour (base existante : montre les
 * changements, puis les applique seulement avec --appliquer), les fixtures et la démo.
 * Chaque tarif a un code stable : c'est lui qui relie la grille de référence aux lignes en base.
 * L'admin peut ensuite tout modifier ou désactiver depuis Paramètres → Tarifs ; un devis déjà fait
 * ne change jamais (prix, libellé et unité sont recopiés dans chaque ligne de devis).
 */
final class TarifCatalog
{
    /** Libellés des catégories, dans l'ordre d'affichage du formulaire de devis. */
    public const CATEGORIES = [
        'menage_standard' => 'Ménage seul',
        'menage_linge' => 'Ménage + linge',
        'specifique' => 'Niveaux de prestation',
        'intervention' => 'Interventions et déplacements',
        'achats' => 'Achats et commandes',
        'artisans' => 'Techniciens, artisans et équipements',
        'urgence' => 'Urgences',
        'conciergerie' => 'Options conciergerie',
        'frais' => 'Frais et organisation',
        // Ancienne catégorie (formule unique à 40 €), gardée pour afficher les anciens tarifs désactivés.
        'formule_rotation' => 'Ancienne formule ménage + linge',
        'option' => 'Options recommandées',
    ];

    /**
     * @var list<array{code: string, nom: string, categorie: string, prix: int, unite: string, surface_min: ?int, surface_max: ?int, sur_devis: bool, description?: ?string}>
     */
    public const ITEMS = [
        ['code' => 'menage_seul_45', 'nom' => 'Ménage seul — jusqu’à 45 m²', 'categorie' => 'menage_standard', 'prix' => 35, 'unite' => 'par prestation', 'surface_min' => 0, 'surface_max' => 45, 'sur_devis' => false],
        ['code' => 'menage_seul_65', 'nom' => 'Ménage seul — 45 à 65 m²', 'categorie' => 'menage_standard', 'prix' => 45, 'unite' => 'par prestation', 'surface_min' => 45, 'surface_max' => 65, 'sur_devis' => false],
        ['code' => 'menage_seul_90', 'nom' => 'Ménage seul — 65 à 90 m²', 'categorie' => 'menage_standard', 'prix' => 55, 'unite' => 'par prestation', 'surface_min' => 65, 'surface_max' => 90, 'sur_devis' => false],
        ['code' => 'menage_seul_90plus', 'nom' => 'Ménage seul — plus de 90 m²', 'categorie' => 'menage_standard', 'prix' => 0, 'unite' => 'sur devis', 'surface_min' => 90, 'surface_max' => null, 'sur_devis' => true],
        ['code' => 'menage_linge_45', 'nom' => 'Ménage + linge — jusqu’à 45 m²', 'categorie' => 'menage_linge', 'prix' => 40, 'unite' => 'par prestation', 'surface_min' => 0, 'surface_max' => 45, 'sur_devis' => false, 'description' => 'Lavage, séchage, pliage, préparation, lits et serviettes inclus'],
        ['code' => 'menage_linge_65', 'nom' => 'Ménage + linge — 45 à 65 m²', 'categorie' => 'menage_linge', 'prix' => 55, 'unite' => 'par prestation', 'surface_min' => 45, 'surface_max' => 65, 'sur_devis' => false, 'description' => 'Lavage, séchage, pliage, préparation, lits et serviettes inclus'],
        ['code' => 'menage_linge_90', 'nom' => 'Ménage + linge — 65 à 90 m²', 'categorie' => 'menage_linge', 'prix' => 65, 'unite' => 'par prestation', 'surface_min' => 65, 'surface_max' => 90, 'sur_devis' => false, 'description' => 'Lavage, séchage, pliage, préparation, lits et serviettes inclus'],
        ['code' => 'menage_linge_90plus', 'nom' => 'Ménage + linge — plus de 90 m²', 'categorie' => 'menage_linge', 'prix' => 0, 'unite' => 'sur devis', 'surface_min' => 90, 'surface_max' => null, 'sur_devis' => true],
        ['code' => 'renforce', 'nom' => 'Ménage renforcé', 'categorie' => 'specifique', 'prix' => 45, 'unite' => 'à partir de', 'surface_min' => null, 'surface_max' => null, 'sur_devis' => false],
        ['code' => 'tres_sale', 'nom' => 'Logement très sale', 'categorie' => 'specifique', 'prix' => 60, 'unite' => 'à partir de', 'surface_min' => null, 'surface_max' => null, 'sur_devis' => false],
        ['code' => 'approfondi', 'nom' => 'Ménage approfondi', 'categorie' => 'specifique', 'prix' => 0, 'unite' => 'sur devis', 'surface_min' => null, 'surface_max' => null, 'sur_devis' => true, 'description' => 'Nettoyage en profondeur, vitres, détartrage, plinthes, placards'],
        ['code' => 'textile', 'nom' => 'Nettoyage textile', 'categorie' => 'specifique', 'prix' => 60, 'unite' => 'à partir de', 'surface_min' => null, 'surface_max' => null, 'sur_devis' => false, 'description' => 'Canapé, matelas, tapis — shampouineuse, détachage'],
        ['code' => 'remise_etat', 'nom' => 'Remise en état importante', 'categorie' => 'specifique', 'prix' => 0, 'unite' => 'sur devis', 'surface_min' => null, 'surface_max' => null, 'sur_devis' => true],
        ['code' => 'deplacement_exceptionnel', 'nom' => 'Déplacement exceptionnel dans le secteur habituel', 'categorie' => 'intervention', 'prix' => 20, 'unite' => 'par déplacement', 'surface_min' => null, 'surface_max' => null, 'sur_devis' => false, 'description' => 'Distinct des passages prévus au forfait'],
        ['code' => 'intervention_30', 'nom' => 'Intervention ponctuelle — jusqu’à 30 min', 'categorie' => 'intervention', 'prix' => 25, 'unite' => 'par intervention', 'surface_min' => null, 'surface_max' => null, 'sur_devis' => false],
        ['code' => 'intervention_60', 'nom' => 'Intervention ponctuelle — de 31 à 60 min', 'categorie' => 'intervention', 'prix' => 40, 'unite' => 'par intervention', 'surface_min' => null, 'surface_max' => null, 'sur_devis' => false],
        ['code' => 'intervention_tranche', 'nom' => 'Intervention ponctuelle — au-delà d’une heure', 'categorie' => 'intervention', 'prix' => 15, 'unite' => 'par tranche de 30 min', 'surface_min' => null, 'surface_max' => null, 'sur_devis' => false],
        ['code' => 'deplacement_hors_secteur', 'nom' => 'Déplacement hors secteur habituel', 'categorie' => 'intervention', 'prix' => 0, 'unite' => 'sur devis', 'surface_min' => null, 'surface_max' => null, 'sur_devis' => true],
        ['code' => 'achat_simple', 'nom' => 'Gestion d’un achat ou d’une liste de courses', 'categorie' => 'achats', 'prix' => 15, 'unite' => 'par demande', 'surface_min' => null, 'surface_max' => null, 'sur_devis' => false],
        ['code' => 'achat_volumineux', 'nom' => 'Achat volumineux ou plusieurs magasins', 'categorie' => 'achats', 'prix' => 25, 'unite' => 'par demande', 'surface_min' => null, 'surface_max' => null, 'sur_devis' => false, 'description' => 'Sur devis si c’est long ou complexe'],
        ['code' => 'reception_commande', 'nom' => 'Réception et contrôle d’une commande', 'categorie' => 'achats', 'prix' => 15, 'unite' => 'par commande', 'surface_min' => null, 'surface_max' => null, 'sur_devis' => false, 'description' => 'Jusqu’à 30 min sur place'],
        ['code' => 'recuperation_commande', 'nom' => 'Récupération d’une commande en magasin', 'categorie' => 'achats', 'prix' => 15, 'unite' => 'par commande', 'surface_min' => null, 'surface_max' => null, 'sur_devis' => false, 'description' => 'Hors déplacement exceptionnel'],
        ['code' => 'rdv_artisan', 'nom' => 'Prise de rendez-vous avec un technicien ou artisan', 'categorie' => 'artisans', 'prix' => 10, 'unite' => 'par rendez-vous', 'surface_min' => null, 'surface_max' => null, 'sur_devis' => false],
        ['code' => 'accueil_artisan', 'nom' => 'Accueil d’un technicien ou artisan', 'categorie' => 'artisans', 'prix' => 30, 'unite' => 'par heure', 'surface_min' => null, 'surface_max' => null, 'sur_devis' => false],
        ['code' => 'remplacement_equipement', 'nom' => 'Gestion d’un remplacement d’équipement', 'categorie' => 'artisans', 'prix' => 40, 'unite' => 'par équipement', 'surface_min' => null, 'surface_max' => null, 'sur_devis' => false, 'description' => 'Hors achat, livraison, installation et manutention'],
        ['code' => 'montage', 'nom' => 'Montage de petit mobilier ou intervention technique simple', 'categorie' => 'artisans', 'prix' => 30, 'unite' => 'à partir de', 'surface_min' => null, 'surface_max' => null, 'sur_devis' => false, 'description' => 'Prix confirmé avant l’intervention'],
        ['code' => 'probleme_sur_place', 'nom' => 'Problème nécessitant une intervention sur place', 'categorie' => 'artisans', 'prix' => 30, 'unite' => 'par heure', 'surface_min' => null, 'surface_max' => null, 'sur_devis' => false, 'description' => 'Au-delà d’une heure : par tranche de 30 min'],
        ['code' => 'urgence_hors_horaires', 'nom' => 'Intervention urgente hors horaires habituels', 'categorie' => 'urgence', 'prix' => 40, 'unite' => 'à partir de', 'surface_min' => null, 'surface_max' => null, 'sur_devis' => false, 'description' => 'Selon disponibilité et accord du propriétaire'],
        ['code' => 'urgence_dimanche', 'nom' => 'Intervention urgente dimanche ou jour férié', 'categorie' => 'urgence', 'prix' => 50, 'unite' => 'à partir de', 'surface_min' => null, 'surface_max' => null, 'sur_devis' => false, 'description' => 'Selon disponibilité et accord du propriétaire'],
        ['code' => 'checkin', 'nom' => 'Check-in / Check-out', 'categorie' => 'conciergerie', 'prix' => 25, 'unite' => 'par passage', 'surface_min' => null, 'surface_max' => null, 'sur_devis' => false],
        ['code' => 'consommables', 'nom' => 'Gestion consommables', 'categorie' => 'conciergerie', 'prix' => 7, 'unite' => 'par mois', 'surface_min' => null, 'surface_max' => null, 'sur_devis' => false, 'description' => 'Jusqu’à 25 rotations'],
        ['code' => 'attente', 'nom' => 'Temps d’attente', 'categorie' => 'frais', 'prix' => 15, 'unite' => 'par 30 min', 'surface_min' => null, 'surface_max' => null, 'sur_devis' => false],
    ];

    /**
     * Anciens noms (grille précédente) → code du tarif qui les reprend. null = tarif remplacé, à désactiver.
     *
     * @var array<string, ?string>
     */
    public const ANCIENS = [
        'Ménage Standard ≤45m²' => 'menage_seul_45',
        'Ménage Standard 45-65m²' => 'menage_seul_65',
        'Ménage Standard 65-90m²' => 'menage_seul_90',
        'Ménage Standard 90m²+' => 'menage_seul_90plus',
        'Ménage renforcé' => 'renforce',
        'Logement très sale' => 'tres_sale',
        'Ménage approfondi' => 'approfondi',
        'Nettoyage textile' => 'textile',
        'Remise en état importante' => 'remise_etat',
        'Check-in / Check-out' => 'checkin',
        'Gestion consommables' => 'consommables',
        'Temps d\'attente' => 'attente',
        // Remplacés par les nouvelles lignes (gardés en base, désactivés : les anciens devis restent intacts).
        'Formule Rotation — Ménage + Linge' => null,
        'Intervention sur site (≤30 min)' => null,
        'Temps supplémentaire' => null,
        'Intervention urgente' => null,
        'Réception / livraison (≤30 min)' => null,
        'Achats / matériel' => null,
    ];

    /**
     * Prestations à planifier (CleaningService) : durée en minutes, ou null = durée fixée par l'admin en planifiant.
     *
     * @var list<array{nom: string, duree: ?int}>
     */
    public const PRESTATIONS = [
        ['nom' => 'Ménage seul — jusqu’à 45 m²', 'duree' => 45],
        ['nom' => 'Ménage seul — 45 à 65 m²', 'duree' => 90],
        ['nom' => 'Ménage seul — 65 à 90 m²', 'duree' => 150],
        ['nom' => 'Ménage seul — plus de 90 m²', 'duree' => null],
        ['nom' => 'Ménage + linge — jusqu’à 45 m²', 'duree' => 45],
        ['nom' => 'Ménage + linge — 45 à 65 m²', 'duree' => 90],
        ['nom' => 'Ménage + linge — 65 à 90 m²', 'duree' => 150],
        ['nom' => 'Ménage + linge — plus de 90 m²', 'duree' => null],
        ['nom' => 'Ménage approfondi', 'duree' => null],
    ];

    /** @return list<\App\Entity\TarifPrestation> */
    public static function entities(): array
    {
        $out = [];
        foreach (self::ITEMS as $t) {
            $out[] = self::remplir(new \App\Entity\TarifPrestation(), $t);
        }

        return $out;
    }

    /** @param array{code: string, nom: string, categorie: string, prix: int, unite: string, surface_min: ?int, surface_max: ?int, sur_devis: bool, description?: ?string} $t */
    public static function remplir(\App\Entity\TarifPrestation $e, array $t): \App\Entity\TarifPrestation
    {
        return $e->setCode($t['code'])->setNom($t['nom'])->setCategorie($t['categorie'])->setPrix($t['prix'])->setUnite($t['unite'])
            ->setSurfaceMin($t['surface_min'])->setSurfaceMax($t['surface_max'])
            ->setSurDevis($t['sur_devis'])->setDescription($t['description'] ?? null)->setActif(true);
    }
}
