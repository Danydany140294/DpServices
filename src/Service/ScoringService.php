<?php

namespace App\Service;

use App\Entity\Lead;

use function Symfony\Component\String\u;

/**
 * Score d'un prospect, sur 100 (critères documentés dans docs/SCORE_PROSPECTS.md).
 *
 * Point E29 : les points n'ont PAS été changés. Seules corrections :
 *  - la ville est comparée sans accents, sans majuscules et sans espaces autour
 *    (« Nîmes », « Nimes », « NÎMES » et « nimes » donnent le même score ;
 *    avant, il fallait l'accent : « Nimes » ou « NÎMES » ne comptaient pas) ;
 *  - le détail du calcul est disponible (explain) pour la fiche prospect.
 *
 * À DÉCIDER : LeadCategory::scoreBonus (en base, modifiable) n'est pas utilisé ;
 * les points de catégorie sont ceux, fixes, de CATEGORY_POINTS.
 */
class ScoringService
{
    /** Mot cherché dans le nom de la catégorie => points (premier trouvé). */
    public const CATEGORY_POINTS = [
        'Airbnb' => 50,
        'locative' => 30,
        'immobilière' => 20,
        'saisonnière' => 20,
        'Hôtellerie' => 20,
        'professionnel' => 15,
        'particulier' => 10,
    ];

    /** Villes prioritaires, écrites sans accents ni majuscules. */
    public const PRIORITY_CITIES = ['montpellier', 'nimes', 'sete', 'beziers', 'perpignan'];

    public function calculate(Lead $lead): int
    {
        return min(100, array_sum(array_column($this->explain($lead), 'points')));
    }

    /**
     * Détail du calcul : une ligne par critère, rempli ou non.
     *
     * @return list<array{critere: string, valeur: string, points: int}>
     */
    public function explain(Lead $lead): array
    {
        $category = (string) $lead->getCategory()?->getName();
        $categoryPoints = 0;
        foreach (self::CATEGORY_POINTS as $word => $points) {
            if (str_contains($category, $word)) {
                $categoryPoints = $points;
                break;
            }
        }

        $rating = $lead->getGoogleRating();
        $reviews = $lead->getGoogleReviews();
        $city = (string) $lead->getCity();

        return [
            ['critere' => 'Catégorie', 'valeur' => '' !== $category ? $category : 'aucune', 'points' => $categoryPoints],
            ['critere' => 'Note Google ≥ 4,5', 'valeur' => null !== $rating ? number_format((float) $rating, 1, ',', '') : 'inconnue', 'points' => $rating >= 4.5 ? 10 : 0],
            ['critere' => 'Avis Google (50 et plus : 10, 100 et plus : 20)', 'valeur' => null !== $reviews ? (string) $reviews : 'inconnu', 'points' => $reviews >= 100 ? 20 : ($reviews >= 50 ? 10 : 0)],
            ['critere' => 'Site web renseigné', 'valeur' => $lead->getWebsite() ? 'oui' : 'non', 'points' => $lead->getWebsite() ? 10 : 0],
            ['critere' => 'Ville prioritaire', 'valeur' => '' !== $city ? $city : 'inconnue', 'points' => in_array(self::normalizeCity($city), self::PRIORITY_CITIES, true) ? 10 : 0],
        ];
    }

    public static function normalizeCity(string $city): string
    {
        return u($city)->ascii()->lower()->trim()->toString();
    }
}
