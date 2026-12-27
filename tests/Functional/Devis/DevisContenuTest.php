<?php

namespace App\Tests\Functional\Devis;

use App\Entity\CompanySettings;
use App\Entity\Devis;
use App\Entity\DevisLigne;
use App\Entity\Lead;
use App\Service\Devis\DevisNumero;
use App\Service\DevisPdfService;
use App\Tests\Support\AppWebTestCase;
use Twig\Environment;

/**
 * Partie 2 a (28/12/2026) : contenu du devis. Numéro DEV-AAAA-NNN unique, seulement ce qui est rempli,
 * « Prix » sans « HT » quand la TVA ne s'applique pas, prix unitaire et total par ligne, validité,
 * logement, conditions figées, « Bon pour accord », alerte avant envoi, anciens devis intacts.
 */
final class DevisContenuTest extends AppWebTestCase
{
    /** @var array<string, mixed> */
    private array $avant = [];

    protected function setUp(): void
    {
        parent::setUp();
        $c = $this->reglages();
        $this->avant = [$c->getName(), $c->getAddress(), $c->getSiret(), $c->getPhone(), $c->getEmail(), $c->getVatMention(), $c->getQuoteConditions()];
    }

    protected function tearDown(): void
    {
        try {
            if ($this->em->isOpen()) {
                $c = $this->reglages();
                [$n, $a, $s, $p, $e, $v, $q] = $this->avant;
                $c->setName((string) $n)->setAddress($a)->setSiret($s)->setPhone($p)->setEmail($e)->setVatMention($v)->setQuoteConditions($q);
                $this->em->flush();
            }
        } finally {
            parent::tearDown();
        }
    }

    private function reglages(): CompanySettings
    {
        $c = $this->em->find(CompanySettings::class, CompanySettings::SINGLE_ID);
        if (null === $c) {
            $c = new CompanySettings();
            $this->em->persist($c);
            $this->em->flush();
        }

        return $c;
    }

    private function creer(Lead $lead, array $plus = []): Devis
    {
        $tarif = $this->createTarif(45.0);
        $this->client->request('POST', '/acquisition/devis/nouveau/'.$lead->getId(), array_merge([
            '_token' => $this->csrf('devis_nouveau'.$lead->getId()), 'tarif_id' => [$tarif->getId()], 'quantite' => [$tarif->getId() => 2],
        ], $plus));
        $reponse = $this->client->getResponse();
        $this->em->clear();
        $d = $this->em->getRepository(Devis::class)->findOneBy(['lead' => $lead->getId()], ['id' => 'DESC']);
        self::assertNotNull($d, 'devis créé : '.$reponse->getStatusCode().' '.$reponse->headers->get('Location').' '.mb_substr(strip_tags((string) $reponse->getContent()), 0, 400));

        return $d;
    }

    private function html(Devis $d): string
    {
        $pdf = static::getContainer()->get(DevisPdfService::class);

        return static::getContainer()->get(Environment::class)->render('devis/pdf.html.twig', $pdf->variables($d));
    }

    /** Devis B : mise en page réservée au bas de page, en-tête de tableau répété, total et signature d'un seul bloc, aperçu identique. */
    public function testDevisBMiseEnPageEtApercuIdentique(): void
    {
        $this->login($this->createUser('ROLE_ADMIN'));
        $d = $this->creer($this->createLead());
        $html = $this->html($d);
        self::assertStringContainsString('@page { margin: 12mm 14mm 22mm; }', $html, 'marge basse réservée au bas de page');
        self::assertMatchesRegularExpression('#<body>\s*(\{\#.*?\#\}\s*)?(<!--.*?-->\s*)?<div class="dv-pied" style="position: fixed;#s', $html, 'bas de page directement dans la page (répété par Dompdf)');
        self::assertStringContainsString('<thead>', $html);
        self::assertStringContainsString('.dv .dv-lignes tr { page-break-inside: avoid; }', $html);
        self::assertStringContainsString('.dv .dv-fin { page-break-inside: avoid; }', $html);
        $fin = mb_substr($html, (int) mb_strpos($html, '<div class="dv-fin">'));
        self::assertStringContainsString('Bon pour accord', $fin, 'signature dans le même bloc que le total');
        self::assertStringContainsString('Total', $fin);

        $crawler = $this->client->request('GET', '/acquisition/devis/apercu/'.$d->getId());
        self::assertResponseIsSuccessful();
        $cadre = $crawler->filter('iframe.dv-cadre');
        self::assertCount(1, $cadre);
        self::assertSame('allow-same-origin', $cadre->attr('sandbox'), 'aucun script dans le document');
        $doc = (string) $cadre->attr('srcdoc');
        foreach ([(string) $d->getNumero(), 'Bon pour accord', '90,00 €', 'class="dv-lignes"', 'class="dv-bandeau"'] as $attendu) {
            self::assertStringContainsString($attendu, $doc, $attendu);
        }
    }

    public function testNumeroSuiviParAnneeEtJamaisDeuxFois(): void
    {
        $this->login($this->createUser('ROLE_ADMIN'));
        $a = $this->creer($this->createLead());
        $b = $this->creer($this->createLead());
        $annee = (new \DateTimeImmutable())->format('Y');
        self::assertMatchesRegularExpression('/^DEV-'.$annee.'-\d{3,}$/', (string) $a->getNumero());
        self::assertSame((int) substr((string) $a->getNumero(), 9) + 1, (int) substr((string) $b->getNumero(), 9));

        // Deux attributions dans deux transactions : deux numéros différents.
        $num = static::getContainer()->get(DevisNumero::class);
        $vus = [];
        foreach ([1, 2] as $i) {
            $d = $this->createDevis($this->createLead());
            $this->em->wrapInTransaction(function () use ($num, $d, &$vus): void {
                $vus[] = $num->attribuer($d);
                $this->em->flush();
            });
        }
        self::assertNotSame($vus[0], $vus[1]);
    }

