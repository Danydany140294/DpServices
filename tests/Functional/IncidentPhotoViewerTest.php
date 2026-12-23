<?php

namespace App\Tests\Functional;

use App\Entity\CleaningRequest;
use App\Entity\Incident;
use App\Tests\Support\AppWebTestCase;

/** Session 3, point 22 : la photo d'un problème s'ouvre dans la page, avec « Fermer » ; sa protection ne change pas. */
final class IncidentPhotoViewerTest extends AppWebTestCase
{
    public function testPhotoOpensInPageViewer(): void
    {
        $agent = $this->createUser('ROLE_CLEANER');
        $m = $this->createMission($this->createProperty($this->createUser('ROLE_OWNER')), $agent, CleaningRequest::STATUS_VALIDATED, new \DateTime('today'));
        $i = (new Incident())->setMission($m)->setReporter($agent)->setDescription('Fuite')->setPhoto('vue.png');
        $this->em->persist($i);
        $this->em->flush();

        $this->login($this->createUser('ROLE_ADMIN'));
        $crawler = $this->client->request('GET', '/admin/incidents');
        $link = $crawler->filter('a[data-photo-viewer]');
        self::assertCount(1, $link);
        self::assertSame('/incidents/'.$i->getId().'/photo', $link->attr('href'));
        self::assertNull($link->attr('target'), 'plus d\'ouverture dans un nouvel onglet');
        $viewer = $crawler->filter('dialog#photo-viewer');
        self::assertCount(1, $viewer);
        self::assertStringContainsString('Fermer', $viewer->text());

        // Protection inchangée : un propriétaire ou un autre agent n'y a pas accès.
        $this->login($this->createUser('ROLE_OWNER'));
        $this->client->request('GET', '/incidents/'.$i->getId().'/photo');
        self::assertResponseStatusCodeSame(403);
        $this->login($this->createUser('ROLE_CLEANER'));
        $this->client->request('GET', '/incidents/'.$i->getId().'/photo');
        self::assertResponseStatusCodeSame(403);
    }
}
