<?php

namespace App\Tests\Functional;

use App\Entity\ActivityLog;
use App\Entity\CleaningRequest;
use App\Tests\Support\AppWebTestCase;

/** Session 3, point 29 : historique avec lien vers la mission, filtres simples, pages au-delà de 100 lignes, libellé SMS clair. */
final class ActivityLogPageTest extends AppWebTestCase
{
    private function log(string $action, ?string $subject = null, ?string $description = null, ?\DateTimeImmutable $at = null, $author = null): ActivityLog
    {
        $l = (new ActivityLog())->setAction($action)->setSubject($subject)->setDescription($description)->setAuthor($author);
        $l->setCreatedAt($at ?? new \DateTimeImmutable());
        $this->em->persist($l);

        return $l;
    }

    public function testMissionLinkFiltersAndPagination(): void
    {
        $admin = $this->createUser('ROLE_ADMIN', ['firstname' => 'Alice', 'lastname' => 'Martin']);
        $m = $this->createMission($this->createProperty($this->createUser('ROLE_OWNER')), null, CleaningRequest::STATUS_PENDING, new \DateTime('+2 days'));
        for ($i = 0; $i < 120; ++$i) {
            $this->log('Action en masse', null, 'ligne '.$i, new \DateTimeImmutable('-'.($i + 10).' minutes'));
        }
        $this->log('Demande validée', 'Mission n° '.$m->getId().' (Studio)', null, new \DateTimeImmutable('-1 minute'), $admin);
        $this->log('Logement modifié', 'Logement n° 4242', null, new \DateTimeImmutable('-3 days'));
        $this->em->flush();
        $this->login($admin);

        $crawler = $this->client->request('GET', '/admin/logs');
        self::assertResponseIsSuccessful();
        $link = $crawler->filter('a[href="/admin/requests?focus='.$m->getId().'"]');
        self::assertCount(1, $link, 'lien vers la mission');
        self::assertSame('122', trim($crawler->filter('.users-count')->text()), 'total, pas la page');
        self::assertCount(1, $crawler->filter('.pagination, nav.pagination, .knp-pagination, ul.pagination'));

        $crawler = $this->client->request('GET', '/admin/logs?page=3');
        self::assertCount(22, $crawler->filter('.journal-l'), '50 par page : la page 3 a les 22 dernières lignes');

        $crawler = $this->client->request('GET', '/admin/logs?action=Demande+valid%C3%A9e');
        self::assertCount(1, $crawler->filter('.journal-l'));
        $crawler = $this->client->request('GET', '/admin/logs?author='.$admin->getId());
        self::assertCount(1, $crawler->filter('.journal-l'));
        $crawler = $this->client->request('GET', '/admin/logs?date='.(new \DateTimeImmutable('-3 days'))->format('Y-m-d'));
        self::assertStringContainsString('Logement modifié', $crawler->filter('.journal')->text());
        self::assertStringNotContainsString('Action en masse', $crawler->filter('.journal')->text());

        // Le lien mène bien à la mission, mise en évidence sur sa page.
        $crawler = $this->client->request('GET', '/admin/requests?focus='.$m->getId());
        self::assertCount(1, $crawler->filter('.dem-c.is-highlighted[data-mission-id="'.$m->getId().'"]'));
    }

    public function testMissionStepsAreLinkedToTheirMission(): void
    {
        $owner = $this->createUser('ROLE_OWNER');
        $m = $this->createMission($this->createProperty($owner), null, CleaningRequest::STATUS_PENDING, new \DateTime('+2 days'));
        static::getContainer()->get(\App\Service\Mission\MissionWorkflow::class)->ownerCreated($m, $owner);
        $log = $this->em->getRepository(ActivityLog::class)->findOneBy(['action' => 'Demande créée (propriétaire)']);
        self::assertNotNull($log);
        self::assertSame($m->getId(), $log->getMissionId());
    }

    public function testSmsWithoutNumberIsClearlyLabelled(): void
    {
        $this->log('Échec d\'envoi SMS', null, 'Léa Test — Aucun numéro de téléphone renseigné pour cet utilisateur.');
        $this->em->flush();
        $this->login($this->createUser('ROLE_ADMIN'));
        $text = $this->client->request('GET', '/admin/logs')->filter('.journal')->text();
        self::assertStringContainsString('SMS non envoyé : pas de numéro', $text);
        self::assertStringNotContainsString('Échec d\'envoi SMS', $text);
    }
}
