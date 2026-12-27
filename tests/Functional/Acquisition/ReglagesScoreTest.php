<?php

namespace App\Tests\Functional\Acquisition;

use App\Entity\CompanySettings;
use App\Entity\Lead;
use App\Tests\Support\AppWebTestCase;

/** SUITE B3 : réglages du score dans Paramètres, aperçu sans rien enregistrer, puis recalcul. */
final class ReglagesScoreTest extends AppWebTestCase
{
    public function testReglagesApercuPuisRecalcul(): void
    {
        $this->login($this->createUser('ROLE_ADMIN'));
        $lead = $this->createLead(['city' => 'Uzès', 'score' => 0]);

        $this->client->request('GET', '/acquisition/score/reglages');
        self::assertResponseIsSuccessful();
        $json = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertSame(50, $json['reglages']['categories']['Airbnb'], 'points par défaut inchangés');

        // Sans jeton : refusé.
        $this->client->request('POST', '/acquisition/score/reglages', [], [], ['CONTENT_TYPE' => 'application/json'], json_encode(['villes' => ['Uzès']]));
        self::assertResponseStatusCodeSame(403);

        $this->client->request('POST', '/acquisition/score/reglages', [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X-CSRF-Token' => $json['csrf']],
            json_encode(['villes' => ['Uzès', ''], 'points_ville' => 25, 'inconnu' => 1]));
        self::assertResponseIsSuccessful();
        $this->em->clear();
        $r = $this->em->find(CompanySettings::class, CompanySettings::SINGLE_ID)?->getScoreReglages();
        self::assertSame(['Uzès'], $r['villes']);
        self::assertSame(25, $r['points_ville']);
        self::assertArrayNotHasKey('inconnu', $r);

        // Aperçu : le score changerait, rien n'est enregistré.
        $this->client->request('GET', '/acquisition/score/apercu-recalcul');
        $apercu = json_decode((string) $this->client->getResponse()->getContent(), true);
        $moi = array_values(array_filter($apercu['exemples'], static fn ($e) => $e['id'] === $lead->getId()));
        self::assertSame([0, 25], [$moi[0]['avant'], $moi[0]['apres']]);
        $this->em->clear();
        self::assertSame(0, $this->em->find(Lead::class, $lead->getId())->getScore());

        // Fiche : explication en français avec la vraie ville réglée.
        $this->client->request('GET', '/acquisition/leads/'.$lead->getId());
        self::assertSelectorTextContains('.score-detail', 'Ville de la zone');

        // Recalcul : appliqué.
        $this->client->request('POST', '/acquisition/leads/rescore-all', ['_token' => $this->csrf('lead_rescore_all')]);
        $this->em->clear();
        self::assertSame(25, $this->em->find(Lead::class, $lead->getId())->getScore());
    }
}
