<?php

namespace App\Tests\Functional;

use App\Entity\CleaningRequest;
use App\Entity\Incident;
use App\Service\Incident\IncidentPhotoStorage;
use App\Tests\Support\AppWebTestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

/** Session 3, point 32 : nettoyage des photos orphelines, sûr (simulation par défaut, délai de grâce, noms reconnus seulement). */
final class IncidentPhotoPurgeCommandTest extends AppWebTestCase
{
    /** @var list<string> */
    private array $created = [];

    protected function tearDown(): void
    {
        foreach ($this->created as $f) {
            if (is_file($f)) {
                unlink($f);
            }
        }
        parent::tearDown();
    }

    private function file(string $name, int $ageHours): string
    {
        $dir = static::getContainer()->get(IncidentPhotoStorage::class)->directory();
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        $path = $dir.'/'.$name;
        file_put_contents($path, 'x');
        touch($path, time() - $ageHours * 3600);
        $this->created[] = $path;

        return $path;
    }

    public function testOnlyOldUnreferencedPhotosAreDeletedAndOnlyWithForce(): void
    {
        $agent = $this->createUser('ROLE_CLEANER');
        $m = $this->createMission($this->createProperty($this->createUser('ROLE_OWNER')), $agent, CleaningRequest::STATUS_VALIDATED, new \DateTime('today'));
        $usedName = str_repeat('a', 32).'.jpg';
        $this->em->persist((new Incident())->setMission($m)->setReporter($agent)->setDescription('Fuite')->setPhoto($usedName));
        $this->em->flush();

        $used = $this->file($usedName, 100);
        $orphan = $this->file(str_repeat('b', 32).'.png', 100);
        $recent = $this->file(str_repeat('c', 32).'.webp', 1);
        $other = $this->file('ne-pas-toucher.jpg', 100);

        $tester = new CommandTester((new Application(static::$kernel))->find('app:incident-photos:purge-orphans'));
        $tester->execute([]);
        self::assertStringContainsString('orpheline(s) seraient supprimées', (string) preg_replace('/\s+/', ' ', $tester->getDisplay()));
        self::assertFileExists($orphan, 'simulation : rien supprimé');

        $tester->execute(['--force' => true]);
        self::assertFileDoesNotExist($orphan);
        self::assertFileExists($used, 'photo encore liée à un problème');
        self::assertFileExists($recent, 'trop récente (délai de grâce)');
        self::assertFileExists($other, 'nom inconnu : jamais touché');
    }
}
