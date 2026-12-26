<?php

namespace App\Tests\Functional\Report;

use App\Entity\CleaningRequest;
use App\Entity\MissionPhoto;
use App\Service\Report\OwnerMonthlyReport;
use App\Service\Report\ReportPhotos;
use App\Tests\Support\AppWebTestCase;
use Twig\Environment;

/**
 * LOT 9.2 b : rapport PDF avec photos. Seulement les ménages validés de CE propriétaire,
 * photo manquante = ligne propre, fichier léger, 40 ménages sans erreur de mise en page.
 */
final class ReportPhotosTest extends AppWebTestCase
{
    /** @var list<string> */
    private array $fichiers = [];

    protected function tearDown(): void
    {
        foreach ($this->fichiers as $f) {
            @unlink($f);
        }
        parent::tearDown();
    }

    private function photo(CleaningRequest $m, bool $fichier = true): void
    {
        $dossier = (string) static::getContainer()->getParameter('app.mission_photos_dir');
        @mkdir($dossier, 0777, true);
        $nom = 'rapport-'.bin2hex(random_bytes(6)).'.jpg';
        if ($fichier) {
            $img = imagecreatetruecolor(1600, 1200);
            imagefill($img, 0, 0, (int) imagecolorallocate($img, random_int(0, 255), 120, 90));
            imagejpeg($img, $dossier.'/'.$nom, 85);
            $this->fichiers[] = $dossier.'/'.$nom;
        }
        $this->em->persist(new MissionPhoto($m, $m->getAssignedCleaner(), 'Cuisine', $nom, bin2hex(random_bytes(8)), 1600, 1200, 1000, new \DateTimeImmutable()));
    }

    public function testFortyCleaningsWithPhotosMissingOneAndOnlyThisOwner(): void
    {
        $owner = $this->createUser('ROLE_OWNER');
        $agent = $this->createUser('ROLE_CLEANER');
        $p = $this->createProperty($owner, ['name' => 'Villa Rapport Photos']);
        $missions = [];
        for ($i = 0; $i < 40; ++$i) {
            $m = $this->createMission($p, $agent, CleaningRequest::STATUS_COMPLETED, new \DateTime('2026-11-'.sprintf('%02d', 1 + $i % 28)));
            $this->photo($m, 7 !== $i);
            $missions[] = $m;
        }
        // Un autre propriétaire : jamais ses photos ; un ménage pas encore validé : pas dans le rapport.
        $autre = $this->createMission($this->createProperty($this->createUser('ROLE_OWNER')), $agent, CleaningRequest::STATUS_COMPLETED, new \DateTime('2026-11-10'));
        $this->photo($autre);
        $nonValide = $this->createMission($p, $agent, CleaningRequest::STATUS_AWAITING_VALIDATION, new \DateTime('2026-11-11'));
        $this->photo($nonValide);
        $this->em->flush();

        /** @var ReportPhotos $photos */
        $photos = static::getContainer()->get(ReportPhotos::class);
        self::assertSame(0, $photos->pour($owner, $autre)['total'], 'Jamais les photos d\'un autre propriétaire.');
        self::assertSame(0, $photos->pour($owner, $nonValide)['total'], 'Jamais avant la validation.');
        self::assertSame(1, $photos->pour($owner, $missions[7])['manquantes']);

        /** @var OwnerMonthlyReport $rapport */
        $rapport = static::getContainer()->get(OwnerMonthlyReport::class);
        $donnees = $rapport->build($owner, '2026-11', true);
        self::assertCount(40, $donnees['done']);
        /** @var Environment $twig */
        $twig = static::getContainer()->get(Environment::class);
        $html = $twig->render('report/owner_monthly_pdf.html.twig', ['report' => $donnees, 'company' => static::getContainer()->get(\App\Service\Company\CompanySettingsProvider::class)->get()]);
        self::assertSame(40, substr_count($html, 'class="report__menage"'));
        self::assertSame(1, substr_count($html, 'Photo non disponible'));
        self::assertSame(39, substr_count($html, 'data:image/jpeg;base64,'));

        $pdf = $rapport->pdf($owner, '2026-11');
        self::assertStringStartsWith('%PDF', $pdf);
        self::assertLessThan(2_500_000, \strlen($pdf), 'Fichier léger : photos réduites.');
        self::assertGreaterThan(3, preg_match_all('{/Type\s*/Page[^s]}', $pdf), 'Plusieurs pages, sans erreur de mise en page.');
    }
}
