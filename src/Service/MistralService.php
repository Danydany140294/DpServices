<?php

namespace App\Service;

use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\HttpClientInterface;

class MistralService
{
    public const SIMULATED_RESPONSE = 'Réponse simulée (mode démonstration : aucun appel à l\'IA).';
    public const ERROR_RESPONSE = 'Le service d\'IA est indisponible pour le moment. Réessayez plus tard.';

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        #[Autowire('%env(MISTRAL_API_KEY)%')]
        private readonly string $mistralApiKey,
        private readonly AppMode $appMode,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Ne lève jamais d'exception : en cas de délai dépassé, de quota ou
     * d'erreur, renvoie un message lisible (l'écran ne doit pas planter).
     */
    public function generate(string $prompt): string
    {
        if ($this->appMode->isExternalSimulated()) {
            return self::SIMULATED_RESPONSE;
        }

        if ($this->mistralApiKey === '') {
            return self::ERROR_RESPONSE;
        }

        try {
            $response = $this->httpClient->request('POST', 'https://api.mistral.ai/v1/chat/completions', [
                'timeout' => 10,
                'max_duration' => 25,
                'headers' => [
                    'Authorization' => 'Bearer '.$this->mistralApiKey,
                    'Content-Type' => 'application/json',
                ],
                'json' => [
                    'model' => 'mistral-small-latest',
                    'messages' => [['role' => 'user', 'content' => $prompt]],
                    'max_tokens' => 500,
                ],
            ]);
            $data = $response->toArray();
        } catch (\Throwable $e) {
            $this->logger->warning('MistralService: appel en échec', ['exception' => $e::class]);

            return self::ERROR_RESPONSE;
        }

        $content = $data['choices'][0]['message']['content'] ?? null;

        return is_string($content) && $content !== '' ? $content : self::ERROR_RESPONSE;
    }
}
