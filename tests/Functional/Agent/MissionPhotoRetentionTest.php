<?php

namespace App\Tests\Functional\Agent;

use App\Entity\CleaningRequest;
use App\Entity\CompanySettings;
use App\Entity\Incident;
use App\Entity\MissionPhoto;
use App\Entity\User;
use App\Service\Company\CompanySettingsProvider;
use App\Service\Mission\MissionPhotoStorage;
use App\Tests\Support\AppWebTestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * LOT 3, décision : photos de fin effacées 90 jours après la validation de la fin, fichier ET ligne
 * en base ; gardées si un problème est ouvert sur la mission ; mode qui montre sans effacer ;
 * désactivé par défaut, à activer dans Paramètres. Et : plus aucune adresse e-mail dans le code.
 */
final class MissionPhotoRetentionTest extends AppWebTestCase
{
    private function completedMission(int $daysAgo): CleaningRequest
    {
        $m = $this->createMission($this->createProperty($this->createUser('ROLE_OWNER')), $this->createUser('ROLE_CLEANER'), CleaningRequest::STATUS_COMPLETED, new \DateTime(sprintf('-%d days', $daysAgo)));
        $m->setCompletedAt(new \DateTimeImmutable(sprintf('-%d days', $daysAgo)));
        $this->em->flush();

        return $m;
    }

    private function photo(CleaningRequest $m, string $clientId): MissionPhoto
    {
        $dir = static::getContainer()->get(MissionPhotoStorage::class)->directory();
        if (!is_dir($dir)) {
            mkdir($dir, 0o775, true);
        }
        $name = bin2hex(random_bytes(16)).'.jpg';
        file_put_contents($dir.'/'.$name, 'jpeg');
        $uploader = $m->getAssignedCleaner();
        self::assertInstanceOf(User::class, $uploader);
        $p = new MissionPhoto($m, $uploader, 'Cuisine', $name, $clientId, 10, 10, 4, new \DateTimeImmutable('-100 days'));
        $this->em->persist($p);
        $this->em->flush();

        return $p;
    }

    private function photoFileExists(string $name): bool
    {
        return null !== static::getContainer()->get(MissionPhotoStorage::class)->path($name);
    }

    private function enable(bool $on): void
    {
        $s = static::getContainer()->get(CompanySettingsProvider::class)->get();
        $s->setMissionPhotoPurgeEnabled($on);
        if (!$this->em->contains($s)) {
            $this->em->persist($s);
        }
        $this->em->flush();
    }

    /** @param array<string, mixed> $args */
    private function purge(array $args = []): string
    {
        $t = new CommandTester((new Application(static::$kernel))->find('app:mission-photos:purge'));
        $t->execute($args);
        self::assertSame(0, $t->getStatusCode(), $t->getDisplay());

        return $t->getDisplay();
    }

    private function exists(int $photoId): bool
    {
        $this->em->clear();

        return null !== $this->em->getRepository(MissionPhoto::class)->find($photoId);
    }

    public function testDisabledByDefault(): void
    {
        self::assertFalse((new CompanySettings())->isMissionPhotoPurgeEnabled());
        $old = $this->photo($this->completedMission(120), 'vieille-1');
        $this->purge(['--force' => true]);
        self::assertTrue($this->exists((int) $old->getId()), 'désactivé : rien n\'est effacé');
        self::assertTrue($this->photoFileExists($old->getFilename()));
    }

    public function testDryRunShowsWithoutDeleting(): void
    {
        $this->enable(true);
        $old = $this->photo($this->completedMission(120), 'vieille-2');
        $display = $this->purge();
        self::assertStringContainsString('Simulation', $display);
        self::assertStringContainsString('1 photo(s)', $display);
        self::assertTrue($this->exists((int) $old->getId()));
        self::assertTrue($this->photoFileExists($old->getFilename()));
    }

    public function testDeletesFileAndRowAfter90DaysButKeepsRecentOpenIncidentAndUnvalidated(): void
    {
        $this->enable(true);
        $old = $this->photo($this->completedMission(91), 'vieille-3');
        $recent = $this->photo($this->completedMission(80), 'recente-1');

        $withIncident = $this->completedMission(200);
        $kept = $this->photo($withIncident, 'probleme-ouvert');
        $incident = (new Incident())->setMission($withIncident)->setType('breakage')->setDescription('Vitre fêlée');
        $this->em->persist($incident);

        $resolvedMission = $this->completedMission(200);
        $resolvedPhoto = $this->photo($resolvedMission, 'probleme-resolu');
        $resolved = (new Incident())->setMission($resolvedMission)->setType('other')->setStatus(Incident::STATUS_RESOLVED);
        $this->em->persist($resolved);

        // Fin envoyée mais pas encore validée par l'admin : jamais effacée.
        $awaiting = $this->createMission($this->createProperty($this->createUser('ROLE_OWNER')), $this->createUser('ROLE_CLEANER'), CleaningRequest::STATUS_AWAITING_VALIDATION, new \DateTime('-150 days'));
        $notValidated = $this->photo($awaiting, 'pas-validee');
        $this->em->flush();

        $oldFile = $old->getFilename();
        $display = $this->purge(['--force' => true]);
        self::assertStringContainsString('2 photo(s) de fin effacée(s)', $display);
        self::assertFalse($this->exists((int) $old->getId()), 'ligne effacée');
        self::assertFalse($this->photoFileExists($oldFile), 'fichier effacé');
        self::assertFalse($this->exists((int) $resolvedPhoto->getId()), 'problème résolu : effacée aussi');
        self::assertTrue($this->exists((int) $recent->getId()), 'moins de 90 jours : gardée');
        self::assertTrue($this->exists((int) $kept->getId()), 'problème ouvert : gardée');
        self::assertTrue($this->exists((int) $notValidated->getId()), 'fin pas validée : gardée');
    }

    public function testValidationDateIsRecordedWhenTheMissionBecomesCompleted(): void
    {
        $m = $this->createMission($this->createProperty($this->createUser('ROLE_OWNER')), $this->createUser('ROLE_CLEANER'), CleaningRequest::STATUS_AWAITING_VALIDATION, new \DateTime('today'));
        self::assertNull($m->getCompletedAt());
        $m->setStatus(CleaningRequest::STATUS_COMPLETED);
        $this->em->flush();
        self::assertNotNull($this->reload($m)->getCompletedAt());
    }

    public function testSettingIsInParametresAndNoEmailIsWrittenInTheCode(): void
    {
        self::assertNull(CompanySettings::DEFAULTS['email']);
        self::assertNull((new CompanySettings())->getEmail());
        $this->login($this->createUser('ROLE_ADMIN'));
        $crawler = $this->client->request('GET', '/admin/parametres');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('input[type=checkbox][name$="[missionPhotoPurgeEnabled]"]'));
        self::assertNull($crawler->filter('input[type=checkbox][name$="[missionPhotoPurgeEnabled]"]')->attr('checked'), 'décochée par défaut');
    }
}
