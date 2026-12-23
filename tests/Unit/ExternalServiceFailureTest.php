<?php

namespace App\Tests\Unit;

use App\Service\AppMode;
use App\Service\MistralService;
use App\Service\Sms\BrevoSmsSender;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Point E26 : délai dépassé, quota, erreur 500, réponse invalide.
 * Rien ne plante, rien n'est faussement « envoyé », la clé n'apparaît jamais.
 */
final class ExternalServiceFailureTest extends TestCase
{
    private const KEY = 'cle-secrete-de-test-123';

    /** @return iterable<string, array{MockResponse}> */
    public static function pannes(): iterable
    {
        yield 'délai dépassé' => [new MockResponse('', ['error' => 'Idle timeout reached'])];
        yield 'quota (429)' => [new MockResponse('{"message":"quota"}', ['http_code' => 429])];
        yield 'erreur 500' => [new MockResponse('oups', ['http_code' => 500])];
        yield 'clé refusée (401)' => [new MockResponse('{"message":"Key not found"}', ['http_code' => 401])];
        yield 'pas du JSON' => [new MockResponse('<html>maintenance</html>', ['http_code' => 200])];
        yield 'JSON sans réponse' => [new MockResponse('{"choices":[]}', ['http_code' => 200])];
        yield 'texte vide' => [new MockResponse('{"choices":[{"message":{"content":"  "}}]}', ['http_code' => 200])];
        yield 'type inattendu' => [new MockResponse('{"choices":"abc"}', ['http_code' => 200])];
    }

    #[DataProvider('pannes')]
    public function testMistralNeverThrowsAndReportsFailure(MockResponse $response): void
    {
        $logger = $this->logger();
        $service = new MistralService(new MockHttpClient($response), self::KEY, new AppMode(false, false), $logger);
        $result = $service->generate('Bonjour');
        self::assertTrue(MistralService::failed($result));
        self::assertNotEmpty($logger->lines);
        self::assertStringNotContainsString(self::KEY, implode("\n", $logger->lines));
    }

    public function testMistralValidAnswerIsReturned(): void
    {
        $service = new MistralService(new MockHttpClient(new MockResponse('{"choices":[{"message":{"content":"Texte"}}]}')), self::KEY, new AppMode(false, false), $this->logger());
        self::assertSame('Texte', $service->generate('x'));
        self::assertFalse(MistralService::failed('Texte'));
    }

    /** Session 3, point 33 : au-delà du plafond quotidien, plus aucun appel ne part, message clair. */
    public function testMistralDailyCapStopsCalls(): void
    {
        $calls = 0;
        $client = new MockHttpClient(function () use (&$calls) {
            ++$calls;

            return new MockResponse('{"choices":[{"message":{"content":"Texte"}}]}');
        });
        $quota = new \App\Service\Ai\MistralDailyQuota(new \Symfony\Component\Cache\Adapter\ArrayAdapter(), 2);
        $service = new MistralService($client, self::KEY, new AppMode(false, false), $this->logger(), $quota);
        self::assertSame('Texte', $service->generate('1'));
        self::assertSame('Texte', $service->generate('2'));
        $third = $service->generate('3');
        self::assertSame(MistralService::QUOTA_RESPONSE, $third);
        self::assertTrue(MistralService::failed($third));
        self::assertStringContainsString('réessayez demain', $third);
        self::assertSame(2, $calls, 'le troisième appel n\'est pas envoyé');

        $zero = new MistralService($client, self::KEY, new AppMode(false, false), $this->logger(), new \App\Service\Ai\MistralDailyQuota(new \Symfony\Component\Cache\Adapter\ArrayAdapter(), 0));
        self::assertSame(MistralService::QUOTA_RESPONSE, $zero->generate('x'));
        self::assertSame(2, $calls);
    }

    /** @return iterable<string, array{MockResponse}> */
    public static function pannesSms(): iterable
    {
        yield 'délai dépassé' => [new MockResponse('', ['error' => 'Idle timeout reached'])];
        yield 'quota (429)' => [new MockResponse('{"message":"Not enough credits"}', ['http_code' => 429])];
        yield 'erreur 500' => [new MockResponse('oups', ['http_code' => 500])];
        yield 'clé refusée (401)' => [new MockResponse('{"message":"Key not found"}', ['http_code' => 401])];
    }

    #[DataProvider('pannesSms')]
    public function testBrevoFailureIsAnExceptionWithoutSecrets(MockResponse $response): void
    {
        $sender = new BrevoSmsSender(new MockHttpClient($response), self::KEY);
        try {
            $sender->send('+33600000000', 'test');
            self::fail('Un échec doit lever une exception (sinon il serait compté comme envoyé).');
        } catch (\Throwable $e) {
            self::assertStringNotContainsString(self::KEY, $e->getMessage());
            self::assertStringNotContainsString('credits', $e->getMessage(), 'corps de réponse jamais recopié');
        }
    }

    public function testBrevoWithoutKeyRefuses(): void
    {
        $this->expectException(\RuntimeException::class);
        (new BrevoSmsSender(new MockHttpClient(), ''))->send('+33600000000', 'test');
    }

    private function logger(): AbstractLogger
    {
        return new class extends AbstractLogger {
            /** @var list<string> */
            public array $lines = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->lines[] = $message.' '.json_encode($context);
            }
        };
    }
}
