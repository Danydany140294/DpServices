<?php

namespace App\Tests\Functional\Mission;

use App\Entity\CleaningRequest;
use App\Entity\Incident;
use App\Tests\Support\AppWebTestCase;

/** Session 3, point 6 (décision) : un problème signalé est visible par l'admin et par l'agent qui l'a écrit, jamais par le propriétaire. */
final class IncidentVisibilityTest extends AppWebTestCase
{
    public function testOnlyAdminAndReporterSeeTheIncident(): void
    {
        $owner = $this->createUser('ROLE_OWNER');
        $first = $this->createUser('ROLE_CLEANER');
        $second = $this->createUser('ROLE_CLEANER');
        $m = $this->createMission($this->createProperty($owner, ['name' => 'Villa Suivi']), $first, CleaningRequest::STATUS_VALIDATED, new \DateTime('today'));
        $incident = (new Incident())->setMission($m)->setReporter($first)->setType('breakage')->setDescription('Miroir fêlé dans l\'entrée.')->setPhoto('absente.png');
        $this->em->persist($incident);
        $this->em->flush();

        // L'auteur retrouve son signalement.
        $this->login($first);
        $this->client->request('GET', '/cleaner/missions/'.$m->getId().'/incident');
        self::assertStringContainsString('Déjà signalé sur cette mission', (string) $this->client->getResponse()->getContent());

        // La mission passe à un autre agent : il ne voit pas le signalement du premier.
        $m = $this->em->find(CleaningRequest::class, $m->getId());
        $m->setAssignedCleaner($this->em->find($second::class, $second->getId()));
        $this->em->flush();
        $this->login($second);
        $this->client->request('GET', '/cleaner/missions/'.$m->getId().'/incident');
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('Déjà signalé sur cette mission', (string) $this->client->getResponse()->getContent());
        $this->client->request('GET', '/incidents/'.$incident->getId().'/photo');
        self::assertResponseStatusCodeSame(403);

        // Le propriétaire : ni la liste, ni la photo, ni la description sur ses pages.
        $this->login($owner);
        $this->client->request('GET', '/admin/incidents');
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', '/incidents/'.$incident->getId().'/photo');
        self::assertResponseStatusCodeSame(403);
        foreach (['/owner', '/owner/requests', '/owner/properties'] as $url) {
            $this->client->request('GET', $url);
            self::assertStringNotContainsString('Miroir fêlé', (string) $this->client->getResponse()->getContent(), $url);
        }
    }
}
