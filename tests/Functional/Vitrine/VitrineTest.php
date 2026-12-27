<?php

namespace App\Tests\Functional\Vitrine;

use App\Entity\CompanySettings;
use App\Entity\Lead;
use App\Entity\Notification;
use App\Entity\Vitrine;
use App\Tests\Support\AppWebTestCase;

/**
 * LOT 8 : vitrine publique. Non publiée par défaut (connexion comme avant), aperçu admin non indexé,
 * publication impossible sans les mentions obligatoires, rien de vide affiché, demande de devis protégée
 * (CSRF, robots, limite, doublons, accord RGPD) et reliée à l'acquisition (prospect + notification).
 */
final class VitrineTest extends AppWebTestCase
{
    /** @var array<string, ?string> */
    private array $entrepriseAvant = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->em->getConnection()->executeStatement('DELETE FROM vitrine');
        static::getContainer()->get('cache.vitrine_limiter_test')->clear();
        $c = $this->entreprise();
        $this->entrepriseAvant = ['phone' => $c->getPhone(), 'email' => $c->getEmail(), 'address' => $c->getAddress(), 'siret' => $c->getSiret()];
    }

    protected function tearDown(): void
    {
        $this->em->getConnection()->executeStatement('DELETE FROM vitrine');
        $c = $this->entreprise();
        $c->setPhone($this->entrepriseAvant['phone'])->setEmail($this->entrepriseAvant['email'])->setAddress($this->entrepriseAvant['address'])->setSiret($this->entrepriseAvant['siret']);
        $this->em->flush();
        parent::tearDown();
    }

    public function testNotPublishedByDefaultVisitorsSeeLogin(): void
    {
        $this->client->request('GET', '/');
        self::assertResponseRedirects('/login');
        $this->client->request('POST', '/devis', ['nom' => 'Robot']);
        self::assertResponseStatusCodeSame(404, 'Pas de formulaire public tant que la vitrine n’est pas publiée.');
    }

    public function testAdminPreviewIsNotIndexedAndSendIsDisabled(): void
    {
        $this->login($this->createUser('ROLE_ADMIN'));
        $crawler = $this->client->request('GET', '/vitrine/apercu');
        self::assertResponseIsSuccessful();
        self::assertSame('noindex, nofollow', $this->client->getResponse()->headers->get('X-Robots-Tag'));
        self::assertCount(1, $crawler->filter('meta[name="robots"][content="noindex, nofollow"]'));
        self::assertStringContainsString('Pour publier, il manque', $crawler->filter('.vt-apercu')->text());
        self::assertCount(0, $crawler->filter('.vt-form button[type="submit"]'), 'Aperçu : envoi désactivé.');
        self::assertStringNotContainsString('COMPLÉTER', $this->client->getResponse()->getContent());
    }

    public function testPreviewForbiddenToOtherRoles(): void
    {
        $this->login($this->createUser('ROLE_OWNER'));
        $this->client->request('GET', '/vitrine/apercu');
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', '/admin/vitrine');
        self::assertResponseStatusCodeSame(403);
    }

    public function testPublishingRefusedWhileMandatoryNoticesMissingAndSaysWhich(): void
    {
        $this->login($this->createUser('ROLE_ADMIN'));
        $crawler = $this->client->request('GET', '/admin/vitrine');
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('form[data-garde]')->form();
        $form['publiee']->tick();
        $form['editeur'] = 'Entreprise Test';
        $crawler = $this->client->submit($form);
        self::assertResponseStatusCodeSame(422);
        $texte = $crawler->filter('.messages, [role="alert"], .alerte')->text();
        self::assertStringContainsString('n’est pas publiée', $this->client->getResponse()->getContent());
        self::assertStringContainsString('Directeur de la publication', $texte.$this->client->getResponse()->getContent());
        self::assertFalse($this->vitrine()->isPubliee());
        $this->client->request('GET', '/logout');
        $this->client->getCookieJar()->clear();
        $this->client->request('GET', '/');
        self::assertResponseRedirects('/login');
    }

    public function testPublishedShowsOnlyFilledContent(): void
    {
        $this->publier(['prestations' => [['nom' => 'Ménage test', 'texte' => null, 'prix' => 'À partir de 40 €']]]);
        $crawler = $this->client->request('GET', '/');
        self::assertResponseIsSuccessful();
        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringNotContainsString('COMPLÉTER', $html);
        self::assertCount(0, $crawler->filter('meta[name="robots"]'), 'Publiée : indexable.');
        self::assertCount(1, $crawler->filter('.vt-arche'));
        self::assertStringContainsString('À partir de 40 €', $crawler->filter('.vt-arche')->text());
        self::assertCount(0, $crawler->filter('#avant-apres'), 'Pas de paire : pas de section avant / après.');
        self::assertCount(0, $crawler->filter('.vt-heros__accroche'), 'Accroche vide : non affichée.');
        self::assertCount(1, $crawler->filter('.vt-exemple'), 'Le téléphone de démonstration est marqué « Exemple ».');
        self::assertCount(1, $crawler->filter('.vt-haut a[href="#devis"]'), 'Un seul « Devis » dans le menu.');
        // Une personne connectée va toujours à son espace.
        $this->login($this->createUser('ROLE_OWNER'));
        $this->client->request('GET', '/');
        self::assertResponseRedirects('/dashboard');
    }

    public function testPostcodeFirstThenFormOrKindAnswer(): void
    {
        $this->publier(['zone' => '34000, 30']);
        $crawler = $this->client->request('GET', '/');
        self::assertCount(1, $crawler->filter('form.vt-cp'), 'Zone réglée : le code postal d’abord.');
        self::assertCount(0, $crawler->filter('form.vt-form'));

        $crawler = $this->client->request('GET', '/?cp=30100');
        self::assertCount(1, $crawler->filter('form.vt-form'), 'Dans la zone (début « 30 ») : le formulaire.');

        $crawler = $this->client->request('GET', '/?cp=75011');
        self::assertCount(0, $crawler->filter('form.vt-form'));
        self::assertStringContainsString('pas encore dans ce secteur', $crawler->filter('#devis')->text());
    }

    public function testEmptyZoneShowsFormDirectly(): void
    {
        $this->publier();
        $crawler = $this->client->request('GET', '/');
        self::assertCount(0, $crawler->filter('form.vt-cp'));
        self::assertCount(1, $crawler->filter('form.vt-form input[name="cp"]'));
    }

    public function testQuoteCreatesLeadAndNotifiesAdminsOnceWithConsent(): void
    {
        $admin = $this->createUser('ROLE_ADMIN');
        $this->publier();
        $email = 'visiteur'.uniqid().'@exemple.test';

        // Sans accord : refusé, rien n'est gardé.
        $this->envoyer(['email' => $email, 'accord' => null]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, $this->leads($email));

        $this->envoyer(['email' => $email]);
        self::assertResponseRedirects('/#devis');
        $crawler = $this->client->followRedirect();
        self::assertStringContainsString('Merci, votre demande est bien reçue', $crawler->filter('[data-vitrine-message]')->text());
        self::assertSame(1, $this->leads($email));
        $lead = $this->em->getRepository(Lead::class)->findOneBy(['email' => $email]);
        self::assertSame('vitrine', $lead->getSource());
        self::assertSame('NEW', $lead->getStatus());
        self::assertSame('34000', $lead->getCity());
        self::assertGreaterThan(0, $this->em->getRepository(Notification::class)->count(['recipient' => $admin, 'type' => 'lead']));

        // Envoi répété (même e-mail sous 24 h) : même réponse, pas de doublon.
        $this->envoyer(['email' => $email]);
        self::assertResponseRedirects('/#devis');
        self::assertSame(1, $this->leads($email));
    }

    public function testRobotsAndBadTokenStoreNothing(): void
    {
        $this->publier();
        $email = 'robot'.uniqid().'@exemple.test';
        $this->envoyer(['email' => $email, 'site_web' => 'http://spam.test']);
        self::assertResponseRedirects('/#devis');
        $this->envoyer(['email' => $email, 't' => (string) time()]);
        self::assertResponseRedirects('/#devis');
        $this->envoyer(['email' => $email, '_token' => 'faux']);
        self::assertResponseRedirects('/#devis');
        self::assertSame(0, $this->leads($email), 'Case piège, envoi trop rapide ou jeton faux : rien n’est gardé.');
    }

    public function testRateLimitPerConnection(): void
    {
        $this->publier();
        for ($i = 0; $i < 5; ++$i) {
            $this->envoyer(['email' => 'limite'.$i.uniqid().'@exemple.test']);
        }
        $dernier = 'limite-trop'.uniqid().'@exemple.test';
        $this->envoyer(['email' => $dernier]);
        $crawler = $this->client->followRedirect();
        self::assertStringContainsString('réessayer dans une heure', $crawler->filter('[data-vitrine-message]')->text());
        self::assertSame(0, $this->leads($dernier));
    }

    public function testOutOfZoneKeepsEmailOnlyWithConsent(): void
    {
        $this->publier(['zone' => '34']);
        $email = 'loin'.uniqid().'@exemple.test';
        $this->envoyer(['cp' => '75011', 'email' => $email, 'accord' => null, 'nom' => null]);
        self::assertResponseRedirects('/?cp=75011#devis');
        self::assertSame(0, $this->leads($email));

        $this->envoyer(['cp' => '75011', 'email' => $email, 'nom' => null]);
        self::assertResponseRedirects('/#devis');
        $lead = $this->em->getRepository(Lead::class)->findOneBy(['email' => $email]);
        self::assertNotNull($lead);
        self::assertSame('vitrine-hors-zone', $lead->getSource());
        self::assertNull($lead->getPhone());
    }

    /** Lot 11, partie 4 : « Réponse » jamais doublé, quelle que soit la majuscule tapée. */
    public function testPhraseDeReponseCorrecteMemeAvecUneMajuscule(): void
    {
        $cas = [
            'Dans la journée' => 'Réponse dans la journée',
            'dans la journée.' => 'Réponse dans la journée',
            'sous 24 h ouvrées' => 'Réponse sous 24 h ouvrées',
            'Réponse sous 24 h' => 'Réponse sous 24 h',
            'réponse rapide' => 'Réponse rapide',
            'REPONSE EN 1 H' => 'REPONSE EN 1 H',
            'SMS dans l’heure' => 'Réponse SMS dans l’heure',
        ];
        foreach ($cas as $saisi => $attendu) {
            self::assertSame($attendu, (new Vitrine())->setDelaiReponse($saisi)->getPhraseReponse(), $saisi);
        }
        self::assertNull((new Vitrine())->setDelaiReponse('  ')->getPhraseReponse());

        $this->publier(['delai' => 'Dans la journée']);
        $this->client->request('GET', '/');
        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Réponse dans la journée. Sans engagement.', $html);
        self::assertStringNotContainsString('Réponse Dans', $html);
    }

    /** LOT 12 (A4) : la confirmation reprend la phrase de la page, sans « Nous vous répondrons Réponse… ». */
    public function testConfirmationSansReponseEnDouble(): void
    {
        foreach (['Réponse sous 24 h' => 'Réponse sous 24 h.', 'dans la journée' => 'Réponse dans la journée.'] as $saisi => $attendu) {
            $this->em->getConnection()->executeStatement('DELETE FROM vitrine');
            $this->em->clear();
            $this->publier(['delai' => $saisi]);
            $this->envoyer(['telephone' => '06 39 98 00 '.random_int(10, 99), 'email' => 'test'.random_int(1000, 9999).'@exemple.test']);
            self::assertResponseRedirects('/#devis');
            $this->client->followRedirect();
            $message = $this->client->getCrawler()->filter('[data-vitrine-message]')->text();
            self::assertStringContainsString('Merci, votre demande est bien reçue. '.$attendu, $message, $saisi);
            self::assertStringNotContainsString('répondrons Réponse', $message);
        }
    }

    /** Lot 11, partie 4 : textes proposés en exemple seulement ; section cachée tant que rien n'est enregistré. */
    public function testPourquoiNousProposeMaisJamaisPublieSeul(): void
    {
        $this->publier();
        $this->login($this->createUser('ROLE_ADMIN'));
        $crawler = $this->client->request('GET', '/admin/vitrine');
        self::assertResponseIsSuccessful();
        $champs = $crawler->filter('#v-pourquoi input[name="pourquoi[]"]');
        self::assertCount(3, $champs);
        self::assertSame(Vitrine::POURQUOI_PROPOSES[0], $champs->eq(0)->attr('placeholder'));
        self::assertSame('', (string) $champs->eq(0)->attr('value'), 'proposé, pas rempli');
        self::assertCount(1, $crawler->filter('[data-reprendre-proposes="#v-pourquoi"]'));

        // Enregistrer sans rien écrire : rien n'est publié.
        $this->client->submit($crawler->filter('form[data-garde]')->form(['publiee' => '1']));
        self::assertSame([], $this->pourquoiEnBase());
        $this->client->request('GET', '/vitrine/apercu');
        self::assertCount(0, $this->client->getCrawler()->filter('#pourquoi'));
    }

    /** Trois points au plus (le reste est ignoré par le serveur), 160 caractères chacun : la section apparaît. */
    public function testPourquoiNousAfficheAuPlusTroisPoints(): void
    {
        $this->publier();
        $this->login($this->createUser('ROLE_ADMIN'));
        $crawler = $this->client->request('GET', '/admin/vitrine');
        $form = $crawler->filter('form[data-garde]')->form();
        $valeurs = $form->getPhpValues();
        $valeurs['pourquoi'] = ['Disponibles : nous répondons.', '', 'Une équipe soignée', 'Quatrième', str_repeat('x', 400)];
        $this->client->request('POST', '/admin/vitrine', $valeurs);
        $points = $this->pourquoiEnBase();
        self::assertSame(['Disponibles : nous répondons.', 'Une équipe soignée', 'Quatrième'], $points);
        $crawler = $this->client->request('GET', '/vitrine/apercu');
        self::assertCount(3, $crawler->filter('#pourquoi .vt-pourquoi li'));
        self::assertSame('Disponibles :', $crawler->filter('#pourquoi li strong')->text());
    }

    /** Lu directement en base : vider la mémoire de Doctrine entre deux requêtes du même test fausserait la suite. */
    private function pourquoiEnBase(): array
    {
        return json_decode((string) $this->em->getConnection()->fetchOne('SELECT pourquoi FROM vitrine WHERE id = 1'), true, 512, \JSON_THROW_ON_ERROR);
    }

    /** LOT 12 (retouche 6) : connexion toujours dans l'en-tête, même libellé dans le pied, retour au site depuis la connexion. */
    public function testConnexionDansLEnTeteEtRetourAuSite(): void
    {
        // Vitrine non publiée : pas de lien « Retour au site » (« / » ramènerait à la connexion).
        $crawler = $this->client->request('GET', '/login');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('[data-retour-site]'));

        $this->publier();
        $crawler = $this->client->request('GET', '/');
        self::assertResponseIsSuccessful();
        $bouton = $crawler->filter('.vt-haut [data-vitrine-connexion]');
        self::assertCount(1, $bouton, 'un seul bouton de connexion dans l’en-tête, hors du menu masqué');
        self::assertSame('/login', $bouton->attr('href'));
        self::assertSame('Connexion', trim($bouton->filter('.vt-haut__connexion-long')->text()));
        self::assertCount(1, $bouton->filter('svg'), 'icône de personne');
        self::assertCount(0, $bouton->filter('.vt-haut__connexion-court'), 'pas de « Démo » sur le vrai site');
        self::assertCount(0, $crawler->filter('.vt-haut__nav a[href="/login"]'), 'plus de doublon « Espace client » dans le menu');
        self::assertSame('Connexion', trim($crawler->filter('[data-pied-connexion]')->text()), 'même libellé dans le pied de page');
        self::assertStringNotContainsString('Espace client', (string) $this->client->getResponse()->getContent());

        $crawler = $this->client->request('GET', '/login');
        self::assertSame('/', $crawler->filter('[data-retour-site]')->attr('href'));
        self::assertStringContainsString('Retour au site', $crawler->filter('[data-retour-site]')->text());

        // Démonstration : « Essayer la démo », et « Démo » pour les écrans étroits (nom lu : « Essayer la démo »).
        (new \ReflectionProperty(\App\Service\Demo\DemoSite::class, 'actif'))->setValue(static::getContainer()->get(\App\Service\Demo\DemoSite::class), true);
        $crawler = $this->client->request('GET', '/');
        $bouton = $crawler->filter('.vt-haut [data-vitrine-connexion]');
        self::assertSame('Essayer la démo', trim($bouton->filter('.vt-haut__connexion-long')->text()));
        self::assertSame('Démo', trim($bouton->filter('.vt-haut__connexion-court')->text()));
        self::assertSame('true', $bouton->filter('.vt-haut__connexion-court')->attr('aria-hidden'));
        self::assertSame('Essayer la démo', trim($crawler->filter('[data-pied-connexion]')->text()));
    }

    /** LOT 12 (A1) : mentions et confidentialité sur leur propre page, plus sur l'accueil. */
    public function testMentionsLegalesSurUnePageSepareeEtPlusSurLAccueil(): void
    {
        // Non publiée : un visiteur va à la connexion ; l'administrateur voit un aperçu non indexé.
        $this->client->request('GET', '/mentions-legales');
        self::assertResponseRedirects('/login');
        $this->client->request('GET', '/a-propos-de-la-demo');
        self::assertResponseStatusCodeSame(404, 'pas de page « À propos de cette démo » sur le vrai site');

        $this->publier();
        $crawler = $this->client->request('GET', '/');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('#mentions, #confidentialite, .vt-mentions'), 'plus aucun bloc de mentions sur l’accueil');
        self::assertStringNotContainsString('Directeur de la publication', (string) $this->client->getResponse()->getContent());
        self::assertSame('/mentions-legales', $crawler->filter('[data-lien-infos]')->attr('href'));
        self::assertSame('Mentions légales et confidentialité', trim($crawler->filter('[data-lien-infos]')->text()));
        self::assertCount(0, $crawler->filter('a[href="#confidentialite"], a[href="#mentions"]'), 'aucune ancre orpheline');

        // Formulaire : la case d'accord renvoie vers la section confidentialité de la nouvelle page.
        $crawler = $this->client->request('GET', '/');
        self::assertGreaterThanOrEqual(1, $crawler->filter('.vt-accord a[href="/mentions-legales#confidentialite"]')->count());

        // Page publique, sans connexion, complète (même source : Paramètres et réglages de la vitrine).
        $crawler = $this->client->request('GET', '/mentions-legales');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#mentions', 'SIRET');
        self::assertSelectorTextContains('#mentions', 'Personne Test');
        self::assertSelectorTextContains('#mentions', 'Hébergeur Test');
        self::assertSelectorExists('#confidentialite');
        self::assertCount(0, $crawler->filter('[data-mentions-apercu]'));
        self::assertCount(0, $crawler->filter('meta[name="robots"]'), 'publiée : indexable');

        // La règle de publication ne change pas : une mention manque, la vitrine n'est plus publiée.
        $v = $this->vitrine();
        $v->setDirecteurPublication(null);
        $this->em->flush();
        $this->em->clear();
        static::getContainer()->get(\App\Service\Site\VitrineProvider::class)->reset();
        self::assertFalse(static::getContainer()->get(\App\Service\Site\VitrineProvider::class)->estPubliee(), 'publication refusée si une mention manque');
        $this->client->request('GET', '/mentions-legales');
        self::assertResponseRedirects('/login');
        $this->login($this->createUser('ROLE_ADMIN'));
        $crawler = $this->client->request('GET', '/mentions-legales');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-mentions-apercu]'));
        self::assertSame('noindex, nofollow', $this->client->getResponse()->headers->get('X-Robots-Tag'));
    }

    private function publier(array $o = []): void
    {
        $c = $this->entreprise();
        $c->setPhone('04 00 00 00 00')->setEmail('contact@exemple.test')->setAddress('1 rue de l’Exemple, 34000 Montpellier')->setSiret('000 000 000 00000');
        if (!$this->em->contains($c)) {
            $this->em->persist($c);
        }
        $v = new Vitrine();
        $v->setEditeur('Entreprise Test')->setDirecteurPublication('Personne Test')
            ->setHebergeurNom('Hébergeur Test')->setHebergeurAdresse('2 rue de l’Hébergeur')->setHebergeurTelephone('01 00 00 00 00')
            ->setZoneCodesPostaux($o['zone'] ?? null)->setPrestations($o['prestations'] ?? [])->setDelaiReponse($o['delai'] ?? null)->setPubliee(true);
        $this->em->persist($v);
        $this->em->flush();
        $this->em->clear();
    }

    /** @param array<string, ?string> $o */
    private function envoyer(array $o): void
    {
        $crawler = $this->client->request('GET', isset($o['cp']) ? '/?cp='.$o['cp'] : '/');
        $token = $crawler->filter('input[name="_token"]')->attr('value');
        $data = array_merge(['_token' => $token, 't' => (string) (time() - 10), 'cp' => '34000', 'nom' => 'Visiteur Test', 'telephone' => '', 'email' => '', 'besoin' => 'Ménage entre deux locations.', 'accord' => '1', 'site_web' => ''], $o);
        $this->client->request('POST', '/devis', array_filter($data, static fn ($v) => null !== $v));
    }

    private function leads(string $email): int
    {
        return $this->em->getRepository(Lead::class)->count(['email' => $email]);
    }

    private function vitrine(): Vitrine
    {
        $this->em->clear();

        return $this->em->find(Vitrine::class, Vitrine::SINGLE_ID) ?? new Vitrine();
    }

    private function entreprise(): CompanySettings
    {
        return $this->em->find(CompanySettings::class, CompanySettings::SINGLE_ID) ?? new CompanySettings();
    }
}
