<?php

namespace App\Tests\Functional\Acquisition;

use App\Service\Acquisition\AFaireAujourdhui;
use App\Tests\Support\AppWebTestCase;

/** SUITE B1 : l'ordre, la raison et l'action de chaque ligne ; un prospect une seule fois. */
final class AFaireAujourdhuiTest extends AppWebTestCase
{
    public function testOrdreRaisonEtUneSeuleAction(): void
    {
        $jour = new \DateTimeImmutable('today');
        $vitrine = $this->createLead(['type' => 'individual', 'setters' => ['setSource' => 'vitrine']]);
        $horsZone = $this->createLead(['status' => 'OUT_OF_AREA', 'setters' => ['setSource' => 'vitrine-hors-zone']]);
        $retard = $this->createLead(['status' => 'CONTACTED', 'setters' => ['setNextFollowUp' => new \DateTime('-3 days')]]);
        $duJour = $this->createLead(['status' => 'DISCUSSION', 'phone' => '', 'setters' => ['setPhone' => null, 'setNextFollowUp' => new \DateTime('today')]]);
        $plusTard = $this->createLead(['status' => 'CONTACTED', 'setters' => ['setNextFollowUp' => new \DateTime('+5 days')]]);
        $sansReponse = $this->createLead(['status' => 'QUOTE_SENT', 'setters' => ['setNextFollowUp' => new \DateTime('+10 days')]]);
        $d1 = $this->createDevis($sansReponse);
        $d1->setStatus('envoye')->setSentAt($jour->modify('-30 days'));
        $expire = $this->createLead(['status' => 'QUOTE_SENT', 'setters' => ['setNextFollowUp' => new \DateTime('+10 days')]]);
        $d2 = $this->createDevis($expire);
        $d2->setStatus('envoye')->setSentAt(new \DateTimeImmutable())->setValableJusquAu($jour->modify('+3 days'));
        $sansAction = $this->createLead(['status' => 'CONTACTED']);
        $client = $this->createLead(['status' => 'CLIENT']);
        $perdu = $this->createLead(['status' => 'LOST']);
        $nePlus = $this->createLead(['status' => 'CONTACTED', 'setters' => ['setDoNotContact' => true]]);
        $this->em->flush();

        $mesIds = array_map(static fn ($l) => $l->getId(), [$vitrine, $horsZone, $retard, $duJour, $plusTard, $sansReponse, $expire, $sansAction, $client, $perdu, $nePlus]);
        $lignes = array_values(array_filter(static::getContainer()->get(AFaireAujourdhui::class)->lignes(), static fn ($l) => in_array($l['lead']->getId(), $mesIds, true)));
        $parLead = [];
        foreach ($lignes as $l) {
            self::assertArrayNotHasKey($l['lead']->getId(), $parLead, 'un prospect une seule fois');
            $parLead[$l['lead']->getId()] = $l;
        }

        // La route JSON (administrateur seulement) renvoie les mêmes lignes, avec l'adresse de l'action.
        $this->login($this->createUser('ROLE_ADMIN'));
        $this->client->request('GET', '/acquisition/a-faire.json');
        self::assertResponseIsSuccessful();
        $json = array_values(array_filter(json_decode((string) $this->client->getResponse()->getContent(), true), static fn ($l) => in_array($l['prospect']['id'], $mesIds, true)));
        self::assertSame('/acquisition/devis/apercu/'.$d1->getId(), $json[3]['action']['url']);

        self::assertSame(['vitrine', 'relance_retard', 'relance_jour', 'devis_sans_reponse', 'devis_expire', 'sans_action'], array_map(static fn ($l) => $l['type'], $lignes));
        self::assertStringContainsString('Demande reçue par la vitrine', $parLead[$vitrine->getId()]['raison']);
        self::assertSame('Répondre', $parLead[$vitrine->getId()]['action']['libelle']);
        self::assertStringContainsString('3 jours de retard', $parLead[$retard->getId()]['raison']);
        self::assertSame('Appeler', $parLead[$retard->getId()]['action']['libelle']);
        self::assertSame('Écrire', $parLead[$duJour->getId()]['action']['libelle'], 'sans téléphone : écrire');
        self::assertSame('devis_apercu', $parLead[$sansReponse->getId()]['action']['route']);
        self::assertSame($d1->getId(), $parLead[$sansReponse->getId()]['action']['params']['id']);
        self::assertStringContainsString('valable jusqu’au', $parLead[$expire->getId()]['raison']);
        self::assertSame('Prévoir la prochaine action', $parLead[$sansAction->getId()]['action']['libelle']);
        foreach ([$horsZone, $plusTard, $client, $perdu, $nePlus] as $absent) {
            self::assertArrayNotHasKey($absent->getId(), $parLead);
        }
    }
}