    public function testContenuCompletSansLigneVideEtPrixSansHtSansTva(): void
    {
        $c = $this->reglages();
        $c->setName('Entreprise Fictive Test')->setAddress('1 rue de l’Exemple, 34000 Montpellier')->setSiret('000 000 000 00000')
            ->setPhone('04 00 00 00 00')->setEmail('contact@exemple.test')->setVatMention('TVA non applicable, art. 293 B du CGI')
            ->setQuoteConditions('Paiement à réception de facture.');
        $this->em->flush();
        $this->login($this->createUser('ROLE_ADMIN'));
        $lead = $this->createLead(['setters' => ['setPhone' => null]]);
        $d = $this->creer($lead, ['logement_adresse' => '3 avenue Fictive', 'logement_surface' => '58', 'date_prevue' => '2027-02-14']);
        $html = $this->html($d);

        foreach (['Entreprise Fictive Test', '1 rue de l’Exemple', 'SIRET 000 000 000 00000', '04 00 00 00 00', 'contact@exemple.test', (string) $d->getNumero(),
            'Valable jusqu’au', '3 avenue Fictive', '58 m²', '14/02/2027', 'Paiement à réception de facture.', 'Bon pour accord', 'Prix unitaire', '45,00 €', '90,00 €'] as $attendu) {
            self::assertStringContainsString($attendu, $html, $attendu);
        }
        self::assertStringNotContainsString('HT', $html, 'TVA non applicable : « Prix », jamais « Prix HT »');
        self::assertDoesNotMatchRegularExpression('#<br>\s*<br>#', $html, 'aucune ligne vide');
        self::assertSame((new \DateTimeImmutable('today'))->modify('+'.$c->getQuoteValidityDays().' days')->format('Y-m-d'), $d->getValableJusquAu()?->format('Y-m-d'));

        // Les conditions sont figées : les changer ensuite ne modifie pas ce devis.
        $c = $this->reglages();
        $c->setQuoteConditions('Nouvelles conditions');
        $this->em->flush();
        self::assertStringContainsString('Paiement à réception de facture.', $this->html($this->reload($d)));

        // Réglages lus une fois par requête : on change la mention sur l'objet que le service garde.
        static::getContainer()->get(\App\Service\Company\CompanySettingsProvider::class)->get()->setVatMention('TVA 20 %');
        self::assertStringContainsString('Prix unitaire HT', $this->html($this->reload($d)));
    }

    public function testDonneesInvalidesRefuseesRienCree(): void
    {
        $this->login($this->createUser('ROLE_ADMIN'));
        $lead = $this->createLead();
        $tarif = $this->createTarif(45.0);
        foreach ([['logement_surface' => '-3'], ['logement_surface' => 'grand'], ['date_prevue' => '2027-02-31']] as $mauvais) {
            $this->client->request('POST', '/acquisition/devis/nouveau/'.$lead->getId(), array_merge(['_token' => $this->csrf('devis_nouveau'.$lead->getId()), 'tarif_id' => [$tarif->getId()], 'quantite' => [$tarif->getId() => 1]], $mauvais));
        }
        self::assertCount(0, $this->em->getRepository(Devis::class)->findBy(['lead' => $lead->getId()]));
    }

    public function testAncienDevisLisibleAvecSonNumeroEtSesMontants(): void
    {
        $d = $this->createDevis($this->createLead());
        $l = (new DevisLigne())->setDevis($d)->setTarifPrestation($this->createTarif(33.5))->setQuantite(3)->setPrixUnitaire(33.5)->setLibelle('Ancienne prestation')->setUnite('passage');
        $d->addDevisLigne($l);
        $this->em->persist($l);
        $d->setTotal(100.5);
        $this->em->flush();
        $html = $this->html($this->reload($d));
        self::assertStringContainsString('N° '.$d->getId(), $html);
        self::assertStringContainsString('33,50 €', $html);
        self::assertStringContainsString('100,50 €', $html);
        self::assertStringContainsString('Ancienne prestation', $html);
    }

    public function testAlerteAvantEnvoiSiCoordonneesIncompletes(): void
    {
        $c = $this->reglages();
        $c->setSiret(null)->setAddress(null);
        $this->em->flush();
        $this->login($this->createUser('ROLE_ADMIN'));
        $d = $this->createDevis($this->createLead());
        $crawler = $this->client->request('GET', '/acquisition/devis/apercu/'.$d->getId());
        self::assertResponseIsSuccessful();
        $alerte = $crawler->filter('[data-coordonnees-manquantes]')->text();
        self::assertStringContainsString('SIRET', $alerte);
        self::assertStringContainsString('adresse', $alerte);
        self::assertStringContainsString('il manque', (string) $crawler->filter('form[action$="/envoyer/'.$d->getId().'"]')->attr('data-confirm'));

        $c = $this->reglages();
        $c->setSiret('000 000 000 00000')->setAddress('1 rue de l’Exemple')->setName('Entreprise Test')->setPhone('04 00 00 00 00')->setEmail('contact@exemple.test');
        $this->em->flush();
        $crawler = $this->client->request('GET', '/acquisition/devis/apercu/'.$d->getId());
        self::assertCount(0, $crawler->filter('[data-coordonnees-manquantes]'));
    }
}
