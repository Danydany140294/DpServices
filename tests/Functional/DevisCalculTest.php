<?php

namespace App\Tests\Functional;

use App\Entity\Devis;
use App\Tests\Support\AppWebTestCase;

/** Point E25 : le devis enregistré ne bouge plus ; « sur devis » refusé côté serveur. */
final class DevisCalculTest extends AppWebTestCase
{
    public function testPriceChangeAfterCreationDoesNotChangeOldQuote(): void
    {
        $this->login($this->createUser('ROLE_ADMIN'));
        $lead = $this->createLead();
        $tarif = $this->createTarif(45.0);
        $this->client->request('POST', '/acquisition/devis/nouveau/'.$lead->getId(), [
            '_token' => $this->csrf('devis_nouveau'.$lead->getId()), 'tarif_id' => [$tarif->getId()], 'quantite' => [3], 'discount' => '5,5',
        ]);
        $devis = $this->em->getRepository(Devis::class)->findOneBy(['lead' => $lead->getId()]);
        self::assertNotNull($devis);

        $tarif = $this->reload($tarif);
        $tarif->setPrix(99.0);
        $this->em->flush();

        $this->client->request('GET', '/acquisition/devis/apercu/'.$devis->getId());
        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('45,00 €', $html, 'prix unitaire d\'origine');
        self::assertStringContainsString('129,50 €', $html, '3 × 45 − 5,50');
        self::assertStringNotContainsString('99,00', $html);
        $devis = $this->reload($devis);
        self::assertEqualsWithDelta(135.0, $devis->getTotal(), 0.001);
        self::assertEqualsWithDelta(5.5, $devis->getDiscount(), 0.001);
    }

    public function testSurDevisServiceRefusedEvenIfPostedDirectly(): void
    {
        $this->login($this->createUser('ROLE_ADMIN'));
        $lead = $this->createLead();
        $tarif = $this->createTarif(0.0);
        $tarif->setSurDevis(true);
        $this->em->flush();
        $this->client->request('POST', '/acquisition/devis/nouveau/'.$lead->getId(), [
            '_token' => $this->csrf('devis_nouveau'.$lead->getId()), 'tarif_id' => [$tarif->getId()], 'quantite' => [1],
        ]);
        self::assertCount(0, $this->em->getRepository(Devis::class)->findBy(['lead' => $lead->getId()]));
    }
}
