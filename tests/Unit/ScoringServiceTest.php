<?php

namespace App\Tests\Unit;

use App\Entity\Lead;
use App\Entity\LeadCategory;
use App\Service\ScoringService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Point E29 : critères du score des prospects (docs/SCORE_PROSPECTS.md). */
final class ScoringServiceTest extends TestCase
{
    private ScoringService $scoring;

    protected function setUp(): void
    {
        $this->scoring = new ScoringService();
    }

    /** @return iterable<array{string}> */
    public static function nimes(): iterable
    {
        foreach (['Nîmes', 'Nimes', 'NÎMES', 'nimes', 'nîmes', '  Nîmes ', 'NIMES'] as $c) {
            yield $c => [$c];
        }
    }

    #[DataProvider('nimes')]
    public function testAllSpellingsOfNimesGiveTheSameScore(string $city): void
    {
        self::assertSame(10, $this->scoring->calculate($this->lead(city: $city)));
    }

    public function testOtherPriorityCitiesWithAccentsOrCase(): void
    {
        foreach (['Sète', 'Sete', 'BÉZIERS', 'Montpellier', 'perpignan'] as $c) {
            self::assertSame(10, $this->scoring->calculate($this->lead(city: $c)), $c);
        }
        self::assertSame(0, $this->scoring->calculate($this->lead(city: 'Lyon')));
        self::assertSame(0, $this->scoring->calculate($this->lead(city: 'Nîmes-le-Vieux')), 'ville différente');
    }

    public function testEachCriterion(): void
    {
        self::assertSame(0, $this->scoring->calculate($this->lead()));
        self::assertSame(10, $this->scoring->calculate($this->lead(rating: 4.5)));
        self::assertSame(0, $this->scoring->calculate($this->lead(rating: 4.4)));
        self::assertSame(10, $this->scoring->calculate($this->lead(reviews: 50)));
        self::assertSame(0, $this->scoring->calculate($this->lead(reviews: 49)));
        self::assertSame(20, $this->scoring->calculate($this->lead(reviews: 100)));
        self::assertSame(10, $this->scoring->calculate($this->lead(website: 'https://exemple.fr')));
    }

    public function testCategoryPointsAndFirstMatchWins(): void
    {
        $expected = ['Conciergerie Airbnb' => 50, 'Gestion locative' => 30, 'Agence immobilière' => 20, 'Location saisonnière' => 20,
            'Hôtellerie' => 20, 'Ménage professionnel' => 15, 'Ménage particulier' => 10, 'Services immobiliers' => 0, 'Gestion locative Airbnb' => 50];
        foreach ($expected as $name => $points) {
            self::assertSame($points, $this->scoring->calculate($this->lead(category: $name)), $name);
        }
    }

    public function testScoreBonusOfCategoryIsCurrentlyIgnored(): void
    {
        // Constat documenté (À DÉCIDER) : le champ scoreBonus n'entre pas dans le calcul.
        self::assertSame(15, $this->scoring->calculate($this->lead(category: 'Ménage professionnel', bonus: 40)));
    }

    public function testCappedAt100AndDetailAddsUp(): void
    {
        $lead = $this->lead(category: 'Conciergerie Airbnb', rating: 4.9, reviews: 300, website: 'https://x.fr', city: 'Nîmes');
        self::assertSame(100, $this->scoring->calculate($lead));
        $detail = $this->scoring->explain($lead);
        self::assertCount(5, $detail);
        self::assertSame(100, array_sum(array_column($detail, 'points')));
        self::assertSame(['Catégorie', 'Conciergerie Airbnb', 50], [$detail[0]['critere'], $detail[0]['valeur'], $detail[0]['points']]);
    }

    private function lead(?string $category = null, ?float $rating = null, ?int $reviews = null, ?string $website = null, ?string $city = null, int $bonus = 0): Lead
    {
        $lead = new Lead();
        if (null !== $category) {
            $lead->setCategory((new LeadCategory())->setName($category)->setScoreBonus($bonus));
        }
        if (null !== $rating) {
            $lead->setGoogleRating($rating);
        }
        if (null !== $reviews) {
            $lead->setGoogleReviews($reviews);
        }
        $lead->setWebsite($website);
        $lead->setCity($city ?? 'Lyon');

        return $lead;
    }
}
