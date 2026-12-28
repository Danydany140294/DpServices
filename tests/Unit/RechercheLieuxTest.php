<?php

namespace App\Tests\Unit;

use App\Service\AppMode;
use App\Service\GooglePlacesService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * SUITE B9 : recherche de prospects à coût maîtrisé. Aucun appel réel : le client HTTP est simulé.
 * (Le service attend 1,1 s entre deux appels réels : les tests en font peu.).
 */
final class RechercheLieuxTest extends TestCase
{
    public function testCacheLimiteParRechercheEtSource(): void
    {
        $appels = 0;
        $http = new MockHttpClient(function () use (&$appels) {
            ++$appels;

            return new MockResponse(json_encode([['name' => 'Lieu fictif '.$appels, 'place_id' => $appels, 'display_name' => 'Ville fictive', 'type' => 'office']]));
        });
        $s = new GooglePlacesService($http, new AppMode(false, false), new ArrayAdapter(), 2, 100);

        $r = $s->searchPlaces('conciergerie airbnb', 'Ville fictive');
        self::assertSame(2, $appels, 'au plus 2 mots-clés par recherche');
        self::assertCount(2, $r);
        self::assertSame('OpenStreetMap', $r[0]['source']);
        self::assertSame(['appels' => 2, 'en_cache' => 0, 'limite_atteinte' => false, 'erreur' => null], $s->rapport());

        $s->searchPlaces('conciergerie airbnb', 'Ville fictive');
        self::assertSame(2, $appels, 'la même recherche ne rappelle pas le service');
        self::assertSame(2, $s->rapport()['en_cache']);
    }

    public function testLimiteDuJourEtPanne(): void
    {
        $http = new MockHttpClient([new MockResponse('[]'), new MockResponse('', ['http_code' => 503])]);
        $s = new GooglePlacesService($http, new AppMode(false, false), new ArrayAdapter(), 5, 1);
        $s->searchPlaces('gestion locative', 'Ville fictive');
        self::assertTrue($s->rapport()['limite_atteinte'], 'un seul appel permis par jour');
        self::assertSame(1, $s->rapport()['appels']);

        $panne = new GooglePlacesService(new MockHttpClient([new MockResponse('', ['http_code' => 503])]), new AppMode(false, false), new ArrayAdapter(), 3, 100);
        self::assertSame([], $panne->searchPlaces('hôtellerie', 'Ville fictive'));
        self::assertStringContainsString('n’a pas répondu', (string) $panne->rapport()['erreur']);
    }

    public function testDemoSansAppel(): void
    {
        $http = new MockHttpClient(static fn () => throw new \LogicException('aucun appel attendu'));
        $s = new GooglePlacesService($http, new AppMode(true, true), new ArrayAdapter(), 10, 100);
        self::assertNotEmpty($s->searchPlaces('conciergerie airbnb', 'Ville fictive'));
    }
}
