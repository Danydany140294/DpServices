<?php

namespace App\Tests\Functional\Mission;

use App\Entity\CleaningRequest;
use App\Tests\Support\AppWebTestCase;

/** Session 3, point 9 : bouton remplacé par un message avec les coordonnées de l'entreprise, refus côté serveur. */
final class OwnerCancelDeadlineTest extends AppWebTestCase
{
    private function missionIn(string $relative, \App\Entity\User $owner, string $name): CleaningRequest
    {
        $at = new \DateTimeImmutable($relative, new \DateTimeZone('Europe/Paris'));
        $m = $this->createMission($this->createProperty($owner, ['name' => $name]), $this->createUser('ROLE_CLEANER'), CleaningRequest::STATUS_VALIDATED, new \DateTime($at->format('Y-m-d')));
        $m->setScheduledTime(new \DateTime($at->format('H:i')));
        $this->em->flush();

        return $m;
    }

    public function testOwnerCanCancelBefore24hButNotAfter(): void
    {
        $owner = $this->createUser('ROLE_OWNER');
        $far = $this->missionIn('+26 hours', $owner, 'Villa Loin');
        $near = $this->missionIn('+20 hours', $owner, 'Villa Proche');
        $this->login($owner);

        $crawler = $this->client->request('GET', '/owner/requests');
        $farRow = $crawler->filter('.mission-row')->reduce(fn ($r) => str_contains($r->text(), 'Villa Loin'));
        $nearRow = $crawler->filter('.mission-row')->reduce(fn ($r) => str_contains($r->text(), 'Villa Proche'));
        self::assertCount(1, $farRow->filter('form[action$="/cancel"]'));
        self::assertCount(0, $nearRow->filter('form[action$="/cancel"]'), 'plus de bouton Annuler à moins de 24 h');
        self::assertStringContainsString('Moins de 24 h avant', $nearRow->text());
        self::assertStringContainsString('06 08 12 81 03', $nearRow->text(), 'téléphone des Paramètres');

        // Refus côté serveur, même en appelant l'adresse directement.
        $this->client->request('POST', '/owner/requests/'.$near->getId().'/cancel', ['_token' => $this->csrf('owner_cancel'.$near->getId())]);
        self::assertResponseRedirects('/owner/requests');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.alert--danger', 'moins de 24 h');
        self::assertSame(CleaningRequest::STATUS_VALIDATED, $this->reload($near)->getStatus());

        $this->client->request('POST', '/owner/requests/'.$far->getId().'/cancel', ['_token' => $this->csrf('owner_cancel'.$far->getId())]);
        self::assertSame(CleaningRequest::STATUS_CANCELLED, $this->reload($far)->getStatus());
    }
}
