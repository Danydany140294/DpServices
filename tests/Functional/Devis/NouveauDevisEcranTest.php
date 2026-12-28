<?php

namespace App\Tests\Functional\Devis;

use App\Entity\Devis;
use App\Tests\Support\AppWebTestCase;

/** Q4 a « Une page, total collé en bas » : client pré-rempli, une ligne par tarif, quantité, envoi du vrai formulaire. */
final class NouveauDevisEcranTest extends AppWebTestCase
{
    public function testUnePageEtLeFormulaireCreeLeBrouillon(): void
    {
        $lead = $this->createLead(['setters' => ['setCompanyName' => 'Client Exemple (fictif)']]);
        $tarif = $this->createTarif(40.0);
        $this->em->flush();
        $this->login($this->createUser('ROLE_ADMIN'));
        $crawler = $this->client->request('GET', '/acquisition/devis/nouveau/'.$lead->getId());
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.aq-carte', 'Client Exemple (fictif)');
        self::assertSelectorExists('[data-devis-recherche]');
        self::assertSelectorCount(1, '.aq .btn--principal');
        self::assertSelectorTextContains('.aq-collant--total .btn--principal', 'Voir l’aperçu');
        $ligne = $crawler->filter('[data-devis-ligne][data-id="'.$tarif->getId().'"]');
        self::assertCount(1, $ligne);
        self::assertSame('Quantité : '.$tarif->getNom(), $ligne->filter('[data-devis-qte]')->attr('aria-label'));

        $form = $crawler->filter('#devis-form')->form();
        $this->client->request('POST', '/acquisition/devis/nouveau/'.$lead->getId(), ['_token' => $form['_token']->getValue(), 'tarif_id' => [$tarif->getId()], 'quantite' => [$tarif->getId() => 3]]);
        $devis = $this->em->getRepository(Devis::class)->findOneBy(['lead' => $lead]);
        self::assertNotNull($devis);
        self::assertResponseRedirects('/acquisition/devis/apercu/'.$devis->getId());
        self::assertSame('brouillon', $devis->getStatus());
        self::assertEqualsWithDelta(120.0, (float) $devis->getTotal(), 0.001);
    }
}
