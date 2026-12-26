<?php

namespace App\Tests\Functional\Owner;

use App\Entity\CleaningRequest;
use App\Tests\Support\AppWebTestCase;

/**
 * A3 (27/12/2026) : « Votre logement est prêt ». Une seule fois par ménage (retenu par le serveur),
 * puis carte dorée jusqu'à l'ouverture des photos. Jamais avant la validation, jamais pour un autre propriétaire.
 */
final class OwnerReadyTest extends AppWebTestCase
{
    public function testShownOnceThenGoldCardUntilPhotosOpened(): void
    {
        $owner = $this->createUser('ROLE_OWNER');
        $m = $this->createMission($this->createProperty($owner, ['name' => 'Villa Test Prête']), null, CleaningRequest::STATUS_COMPLETED, new \DateTime('-1 day'));
        $this->login($owner);

        $crawler = $this->client->request('GET', '/owner');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('dialog[data-pret]'), 'Première visite après la validation : ouverture plein écran.');
        self::assertStringContainsString('Votre logement est prêt', $crawler->filter('dialog[data-pret]')->text());
        self::assertStringContainsString('Villa Test Prête', $crawler->filter('dialog[data-pret]')->text());
        self::assertCount(1, $crawler->filter('[data-pret-carte]'));

        // « Plus tard » : retenu par le serveur (même sans JavaScript).
        $form = $crawler->filter('[data-pret-plus-tard]')->form();
        $this->client->submit($form);
        self::assertResponseRedirects('/owner');
        $crawler = $this->client->request('GET', '/owner');
        self::assertCount(0, $crawler->filter('dialog[data-pret]'), 'Une seule fois par ménage.');
        self::assertCount(1, $crawler->filter('[data-pret-carte]'), 'La carte dorée reste tant que les photos ne sont pas ouvertes.');

        // Ouvrir le suivi du ménage : photos vues, la carte disparaît.
        $this->client->request('GET', '/owner/missions/'.$m->getId());
        self::assertResponseIsSuccessful();
        $crawler = $this->client->request('GET', '/owner');
        self::assertCount(0, $crawler->filter('[data-pret-carte]'));
    }

    public function testSeveralReadyAreGroupedInOneOpening(): void
    {
        $owner = $this->createUser('ROLE_OWNER');
        $this->createMission($this->createProperty($owner, ['name' => 'Studio Un']), null, CleaningRequest::STATUS_COMPLETED, new \DateTime('-1 day'));
        $this->createMission($this->createProperty($owner, ['name' => 'Studio Deux']), null, CleaningRequest::STATUS_COMPLETED, new \DateTime('-2 days'));
        $this->login($owner);
        $crawler = $this->client->request('GET', '/owner');
        self::assertCount(1, $crawler->filter('dialog[data-pret]'));
        self::assertStringContainsString('Vos logements sont prêts', $crawler->filter('dialog[data-pret]')->text());
        self::assertCount(2, $crawler->filter('dialog[data-pret] .pret__noms li'));
    }

    public function testNeverBeforeValidationNorForAnotherOwner(): void
    {
        $owner = $this->createUser('ROLE_OWNER');
        $voisin = $this->createUser('ROLE_OWNER');
        $this->createMission($this->createProperty($owner), null, CleaningRequest::STATUS_AWAITING_VALIDATION, new \DateTime('-1 day'));
        $chezVoisin = $this->createMission($this->createProperty($voisin, ['name' => 'Chez le voisin']), null, CleaningRequest::STATUS_COMPLETED, new \DateTime('-1 day'));
        $this->login($owner);
        $crawler = $this->client->request('GET', '/owner');
        self::assertCount(0, $crawler->filter('dialog[data-pret]'), 'Fin pas encore validée par l’admin : rien.');
        self::assertCount(0, $crawler->filter('[data-pret-carte]'));
        self::assertStringNotContainsString('Chez le voisin', (string) $this->client->getResponse()->getContent());

        // Marquer « vu » le ménage d'un autre (avec un jeton valide obtenu sur son propre ménage prêt) : sans effet.
        $this->createMission($this->createProperty($owner, ['name' => 'Le mien']), null, CleaningRequest::STATUS_COMPLETED, new \DateTime('-1 day'));
        $token = (string) $this->client->request('GET', '/owner')->filter('[data-pret-plus-tard] input[name="_token"]')->attr('value');
        $this->client->request('POST', '/owner/pret/vu', ['_token' => $token, 'ids' => [$chezVoisin->getId()]]);
        $this->em->clear();
        $fresh = $this->em->find(CleaningRequest::class, $chezVoisin->getId());
        self::assertNotNull($fresh);
        self::assertNull($fresh->getOwnerReadyShownAt());
    }

    public function testMarkSeenRequiresValidToken(): void
    {
        $owner = $this->createUser('ROLE_OWNER');
        $m = $this->createMission($this->createProperty($owner), null, CleaningRequest::STATUS_COMPLETED, new \DateTime('-1 day'));
        $this->login($owner);
        $this->client->request('POST', '/owner/pret/vu', ['_token' => 'faux', 'ids' => [$m->getId()]]);
        self::assertResponseStatusCodeSame(403);
        $this->em->clear();
        self::assertNull($this->em->find(CleaningRequest::class, $m->getId())?->getOwnerReadyShownAt());
    }
}
