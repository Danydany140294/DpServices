<?php

namespace App\Tests\Functional\Owner;

use App\Entity\CleaningRequest;
use App\Entity\MissionPhoto;
use App\Entity\User;
use App\Service\Mission\MissionPhotoStorage;
use App\Tests\Support\AppWebTestCase;

/**
 * LOT 5 : espace propriétaire. Un propriétaire ne voit jamais le logement, la mission ni les photos
 * d'un autre ; les photos de fin n'apparaissent qu'après la validation par l'admin.
 */
final class OwnerSpaceTest extends AppWebTestCase
{
    public function testHomeWithoutPropertyShowsEmptyState(): void
    {
        $this->login($this->createUser('ROLE_OWNER'));
        $crawler = $this->client->request('GET', '/owner');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Aucun logement pour l’instant', (string) $this->client->getResponse()->getContent());
        self::assertCount(0, $crawler->filter('[data-carrousel-pr]'));
    }

    public function testHomeWithOnePropertyWithoutPhotoOrMission(): void
    {
        $owner = $this->createUser('ROLE_OWNER');
        $this->createProperty($owner, ['name' => 'Appartement très long nom de logement pour vérifier le retour à la ligne']);
        $this->login($owner);
        $crawler = $this->client->request('GET', '/owner');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('.pr-carrousel--seul'));
        self::assertCount(1, $crawler->filter('.pr-diapo__vide'), 'Sans photo : un fond de remplacement.');
        self::assertCount(0, $crawler->filter('[data-suiv]'), 'Un seul logement : pas de flèches.');
        self::assertStringContainsString('Demander un ménage', $crawler->filter('.pr-diapo')->text());
    }

    public function testHomeListsOnlyOwnPropertiesNextCleaningFirst(): void
    {
        $owner = $this->createUser('ROLE_OWNER');
        $voisin = $this->createUser('ROLE_OWNER');
        $sans = $this->createProperty($owner, ['name' => 'A sans ménage']);
        $avec = $this->createProperty($owner, ['name' => 'Z avec ménage']);
        $this->createProperty($voisin, ['name' => 'Logement du voisin']);
        $this->createMission($avec, null, CleaningRequest::STATUS_VALIDATED, new \DateTime('+2 days'));
        $this->login($owner);
        $crawler = $this->client->request('GET', '/owner');
        $noms = $crawler->filter('.pr-diapo__nom')->each(fn ($n) => $n->text());
        self::assertSame(['Z avec ménage', 'A sans ménage'], $noms);
        self::assertStringNotContainsString('Logement du voisin', (string) $this->client->getResponse()->getContent());
        self::assertNotNull($sans->getId());
    }

    public function testOwnerCannotOpenAnotherOwnersMission(): void
    {
        $owner = $this->createUser('ROLE_OWNER');
        $voisin = $this->createUser('ROLE_OWNER');
        $mine = $this->createMission($this->createProperty($owner), null, CleaningRequest::STATUS_VALIDATED, new \DateTime('+1 day'));
        $theirs = $this->createMission($this->createProperty($voisin, ['name' => 'Chez le voisin']), null, CleaningRequest::STATUS_VALIDATED, new \DateTime('+1 day'));
        $this->login($owner);
        $this->client->request('GET', '/owner/missions/'.$mine->getId());
        self::assertResponseIsSuccessful();
        $this->client->request('GET', '/owner/missions/'.$theirs->getId());
        self::assertResponseStatusCodeSame(403);

        $this->login($this->createUser('ROLE_CLEANER'));
        $this->client->request('GET', '/owner/missions/'.$mine->getId());
        self::assertResponseStatusCodeSame(403);
    }

    public function testPhotosOnlyAfterAdminValidationAndNeverForAnotherOwner(): void
    {
        $owner = $this->createUser('ROLE_OWNER');
        $agent = $this->createUser('ROLE_CLEANER');
        $m = $this->createMission($this->createProperty($owner), $agent, CleaningRequest::STATUS_AWAITING_VALIDATION, new \DateTime('-1 day'));
        $m->setStartedAt(new \DateTimeImmutable('-1 day 09:00'));
        $m->setFinishedAt(new \DateTimeImmutable('-1 day 11:00'));
        $photo = $this->photo($m, $agent);

        $this->login($owner);
        $crawler = $this->client->request('GET', '/owner/missions/'.$m->getId());
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('[data-photo]'), 'Avant validation : aucune photo.');
        $this->client->request('GET', '/missions/photos/'.$photo->getId());
        self::assertResponseStatusCodeSame(403);

        // Une réponse 403 peut vider le gestionnaire d’entités : on relit la mission.
        $m = $this->em->find(CleaningRequest::class, $m->getId());
        self::assertInstanceOf(CleaningRequest::class, $m);
        $m->setStatus(CleaningRequest::STATUS_COMPLETED);
        $m->setCompletedAt(new \DateTimeImmutable('-1 day 12:00'));
        $this->em->flush();
        $crawler = $this->client->request('GET', '/owner/missions/'.$m->getId());
        self::assertCount(1, $crawler->filter('[data-photo]'));
        self::assertStringContainsString('Votre logement est prêt', (string) $this->client->getResponse()->getContent());
        // Seules les heures enregistrées sont affichées : agent choisi, début, fin, validation ; rien pour la demande.
        self::assertCount(4, $crawler->filter('.pr-ligne__h'));
        self::assertCount(0, $crawler->filter('.pr-ligne__e:first-child .pr-ligne__h'));
        $this->client->request('GET', '/missions/photos/'.$photo->getId());
        self::assertResponseIsSuccessful();

        $this->login($this->createUser('ROLE_OWNER'));
        $this->client->request('GET', '/missions/photos/'.$photo->getId());
        self::assertResponseStatusCodeSame(403);
    }

    public function testNewRequestPrefillsLastPropertyAndServiceButIgnoresForeignProperty(): void
    {
        $owner = $this->createUser('ROLE_OWNER');
        $a = $this->createProperty($owner, ['name' => 'Logement A']);
        $b = $this->createProperty($owner, ['name' => 'Logement B']);
        $autre = $this->createProperty($this->createUser('ROLE_OWNER'), ['name' => 'Logement étranger']);
        $service = $this->createService('Ménage complet');
        $this->createMission($b, null, CleaningRequest::STATUS_COMPLETED, new \DateTime('-5 days'), $service);
        $this->login($owner);

        $crawler = $this->client->request('GET', '/owner/requests/new');
        self::assertResponseIsSuccessful();
        self::assertSame((string) $b->getId(), $crawler->filter('input[name="owner_cleaning_request[property]"]:checked')->attr('value'));
        self::assertSame((string) $service->getId(), $crawler->filter('select[name="owner_cleaning_request[service]"] option[selected]')->attr('value'));

        $crawler = $this->client->request('GET', '/owner/requests/new?logement='.$a->getId());
        self::assertSame((string) $a->getId(), $crawler->filter('input[name="owner_cleaning_request[property]"]:checked')->attr('value'));

        $crawler = $this->client->request('GET', '/owner/requests/new?logement='.$autre->getId());
        self::assertSame((string) $b->getId(), $crawler->filter('input[name="owner_cleaning_request[property]"]:checked')->attr('value'));
        self::assertStringNotContainsString('Logement étranger', (string) $this->client->getResponse()->getContent());
    }

    public function testHistoryFilterByPropertyStaysWithinOwnProperties(): void
    {
        $owner = $this->createUser('ROLE_OWNER');
        $a = $this->createProperty($owner, ['name' => 'Logement A']);
        $b = $this->createProperty($owner, ['name' => 'Logement B']);
        $autre = $this->createProperty($this->createUser('ROLE_OWNER'), ['name' => 'Logement étranger']);
        $this->createMission($a, null, CleaningRequest::STATUS_VALIDATED, new \DateTime('+1 day'));
        $this->createMission($b, null, CleaningRequest::STATUS_VALIDATED, new \DateTime('+2 days'));
        $this->createMission($autre, null, CleaningRequest::STATUS_VALIDATED, new \DateTime('+2 days'));
        $this->login($owner);

        $crawler = $this->client->request('GET', '/owner/requests?logement='.$a->getId());
        self::assertResponseIsSuccessful();
        self::assertSame(['Logement A'], $crawler->filter('.pr-ligne-h__c b')->each(fn ($n) => $n->text()));
        self::assertCount(1, $crawler->filter('.pr-mois h2'));

        $crawler = $this->client->request('GET', '/owner/requests?logement='.$autre->getId());
        self::assertCount(0, $crawler->filter('.pr-ligne-h'));
        self::assertStringNotContainsString('Logement étranger', (string) $this->client->getResponse()->getContent());
    }

    private function photo(CleaningRequest $m, User $agent): MissionPhoto
    {
        $dir = static::getContainer()->get(MissionPhotoStorage::class)->directory();
        if (!is_dir($dir)) {
            mkdir($dir, 0o775, true);
        }
        $name = bin2hex(random_bytes(16)).'.jpg';
        file_put_contents($dir.'/'.$name, 'jpeg');
        $p = new MissionPhoto($m, $agent, 'Cuisine', $name, bin2hex(random_bytes(8)), 10, 10, 4, new \DateTimeImmutable());
        $this->em->persist($p);
        $this->em->flush();

        return $p;
    }
}
