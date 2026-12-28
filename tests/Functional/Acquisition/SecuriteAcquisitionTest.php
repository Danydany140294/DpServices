<?php

namespace App\Tests\Functional\Acquisition;

use App\Entity\ActivityLog;
use App\Entity\Lead;
use App\Entity\ModeleMessage;
use App\Tests\Support\AppWebTestCase;

/** SUITE B12 : chaque nouvelle action qui modifie refuse un appel sans jeton CSRF, et laisse une trace dans l'historique. */
final class SecuriteAcquisitionTest extends AppWebTestCase
{
    public function testSansJetonRienNeChange(): void
    {
        $this->login($this->createUser('ROLE_ADMIN'));
        $a = $this->createLead(['status' => 'CONTACTED']);
        $b = $this->createLead();
        $m = (new ModeleMessage())->setNom('Modèle fictif')->setCorps('Bonjour');
        $this->em->persist($m);
        $this->em->flush();
        $json = ['CONTENT_TYPE' => 'application/json'];
        foreach ([
            ['/acquisition/score/reglages', $json, '{"points_ville": 99}'],
            ['/acquisition/leads/'.$a->getId().'/fusion/'.$b->getId(), [], null],
            ['/acquisition/modeles', $json, '{"nom": "X", "corps": "Y"}'],
            ['/acquisition/modeles/'.$m->getId().'/supprimer', [], null],
            ['/acquisition/leads/'.$a->getId().'/effacer', [], null],
            ['/acquisition/leads/'.$a->getId().'/convert', [], null],
            ['/acquisition/leads/'.$a->getId().'/kanban-status', $json, '{"status": "LOST", "raison": "x"}'],
        ] as [$url, $entetes, $corps]) {
            $this->client->request('POST', $url, [], [], $entetes, $corps);
            self::assertResponseStatusCodeSame(403, $url);
        }
        $this->em->clear();
        self::assertSame('CONTACTED', $this->em->find(Lead::class, $a->getId())->getStatus());
        self::assertNotNull($this->em->find(Lead::class, $b->getId()));
        self::assertNotNull($this->em->find(ModeleMessage::class, $m->getId()));
    }

    public function testHistoriqueDesChangements(): void
    {
        $this->login($this->createUser('ROLE_ADMIN'));
        $lead = $this->createLead(['status' => 'CONTACTED']);
        $this->client->request('POST', '/acquisition/leads/'.$lead->getId().'/kanban-status', [], [],
            ['HTTP_X-CSRF-Token' => $this->csrf('lead_kanban'), 'CONTENT_TYPE' => 'application/json'], json_encode(['status' => 'DISCUSSION']));
        self::assertResponseIsSuccessful();
        $trace = $this->em->getRepository(ActivityLog::class)->findOneBy(['action' => 'Statut changé via Kanban'], ['id' => 'DESC']);
        self::assertNotNull($trace);
        self::assertStringContainsString((string) $lead->getCompanyName(), (string) $trace->getDescription());
    }
}
