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
        // Aperçu d'abord (rien n'est écrit), puis confirmation.
        self::assertResponseIsSuccessful();
        // Q5 : bilan avant import en 4 chiffres.
        self::assertSelectorTextContains('.aq-chiffre:nth-child(4)', '1 ligne refusée');
        self::assertSame(0, $this->countLeads('Courte'));
        $this->client->request('POST', '/acquisition/import-file/confirmer', ['_token' => $this->csrf('lead_import_confirm')]);
        self::assertResponseRedirects('/acquisition/leads');
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', '2 prospect(s) importé(s)');
        self::assertSelectorTextContains('body', '1 ligne(s) rejetée(s)');
        self::assertSame(1, $this->countLeads('Courte'));
        self::assertSame(1, $this->countLeads('Longue'));
        self::assertSame(0, $this->countLeads('Mauvaise'));
    }

    public function testPreviewThenConfirmWithErrorReportTypesAndDuplicates(): void
    {
        $this->createLead(['company' => 'Existante SARL']);
        $csv = "entreprise;ville;email;type\n"
            ."Pro SARL;Nimes;pro@exemple.test;professionnel\n"
            ."Sans Type SARL;Nimes;st@exemple.test;\n"
            ."Existante SARL;Nimes;e@exemple.test;professionnel\n"
            ."Pro SARL;Nimes;pro2@exemple.test;professionnel\n"
            ."=HYPERLINK(1);Nimes;x@exemple.test;bizarre\n"
            .";Nimes;y@exemple.test;professionnel\n";
        $this->upload($csv, 'liste.csv');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.aq-chiffre:nth-child(1)', '2 à importer');
        self::assertSelectorTextContains('.aq-chiffre:nth-child(2)', '2 doublons ignorés');
        self::assertSelectorTextContains('.aq-chiffre:nth-child(4)', '2 lignes refusées');
        self::assertSelectorTextContains('body', 'Nom d\'entreprise manquant');
        self::assertSame(0, $this->countLeads('Pro SARL'), 'Rien avant confirmation');

        $this->client->request('GET', '/acquisition/import-file/rapport.csv');
        self::assertResponseIsSuccessful();
        $report = $this->client->getResponse()->getContent();
        self::assertStringContainsString('Type « bizarre » inconnu', $report);
        self::assertStringContainsString("'=HYPERLINK(1)", $report, 'Formule neutralisée dans le rapport');

        $this->client->request('POST', '/acquisition/import-file/confirmer');
        self::assertResponseStatusCodeSame(403, 'Confirmation sans jeton CSRF refusée');
        $this->client->request('POST', '/acquisition/import-file/confirmer', ['_token' => $this->csrf('lead_import_confirm')]);
        self::assertResponseRedirects('/acquisition/leads');
        self::assertSame(1, $this->countLeads('Pro SARL'));
        $pro = $this->em->getRepository(Lead::class)->findOneBy(['companyName' => 'Pro SARL']);
        self::assertSame(Lead::TYPE_PROFESSIONAL, $pro->getProspectType());
        self::assertSame(Lead::TYPE_UNKNOWN, $this->em->getRepository(Lead::class)->findOneBy(['companyName' => 'Sans Type SARL'])->getProspectType());

        // Une seconde confirmation n'importe rien deux fois.
        $this->client->request('POST', '/acquisition/import-file/confirmer', ['_token' => $this->csrf('lead_import_confirm')]);
        self::assertSame(1, $this->countLeads('Pro SARL'));
    }
}
