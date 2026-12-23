<?php

namespace App\Service;

use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\HttpClientInterface;

class MistralService
{
    public const SIMULATED_RESPONSE = 'Réponse simulée (mode démonstration : aucun appel à l\'IA).';
    public const ERROR_RESPONSE = 'Le service d\'IA est indisponible pour le moment. Réessayez plus tard.';
    /** Session 3, point 33 : plafond quotidien atteint (aucun appel envoyé). */
    public const QUOTA_RESPONSE = 'Plafond quotidien d\'appels à l\'IA atteint : réessayez demain. (Réglage : MISTRAL_MAX_CALLS_PER_DAY.)';

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        #[Autowire('%env(MISTRAL_API_KEY)%')]
        private readonly string $mistralApiKey,
        private readonly AppMode $appMode,
        private readonly LoggerInterface $logger,
        private readonly ?\App\Service\Ai\MistralDailyQuota $quota = null,
    ) {
    }

    /**
     * Ne lève jamais d'exception : en cas de délai dépassé, de quota ou
     * d'erreur, renvoie un message lisible (l'écran ne doit pas planter).
     */
    /** Vrai quand generate() n'a pas obtenu de vraie réponse (à afficher comme erreur, jamais comme texte). */
    public static function failed(string $response): bool
    {
        return self::ERROR_RESPONSE === $response || self::QUOTA_RESPONSE === $response;
    }

    public function generate(string $prompt): string
    {
        if ($this->appMode->isExternalSimulated()) {
            return self::SIMULATED_RESPONSE;
        }

        if ($this->mistralApiKey === '') {
            return self::ERROR_RESPONSE;
        }

        // Session 3, point 33 : chaque appel réel compte, même s'il échoue (il peut être facturé).
        if (null !== $this->quota && !$this->quota->tryConsume()) {
            $this->logger->warning('MistralService: plafond quotidien atteint, appel non envoyé', ['max' => $this->quota->max()]);

            return self::QUOTA_RESPONSE;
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
            // Classe et code HTTP seulement : jamais la clé ni le corps de la réponse.
            $code = $e instanceof \Symfony\Contracts\HttpClient\Exception\HttpExceptionInterface ? $e->getResponse()->getStatusCode() : null;
            $this->logger->warning('MistralService: appel en échec', ['exception' => $e::class, 'http_code' => $code]);

            return self::ERROR_RESPONSE;
        }

        $content = $data['choices'][0]['message']['content'] ?? null;
        if (!is_string($content) || '' === trim($content)) {
            $this->logger->warning('MistralService: réponse sans texte exploitable');

            return self::ERROR_RESPONSE;
        }

        return $content;
    }
}
