<?php

namespace App\Tests\Support;

/**
 * Branché sur framework.http_client.mock_response_factory en APP_ENV=test :
 * tout appel HTTP sortant (Brevo, Mistral, Nominatim…) fait échouer le test.
 */
final class ForbiddenHttpResponseFactory
{
    public function __invoke(string $method, string $url): never
    {
        throw new \LogicException(sprintf('Appel HTTP réel interdit pendant les tests : %s %s', $method, $url));
    }
}
