<?php

namespace App\Service;

use App\Entity\Lead;
use App\Service\Acquisition\ReglagesScore;
use App\Service\Company\CompanySettingsProvider;

use function Symfony\Component\String\u;

/**
 * Score d'un prospect, sur 100 (critères documentés dans docs/SCORE_PROSPECTS.md).
 *
 * SUITE B3 : les points et les villes de la zone viennent de Paramètres (ReglagesScore), aucune ville n'est
 * plus écrite ici. Points par défaut inchangés ; la migration a recopié les 5 villes d'avant.
 * Décision sur LeadCategory::scoreBonus : il n'est PAS utilisé (deux réglages pour la même chose seraient
 * source d'erreur) ; les points par catégorie se règlent dans Paramètres. La colonne est gardée en base
 * (aucune suppression de données).
 */
class ScoringService
{
    public function __construct(private readonly ?CompanySettingsProvider $company = null)
    {
    }

    public function reglages(): ReglagesScore
    {
        return ReglagesScore::depuis($this->company?->get()->getScoreReglages());
    }

    public function calculate(Lead $lead, ?ReglagesScore $reglages = null): int
    {
        return min(100, array_sum(array_column($this->explain($lead, $reglages), 'points')));
    }

    /**
     * Détail du calcul, en français : une ligne par critère, rempli ou non.
     *
     * @return list<array{critere: string, valeur: string, points: int}>
     */
    public function explain(Lead $lead, ?ReglagesScore $reglages = null): array
    {
        $r = ($reglages ?? $this->reglages())->valeurs;
        $category = (string) $lead->getCategory()?->getName();
        $categoryPoints = 0;
        foreach ($r['categories'] as $word => $points) {
            if (str_contains($category, (string) $word)) {
                $categoryPoints = $points;
                break;
            }
        }

        $rating = $lead->getGoogleRating();
        $reviews = (int) $lead->getGoogleReviews();
        $city = (string) $lead->getCity();
        $villes = array_map(self::normalizeCity(...), $r['villes']);
        $note = number_format($r['note_min'], 1, ',', '');

        return [
            ['critere' => 'Catégorie', 'valeur' => '' !== $category ? $category : 'aucune', 'points' => $categoryPoints],
            ['critere' => 'Note Google ≥ '.$note, 'valeur' => null !== $rating ? number_format((float) $rating, 1, ',', '') : 'inconnue', 'points' => null !== $rating && $rating >= $r['note_min'] ? $r['points_note'] : 0],
            ['critere' => sprintf('Avis Google (%d et plus : %d, %d et plus : %d)', $r['avis_palier_1'], $r['points_avis_1'], $r['avis_palier_2'], $r['points_avis_2']),
                'valeur' => null !== $lead->getGoogleReviews() ? (string) $reviews : 'inconnu',
                'points' => null === $lead->getGoogleReviews() ? 0 : ($reviews >= $r['avis_palier_2'] ? $r['points_avis_2'] : ($reviews >= $r['avis_palier_1'] ? $r['points_avis_1'] : 0))],
            ['critere' => 'Site web renseigné', 'valeur' => $lead->getWebsite() ? 'oui' : 'non', 'points' => $lead->getWebsite() ? $r['points_site'] : 0],
            ['critere' => [] === $villes ? 'Ville de la zone (aucune ville réglée dans Paramètres)' : 'Ville de la zone', 'valeur' => '' !== $city ? $city : 'inconnue',
                'points' => in_array(self::normalizeCity($city), $villes, true) ? $r['points_ville'] : 0],
        ];
    }

    public static function normalizeCity(string $city): string
    {
        return u($city)->ascii()->lower()->trim()->toString();
    }
}
