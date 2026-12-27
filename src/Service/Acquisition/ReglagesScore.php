<?php

namespace App\Service\Acquisition;

use App\Service\ScoringService;

/**
 * SUITE B3 : réglages du score, enregistrés dans Paramètres (CompanySettings::scoreReglages).
 *  - villes de la zone : aucune ville écrite dans le code (la migration a recopié les 5 villes d'avant,
 *    pour que les scores ne changent pas d'eux-mêmes) ;
 *  - points de chaque critère, modifiables (bornés de 0 à 100).
 * Les points par défaut sont ceux d'avant, inchangés.
 */
final class ReglagesScore
{
    public const DEFAUT = [
        'categories' => ['Airbnb' => 50, 'locative' => 30, 'immobilière' => 20, 'saisonnière' => 20, 'Hôtellerie' => 20, 'professionnel' => 15, 'particulier' => 10],
        'note_min' => 4.5, 'points_note' => 10,
        'avis_palier_1' => 50, 'points_avis_1' => 10, 'avis_palier_2' => 100, 'points_avis_2' => 20,
        'points_site' => 10,
        'villes' => [], 'points_ville' => 10,
    ];

    /** @param array<string, mixed> $valeurs */
    private function __construct(public readonly array $valeurs)
    {
    }

    /** @param array<string, mixed>|null $enregistre */
    public static function depuis(?array $enregistre): self
    {
        $v = array_replace(self::DEFAUT, array_intersect_key($enregistre ?? [], self::DEFAUT));
        $points = static fn ($p): int => max(0, min(100, (int) $p));
        $categories = [];
        foreach ((array) $v['categories'] as $mot => $p) {
            if ('' !== trim((string) $mot)) {
                $categories[trim((string) $mot)] = $points($p);
            }
        }
        $villes = [];
        foreach ((array) $v['villes'] as $ville) {
            $n = ScoringService::normalizeCity((string) $ville);
            if ('' !== $n) {
                $villes[$n] = trim((string) $ville);
            }
        }

        return new self([
            'categories' => $categories,
            'note_min' => max(0.0, min(5.0, (float) $v['note_min'])), 'points_note' => $points($v['points_note']),
            'avis_palier_1' => max(0, (int) $v['avis_palier_1']), 'points_avis_1' => $points($v['points_avis_1']),
            'avis_palier_2' => max(0, (int) $v['avis_palier_2']), 'points_avis_2' => $points($v['points_avis_2']),
            'points_site' => $points($v['points_site']),
            'villes' => array_values($villes), 'points_ville' => $points($v['points_ville']),
        ]);
    }

    /** @return array<string, mixed> */
    public function versTableau(): array
    {
        return $this->valeurs;
    }

    /** @return list<string> villes écrites sans accents ni majuscules */
    public function villesNormalisees(): array
    {
        return array_map(ScoringService::normalizeCity(...), $this->valeurs['villes']);
    }
}
