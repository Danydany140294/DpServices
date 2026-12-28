<?php

namespace App\Service;

use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\HttpClientInterface;

class GooglePlacesService
{
    private const KEYWORDS = [
        'conciergerie airbnb' => [
            'conciergerie',
            'conciergerie airbnb',
            'gestion airbnb',
            'conciergerie location courte durée',
            'conciergerie appartement',
            'gestion locatif courte durée',
            'welcome management',
            'conciergerie touristique',
            'gestion clés',
            'remise clés',
        ],
        'gestion locative' => [
            'gestion locative',
            'administrateur de biens',
            'gestionnaire locatif',
            'syndic copropriété',
            'gérance immobilière',
            'gestion patrimoine immobilier',
            'gestion appartement',
            'mandataire immobilier',
        ],
        'agence immobilière' => [
            'agence immobilière',
            'agence immo',
            'promoteur immobilier',
            'transaction immobilière',
            'réseau immobilier',
            'chasseur immobilier',
            'estimation immobilière',
        ],
        'location saisonnière' => [
            'location saisonnière',
            'location vacances',
            'gîte',
            'chambre hôtes',
            'villa vacances',
            'maison vacances',
            'appartement vacances',
            'meublé tourisme',
            'résidence tourisme',
            'hébergement touristique',
        ],
        'hôtellerie' => [
            'hôtel',
            'boutique hôtel',
            'apart-hôtel',
            'résidence hôtelière',
            'camping',
            'auberge',
            'pension',
        ],
        'ménage professionnel' => [
            'nettoyage',
            'entreprise nettoyage',
            'société nettoyage',
            'nettoyage bureaux',
            'nettoyage locaux',
            'nettoyage industriel',
            'nettoyage vitres',
            'nettoyage après travaux',
            'nettoyage copropriété',
            'facility services',
        ],
        'ménage particulier' => [
            'aide ménagère',
            'aide domicile',
            'services domicile',
            'garde maison',
            'employé maison',
            'entretien maison',
            'nettoyage maison',
            'repassage',
        ],
        'services immobiliers' => [
            'diagnostiqueur immobilier',
            'état des lieux',
            'photographe immobilier',
            'home staging',
            'décorateur intérieur',
            'architecte intérieur',
            'rénovation appartement',
            'travaux appartement',
        ],
    ];

    /** SUITE B9 : un mot-clé déjà cherché pour la même ville n'est pas redemandé pendant 7 jours. */
    public const DUREE_CACHE = 604800;

    /** @var array{appels: int, en_cache: int, limite_atteinte: bool, erreur: ?string} */
    private array $rapport = ['appels' => 0, 'en_cache' => 0, 'limite_atteinte' => false, 'erreur' => null];

    public function __construct(
        private HttpClientInterface $client,
        private AppMode $appMode,
        private CacheItemPoolInterface $cache,
        #[Autowire('%env(int:RECHERCHE_LIEUX_MAX_APPELS)%')]
        private int $maxAppelsParRecherche = 10,
        #[Autowire('%env(int:RECHERCHE_LIEUX_MAX_PAR_JOUR)%')]
        private int $maxAppelsParJour = 100,
    ) {
    }

    /**
     * Recherche de lieux. Malgré le nom de la classe (historique), le service appelé est OpenStreetMap (Nominatim),
     * gratuit mais limité : 1 appel par seconde, réponses à garder en cache, source à citer (licence ODbL).
     * SUITE B9 : nombre d'appels limité par recherche et par jour (réglable dans .env), cache de 7 jours,
     * panne signalée clairement (rapport()) au lieu d'une page d'erreur.
     */
    public function searchPlaces(string $query, string $city): array
    {
        $this->rapport = ['appels' => 0, 'en_cache' => 0, 'limite_atteinte' => false, 'erreur' => null];
        // Démo et tests (décision 2) : aucun appel à un service externe.
        if ($this->appMode->isExternalSimulated()) {
            return $this->simulatedResults($query, $city);
        }

        $keywords = array_slice(self::KEYWORDS[$query] ?? [$query], 0, max(1, $this->maxAppelsParRecherche));
        $results = [];
        $seenIds = [];

        foreach ($keywords as $keyword) {
            $cle = 'lieux_'.hash('sha256', mb_strtolower($keyword.'|'.$city));
            $item = $this->cache->getItem($cle);
            if ($item->isHit()) {
                ++$this->rapport['en_cache'];
                $data = $item->get();
            } else {
                if ($this->appelsDuJour() >= $this->maxAppelsParJour) {
                    $this->rapport['limite_atteinte'] = true;
                    break;
                }
                try {
                    $this->compterAppel();
                    ++$this->rapport['appels'];
                    $data = $this->client->request('GET', 'https://nominatim.openstreetmap.org/search', [
                        'headers' => ['User-Agent' => 'DPServices/1.0 contact@dpservices.fr'],
                        'query' => ['q' => $keyword.' '.$city.' France', 'format' => 'json', 'limit' => 10, 'addressdetails' => 1],
                        'timeout' => 10,
                    ])->toArray();
                } catch (\Throwable) {
                    $this->rapport['erreur'] = 'Le service de recherche (OpenStreetMap) n’a pas répondu. Les résultats ci-dessous sont incomplets ; réessayez dans quelques minutes.';
                    break;
                }
                $item->set($data)->expiresAfter(self::DUREE_CACHE);
                $this->cache->save($item);
                // Pause pour respecter les limites Nominatim (1 req/sec)
                usleep(1100000);
            }

            foreach ($data as $place) {
                $name = $place['name'] ?? '';
                $placeId = $place['place_id'] ?? '';

                if (empty($name) || in_array($placeId, $seenIds)) {
                    continue;
                }

                $seenIds[] = $placeId;
                $results[] = [
                    'name' => $name,
                    'address' => $place['display_name'] ?? '',
                    'rating' => null,
                    'reviews' => null,
                    'place_id' => $placeId,
                    'types' => [$place['type'] ?? ''],
                    'keyword' => $keyword,
                    'source' => 'OpenStreetMap',
                ];
            }
        }

        return $results;
    }

    /** @return array{appels: int, en_cache: int, limite_atteinte: bool, erreur: ?string} */
    public function rapport(): array
    {
        return $this->rapport;
    }

    private function appelsDuJour(): int
    {
        return (int) $this->cache->getItem($this->cleDuJour())->get();
    }

    private function compterAppel(): void
    {
        $item = $this->cache->getItem($this->cleDuJour());
        $item->set((int) $item->get() + 1)->expiresAfter(172800);
        $this->cache->save($item);
    }

    private function cleDuJour(): string
    {
        return 'lieux_appels_'.(new \DateTimeImmutable('now', new \DateTimeZone('Europe/Paris')))->format('Ymd');
    }

    private function simulatedResults(string $query, string $city): array
    {
        $results = [];
        foreach (['Conciergerie du Soleil', 'Clés & Séjours', 'Les Gîtes de la Garrigue'] as $i => $name) {
            $results[] = [
                'name' => $name.' (exemple)',
                'address' => $city.', France',
                'rating' => null,
                'reviews' => null,
                'place_id' => 'demo-'.$i,
                'types' => ['demo'],
                'keyword' => $query,
            ];
        }

        return $results;
    }
}
