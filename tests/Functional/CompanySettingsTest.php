<?php

namespace App\Tests\Functional;

use App\Entity\ActivityLog;
use App\Entity\CompanySettings;
use App\Service\EmailService;
use App\Tests\Support\AppWebTestCase;
use Symfony\Component\Mime\Email;
use Twig\Environment;

/** Partie 2 a : coordonnées de l'entreprise modifiables par l'admin (devis PDF, e-mails). */
final class CompanySettingsTest extends AppWebTestCase
{
    private function pdfHtml(): string
    {
        $devis = $this->createDevis($this->createLead());

        // Partie 2 a : mêmes variables que le vrai PDF (logo, TVA, validité).
        return static::getContainer()->get(Environment::class)->render('devis/pdf.html.twig', static::getContainer()->get(\App\Service\DevisPdfService::class)->variables($devis));
    }

    public function testNoPhoneInCodeAndEmptyPhoneIsNotShown(): void
    {
        self::assertNull(CompanySettings::DEFAULTS['phone'], 'le téléphone se règle seulement dans Paramètres');
        $html = $this->pdfHtml();
        self::assertStringNotContainsString('<br><br>', preg_replace('/\s+/', '', $html) ?? '');
        self::assertStringNotContainsString(' ·  · ', $html);
        self::assertStringNotContainsString('tel:', $html);
    }

    public function testDefaultsKeepThePreviousQuote(): void
    {
        $html = $this->pdfHtml();
        self::assertStringContainsString(CompanySettings::DEFAULTS['name'], $html);
        self::assertStringContainsString(CompanySettings::DEFAULTS['vatMention'], $html);
        self::assertStringContainsString('Valable jusqu’au', $html);
    }

    public function testAdminEditsSettingsUsedByQuoteAndEmailsAndTraced(): void
    {
        $admin = $this->createUser('ROLE_ADMIN');
        $this->login($admin);
        $crawler = $this->client->request('GET', '/admin/parametres');
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsStringIgnoringCase('api', $crawler->filter('form')->text(), 'aucune clé d\'API dans ce formulaire');

        $form = $crawler->filter('form[name="company_settings"]')->form();
        $form['company_settings[name]'] = 'Ménage Fictif SARL';
        $form['company_settings[phone]'] = '06 39 98 00 01';
        $form['company_settings[email]'] = 'contact@menage-fictif.test';
        $form['company_settings[siret]'] = '123 456 789 00012';
        $form['company_settings[quoteValidityDays]'] = '45';
        $form['company_settings[emailSignature]'] = 'Camille, Ménage Fictif';
        $this->client->submit($form);
        self::assertResponseRedirects('/admin/parametres');

        $html = $this->pdfHtml();
        self::assertStringContainsString('Ménage Fictif SARL', $html);
        self::assertStringContainsString('06 39 98 00 01', $html);
        self::assertStringContainsString('SIRET 123 456 789 00012', $html);
        self::assertStringContainsString('Valable jusqu’au', $html);

        static::getContainer()->get(EmailService::class)->sendDevis('client@example.test', 'Client', '%PDF-1.4', 'DEV-2026-007');
        $email = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $email);
        self::assertSame('contact@menage-fictif.test', $email->getReplyTo()[0]->getAddress());
        self::assertStringContainsString('établi par Ménage Fictif SARL', (string) $email->getTextBody());
        self::assertStringContainsString('Camille, Ménage Fictif', (string) $email->getHtmlBody());

        $log = $this->em->getRepository(ActivityLog::class)->findOneBy(['action' => 'Paramètres de l\'entreprise modifiés']);
        self::assertNotNull($log);
        self::assertStringContainsString('Nom : « DP Services Sud » → « Ménage Fictif SARL »', (string) $log->getDescription());
        self::assertStringContainsString('Validité des devis (jours) : « 30 » → « 45 »', (string) $log->getDescription());
    }

    public function testInvalidValuesAreRefused(): void
    {
        $this->login($this->createUser('ROLE_ADMIN'));
        $crawler = $this->client->request('GET', '/admin/parametres');
        $form = $crawler->filter('form[name="company_settings"]')->form();
        $form['company_settings[name]'] = '';
        $form['company_settings[email]'] = 'pas-un-email';
        $form['company_settings[quoteValidityDays]'] = '0';
        $this->client->submit($form);
        self::assertResponseStatusCodeSame(422);
        self::assertNull($this->em->find(CompanySettings::class, CompanySettings::SINGLE_ID));
    }

    /** LOT 7 (7.2 B) : jeton refusé (session expirée) : la page dit que rien n'est enregistré, sans faux succès. */
    public function testExpiredTokenSaysNothingWasSaved(): void
    {
        $this->login($this->createUser('ROLE_ADMIN'));
        $crawler = $this->client->request('GET', '/admin/parametres');
        self::assertCount(1, $crawler->filter('form[name="company_settings"][data-garde]'), 'avertit avant de quitter un formulaire modifié');
        self::assertCount(1, $crawler->filter('.barre-enregistrer button[type="submit"]'));
        $form = $crawler->filter('form[name="company_settings"]')->form();
        $form['company_settings[name]'] = 'Nom jamais enregistré';
        $form['company_settings[_token]'] = 'jeton-expire';
        $this->client->submit($form);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.alerte--erreur', 'Rien n’a été enregistré');
        self::assertSelectorTextContains('.alerte--erreur', 'session a expiré');
        self::assertSelectorTextNotContains('body', 'Paramètres enregistrés');
        self::assertNull($this->em->find(CompanySettings::class, CompanySettings::SINGLE_ID));
    }

    public function testOnlyAdmin(): void
    {
        foreach (['ROLE_OWNER', 'ROLE_CLEANER'] as $role) {
            $this->login($this->createUser($role));
            $this->client->request('GET', '/admin/parametres');
            self::assertResponseStatusCodeSame(403);
        }
    }
}
