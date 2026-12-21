<?php

namespace App\Tests\Functional\Security;

use App\Entity\Lead;
use App\Tests\Support\AppWebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

final class LeadImportHardeningTest extends AppWebTestCase
{
    private function upload(string $content, string $name): void
    {
        $path = tempnam(sys_get_temp_dir(), 'imp');
        file_put_contents($path, $content);
        $file = new UploadedFile($path, $name, null, null, true);
        $this->login($this->createUser('ROLE_ADMIN'));
        $this->client->request('POST', '/acquisition/import-file', ['_token' => $this->csrf('lead_import_file')], ['file' => $file]);
    }

    private function countLeads(string $like): int
    {
        return (int) $this->em->createQuery('SELECT COUNT(l.id) FROM '.Lead::class.' l WHERE l.companyName LIKE :n')
            ->setParameter('n', $like.'%')->getSingleScalarResult();
    }

    public function testPhpFileIsRefused(): void
    {
        $this->upload("entreprise,ville\nPiege SARL,Nimes\n", 'liste.php');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Format refusé');
        self::assertSame(0, $this->countLeads('Piege'));
    }

    public function testOversizedFileIsRefused(): void
    {
        $this->upload("entreprise,ville\n".str_repeat("Gros SARL,Nimes\n", 150000), 'gros.csv');
        self::assertSelectorTextContains('body', 'trop volumineux');
        self::assertSame(0, $this->countLeads('Gros'));
    }

    public function testIrregularRowsDoNotCrashAndInvalidRowsAreReported(): void
    {
        $csv = "entreprise,ville,email\n"
            ."Courte SARL,Nimes\n"                       // colonne manquante
            ."Longue SARL,Nimes,a@b.test,colonne,en,trop\n" // colonnes en trop
            ."Mauvaise SARL,Nimes,pas-un-email\n";        // e-mail invalide
        $this->upload($csv, 'liste.csv');
        self::assertResponseRedirects('/acquisition/leads');
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', '2 prospect(s) importé(s)');
        self::assertSelectorTextContains('body', '1 ligne(s) rejetée(s)');
        self::assertSame(1, $this->countLeads('Courte'));
        self::assertSame(1, $this->countLeads('Longue'));
        self::assertSame(0, $this->countLeads('Mauvaise'));
    }
}
