<?php

namespace App\Tests\Functional\Acquisition;

use App\Entity\Lead;
use App\Service\Acquisition\ProchaineAction;
use App\Tests\Support\AppWebTestCase;

/** SUITE B2 : action suivante proposée après chaque échange ; raison obligatoire quand un prospect est perdu. */
final class ProchaineActionTest extends AppWebTestCase
{
    public function testSuggestionsParTypeEtResultat(): void
    {
        $p = static::getContainer()->get(ProchaineAction::class);
        self::assertSame('Envoyer un devis', $p->suggerer('CALL', 'POSITIVE')['libelle']);
        self::assertSame('Rappeler', $p->suggerer('CALL', 'NO_ANSWER')['libelle']);
        self::assertSame('Relancer par téléphone', $p->suggerer('EMAIL', null)['libelle']);
        self::assertSame('Relancer le devis', $p->suggerer('QUOTE', null)['libelle']);
        self::assertNull($p->suggerer('CALL', 'NEGATIVE'));
        self::assertNotSame('7', $p->suggerer('SMS', null)['date']->format('N'), 'jamais un dimanche');
        self::assertGreaterThan(new \DateTimeImmutable('today'), $p->suggerer('MEETING', null)['date']);
    }

    public function testEchangeSansDateProposeUneActionEtLaDateSaisiePasseAvant(): void
    {
        $this->login($this->createUser('ROLE_ADMIN'));
        $lead = $this->createLead(['status' => 'CONTACTED']);
        $crawler = $this->client->request('GET', '/acquisition/leads/'.$lead->getId().'/activity/new');
        $form = $crawler->filter('button.btn-submit')->form();
        $form['lead_activity[type]'] = 'CALL';
        $form['lead_activity[result]'] = 'POSITIVE';
        $this->client->submit($form);
        self::assertResponseRedirects();
        $this->em->clear();
        $l = $this->em->find(Lead::class, $lead->getId());
        self::assertSame('Envoyer un devis', $l->getNextAction());
        self::assertNotNull($l->getNextFollowUp());

        $crawler = $this->client->request('GET', '/acquisition/leads/'.$lead->getId().'/activity/new');
        $form = $crawler->filter('button.btn-submit')->form();
        $form['lead_activity[type]'] = 'EMAIL';
        $form['lead_activity[followUpDate]'] = '2030-05-06';
        $this->client->submit($form);
        $this->em->clear();
        self::assertSame('2030-05-06', $this->em->find(Lead::class, $lead->getId())->getNextFollowUp()->format('Y-m-d'));
    }

    public function testPerduDemandeUneRaisonPartout(): void
    {
        $this->login($this->createUser('ROLE_ADMIN'));
        $lead = $this->createLead(['status' => 'CONTACTED', 'setters' => ['setNextFollowUp' => new \DateTime('+2 days')]]);

        // Échange « Négatif » sans note : refusé.
        $crawler = $this->client->request('GET', '/acquisition/leads/'.$lead->getId().'/activity/new');
        $form = $crawler->filter('button.btn-submit')->form();
        $form['lead_activity[type]'] = 'CALL';
        $form['lead_activity[result]'] = 'NEGATIVE';
        $this->client->submit($form);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Indiquez pourquoi ce prospect est perdu.', (string) $this->client->getResponse()->getContent());

        // Tableau en colonnes : sans raison, 400 ; avec raison, gardée.
        $this->client->request('POST', '/acquisition/leads/'.$lead->getId().'/kanban-status', [], [], ['HTTP_X-CSRF-Token' => $this->csrf('lead_kanban'), 'CONTENT_TYPE' => 'application/json'], json_encode(['status' => 'LOST']));
        self::assertResponseStatusCodeSame(400);
        $this->client->request('POST', '/acquisition/leads/'.$lead->getId().'/kanban-status', [], [], ['HTTP_X-CSRF-Token' => $this->csrf('lead_kanban'), 'CONTENT_TYPE' => 'application/json'], json_encode(['status' => 'LOST', 'raison' => 'A déjà un prestataire']));
        self::assertResponseIsSuccessful();
        $this->em->clear();
        $l = $this->em->find(Lead::class, $lead->getId());
        self::assertSame('LOST', $l->getStatus());
        self::assertSame('A déjà un prestataire', $l->getLostReason());
        self::assertNull($l->getNextFollowUp(), 'perdu : plus de relance');

        // Fiche modifiée vers « Perdu » sans raison : refusé.
        $autre = $this->createLead(['status' => 'CONTACTED']);
        $crawler = $this->client->request('GET', '/acquisition/leads/'.$autre->getId().'/edit');
        $form = $crawler->filter('button.btn-submit')->form();
        $form['lead[status]'] = 'LOST';
        $this->client->submit($form);
        self::assertResponseStatusCodeSame(422);
        $this->em->clear();
        self::assertSame('CONTACTED', $this->em->find(Lead::class, $autre->getId())->getStatus());
    }
}
