<?php

namespace App\Tests\Functional;

use App\Entity\CleaningRequest;
use App\Tests\Support\AppWebTestCase;
use Symfony\Component\Translation\DataCollector\TranslationDataCollector;

/**
 * Session 3, point 30 : la barre Symfony signalait des traductions manquantes
 * (9 sur le signalement d'un problème, 22 sur le formulaire de logement).
 * Les libellés sont écrits directement en français : aucune page à formulaire ne doit en signaler.
 */
final class MissingTranslationsTest extends AppWebTestCase
{
    private function missingOn(string $url): int
    {
        $this->client->enableProfiler();
        $this->client->request('GET', $url);
        self::assertResponseIsSuccessful($url);
        $profile = $this->client->getProfile();
        self::assertNotFalse($profile);
        $collector = $profile->getCollector('translation');
        self::assertInstanceOf(TranslationDataCollector::class, $collector);
        $missing = array_filter($collector->getMessages()->getValue(true), fn (array $m) => \Symfony\Component\Translation\DataCollectorTranslator::MESSAGE_DEFINED !== $m['state']);

        return count($missing);
    }

    public function testNoMissingTranslationOnFormPages(): void
    {
        $owner = $this->createUser('ROLE_OWNER');
        $agent = $this->createUser('ROLE_CLEANER');
        $property = $this->createProperty($owner);
        $m = $this->createMission($property, $agent, CleaningRequest::STATUS_VALIDATED, new \DateTime('today'));
        $pending = $this->createMission($property, null, CleaningRequest::STATUS_PENDING, new \DateTime('+3 days'));

        $this->login($agent);
        self::assertSame(0, $this->missingOn('/cleaner/missions/'.$m->getId().'/incident'), 'signalement');

        $this->login($this->createUser('ROLE_ADMIN'));
        foreach (['/admin/properties/new', '/admin/properties/'.$property->getId().'/edit', '/admin/users/new', '/admin/services/new',
            '/admin/requests/new', '/admin/requests/'.$pending->getId().'/validate', '/admin/parametres', '/acquisition/leads/new'] as $url) {
            self::assertSame(0, $this->missingOn($url), $url);
        }

        $this->login($owner);
        self::assertSame(0, $this->missingOn('/owner/requests/new'), 'demande propriétaire');
    }
}
