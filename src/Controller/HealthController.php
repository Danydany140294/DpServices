<?php

namespace App\Controller;

use App\Service\Health\HealthChecker;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Session 4, point B7 : surveillance externe.
 * 200 « OK » si l'application et la base répondent, sinon 503 « KO ».
 * Aucune information technique, aucune session, limité par adresse IP.
 */
final class HealthController
{
    #[Route('/health', name: 'app_health', methods: ['GET'])]
    public function __invoke(
        Request $request,
        HealthChecker $checker,
        #[Autowire(service: 'limiter.health_ip')]
        RateLimiterFactory $limiter,
    ): Response {
        $headers = ['Content-Type' => 'text/plain; charset=UTF-8', 'Cache-Control' => 'no-store', 'X-Robots-Tag' => 'noindex'];
        if (!$limiter->create((string) $request->getClientIp())->consume()->isAccepted()) {
            return new Response('Trop de requêtes', Response::HTTP_TOO_MANY_REQUESTS, $headers + ['Retry-After' => '60']);
        }

        return $checker->databaseOk()
            ? new Response('OK', Response::HTTP_OK, $headers)
            : new Response('KO', Response::HTTP_SERVICE_UNAVAILABLE, $headers);
    }
}
