<?php

namespace App\Tests\Functional\Transfert;

use App\Entity\CleaningRequest;
use App\Entity\Lead;
use App\Entity\Property;
use App\Entity\ProspectOpposition;
use App\Entity\User;
use App\Service\Transfert\PurgeEssais;
use App\Service\Transfert\Transfert;
use App\Tests\Support\AppWebTestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Partie 4 B (27/12/2026) : export en deux temps, import simulé puis appliqué (tout ou rien, sans doublon,
 * refusé s'il y a des missions), purge des essais avec sauvegarde obligatoire. Données fictives seulement ;
 * fichiers dans le dossier temporaire du système, jamais dans le projet.
 */
final class TransfertTest extends AppWebTestCase
{
    private string $tmp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmp = sys_get_temp_dir().'/dp-transfert-'.bin2hex(random_bytes(4));
        mkdir($this->tmp);
    }

    protected function tearDown(): void
    {
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->tmp, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($this->tmp);
        parent::tearDown();
    }

    private function transfert(): Transfert
    {
        return static::getContainer()->get(Transfert::class);
    }

    private function commande(string $nom, array $args): CommandTester
    {
        $t = new CommandTester((new Application(static::$kernel))->find($nom));
        $t->execute($args, ['interactive' => false]);

        return $t;
    }

    private function viderMissions(): void
    {
        $this->em->getConnection()->executeStatement('DELETE FROM mission_checklist_item; DELETE FROM mission_photo; DELETE FROM incident; DELETE FROM sync_log; DELETE FROM cleaning_request');
    }

    public function testLesFichiersNePeuventPasEtreDansLeProjet(): void
    {
        $projet = (string) static::getContainer()->getParameter('kernel.project_dir');
        $t = $this->commande('app:transfert:exporter', ['--liste' => $projet.'/var/liste.csv']);
        self::assertSame(1, $t->getStatusCode());
        self::assertStringContainsString('dossier du projet', $t->getDisplay());
        self::assertFileDoesNotExist($projet.'/var/liste.csv');
    }

    public function testExportEnDeuxTempsPuisImportSurUnSiteNeuf(): void
    {
        $owner = $this->createUser('ROLE_OWNER', ['email' => 'proprio-transfert@exemple.test']);
        $gardé = $this->createProperty($owner, ['name' => 'Logement gardé']);
        $gardé->setAccessCodesEncrypted('chiffré-fictif');
        $photoDir = (string) static::getContainer()->getParameter('app.property_photos_dir');
        @mkdir($photoDir, 0o777, true);
        imagejpeg(imagecreatetruecolor(30, 20), $photoDir.'/transfert-test.jpg');
        $gardé->setPhoto('transfert-test.jpg');
        $retiré = $this->createProperty($owner, ['name' => 'Logement retiré']);
        $agent = $this->createUser('ROLE_CLEANER', ['email' => 'agent-transfert@exemple.test']);
        $this->createUser('ROLE_ADMIN', ['email' => 'admin-transfert@exemple.test']);
        $this->em->flush();

        // Étape 1 : la liste ; le gérant met « non » devant un logement.
        $liste = $this->tmp.'/liste.csv';
        self::assertSame(0, $this->commande('app:transfert:exporter', ['--liste' => $liste])->getStatusCode());
        $csv = (string) file_get_contents($liste);
        self::assertStringNotContainsString('admin-transfert@', $csv, 'jamais d\'administrateur');
        $lignes = array_map(function (string $l) use ($retiré) {
            return str_contains($l, ';logement;'.$retiré->getId().';') ? preg_replace('/^oui;/', 'non;', $l) : $l;
        }, explode("\n", $csv));
        file_put_contents($liste, implode("\n", $lignes));

        // Étape 2 : le dossier d'export.
        $export = $this->tmp.'/export';
        $t = $this->commande('app:transfert:exporter', ['--depuis' => $liste, '--vers' => $export]);
        self::assertSame(0, $t->getStatusCode(), $t->getDisplay());
        $json = (string) file_get_contents($export.'/transfert.json');
        self::assertStringContainsString('Logement gardé', $json);
        self::assertStringNotContainsString('Logement retiré', $json);
        self::assertStringNotContainsString('chiffré-fictif', $json, 'jamais de code d\'accès');
        self::assertStringNotContainsString('password', $json);
        self::assertStringNotContainsString('$2y$', $json);
        self::assertFileExists($export.'/photos/logement-1.jpg');

        // Import refusé tant qu'il y a des missions.
        $this->createMission($retiré);
        $refus = $this->commande('app:transfert:importer', ['dossier' => $export, '--appliquer' => true]);
        self::assertSame(1, $refus->getStatusCode());
        self::assertStringContainsString('mission', $refus->getDisplay());

        // « Site neuf » : on retire ce qui a été exporté et toutes les missions.
        $this->viderMissions();
        $db = $this->em->getConnection();
        $db->executeStatement('DELETE FROM property WHERE owner_id = ?', [$owner->getId()]);
        $db->executeStatement('DELETE FROM notification WHERE recipient_id IN (?, ?)', [$owner->getId(), $agent->getId()]);
        $db->executeStatement('DELETE FROM "user" WHERE id IN (?, ?)', [$owner->getId(), $agent->getId()]);
        $this->em->clear();

        $sim = $this->commande('app:transfert:importer', ['dossier' => $export]);
        self::assertSame(0, $sim->getStatusCode(), $sim->getDisplay());
        self::assertStringContainsString('proprio-transfert@exemple.test → Logement gardé', $sim->getDisplay());
        self::assertStringContainsString('Codes d\'accès à ressaisir', $sim->getDisplay());
        self::assertNull($this->em->getRepository(User::class)->findOneBy(['email' => 'proprio-transfert@exemple.test']), 'la simulation n\'écrit rien');

        $ok = $this->commande('app:transfert:importer', ['dossier' => $export, '--appliquer' => true]);
        self::assertSame(0, $ok->getStatusCode(), $ok->getDisplay());
        $this->em->clear();
        $nouveau = $this->em->getRepository(User::class)->findOneBy(['email' => 'proprio-transfert@exemple.test']);
        self::assertNotNull($nouveau);
        self::assertNull($nouveau->getActivationTokenHash(), 'aucun lien envoyé tant que le gérant ne le décide pas');
        self::assertEmailCount(0);
        $hasher = static::getContainer()->get('security.user_password_hasher');
        self::assertFalse($hasher->isPasswordValid($nouveau, ''), 'aucun mot de passe connu');
        $logement = $this->em->getRepository(Property::class)->findOneBy(['owner' => $nouveau]);
        self::assertSame('Logement gardé', $logement?->getName());
        self::assertNull($logement?->getAccessCodesEncrypted());
        self::assertNotNull($logement?->getPhoto());
        self::assertFileExists($photoDir.'/'.$logement?->getPhoto());
        self::assertNotNull($this->em->getRepository(User::class)->findOneBy(['email' => 'agent-transfert@exemple.test']));

        // Relancer : aucun doublon.
        $encore = $this->commande('app:transfert:importer', ['dossier' => $export, '--appliquer' => true]);
        self::assertStringContainsString('0 élément(s) créé(s)', $encore->getDisplay());
        self::assertCount(1, $this->em->getRepository(Property::class)->findBy(['owner' => $nouveau]));
        @unlink($photoDir.'/'.$logement?->getPhoto());
        @unlink($photoDir.'/transfert-test.jpg');
    }

    public function testUnFichierModifiéNePeutPasCreerUnAdministrateur(): void
    {
        $this->viderMissions();
        mkdir($this->tmp.'/piege/photos', 0o777, true);
        file_put_contents($this->tmp.'/piege/transfert.json', json_encode(['format' => Transfert::FORMAT, 'version' => Transfert::VERSION, 'reglages' => null,
            'personnes' => [['email' => 'pirate@exemple.test', 'prenom' => 'P', 'nom' => 'P', 'telephone' => null, 'role' => 'ROLE_ADMIN', 'secteur' => null, 'actif' => true]], 'logements' => []]));
        $t = $this->commande('app:transfert:importer', ['dossier' => $this->tmp.'/piege', '--appliquer' => true]);
        self::assertSame(1, $t->getStatusCode());
        self::assertNull($this->em->getRepository(User::class)->findOneBy(['email' => 'pirate@exemple.test']));
    }

    public function testPurgeDesEssaisAvecSauvegardeObligatoire(): void
    {
        $owner = $this->createUser('ROLE_OWNER');
        $p = $this->createProperty($owner);
        $this->createMission($p);
        $lead = $this->createLead();
        $this->createDevis($lead);
        $this->createNotification($owner);
        $this->em->persist(new ProspectOpposition(hash('sha256', 'opposant@exemple.test'), 'email', 'test'));
        $this->em->flush();
        $oppositions = $this->em->getRepository(ProspectOpposition::class)->count([]);
        $this->em->getConnection()->executeStatement("INSERT INTO messenger_messages (body, headers, queue_name, created_at, available_at) VALUES ('essai', '[]', 'default', NOW(), NOW())");

        $sim = $this->commande('app:transfert:purger-essais', []);
        self::assertStringContainsString('Simulation', $sim->getDisplay());
        self::assertGreaterThan(0, $this->em->getRepository(CleaningRequest::class)->count([]));

        $sans = $this->commande('app:transfert:purger-essais', ['--appliquer' => true]);
        self::assertSame(1, $sans->getStatusCode());
        self::assertStringContainsString('Sauvegarde obligatoire', $sans->getDisplay());
        self::assertGreaterThan(0, $this->em->getRepository(CleaningRequest::class)->count([]));

        $sauvegarde = $this->tmp.'/base.dump';
        file_put_contents($sauvegarde, str_repeat('x', 2048));
        $ok = $this->commande('app:transfert:purger-essais', ['--appliquer' => true, '--sauvegarde' => $sauvegarde]);
        self::assertSame(0, $ok->getStatusCode(), $ok->getDisplay());
        $this->em->clear();
        self::assertSame(0, $this->em->getRepository(CleaningRequest::class)->count([]));
        self::assertSame(0, $this->em->getRepository(Lead::class)->count([]));
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM messenger_messages'), 'messages en attente vidés');
        self::assertNotNull($this->em->find(User::class, $owner->getId()), 'personnes gardées');
        self::assertNotNull($this->em->find(Property::class, $p->getId()), 'logements gardés');
        self::assertSame($oppositions, $this->em->getRepository(ProspectOpposition::class)->count([]), 'liste d\'opposition gardée');
        self::assertArrayHasKey('missions', static::getContainer()->get(PurgeEssais::class)->compter());
    }
}
