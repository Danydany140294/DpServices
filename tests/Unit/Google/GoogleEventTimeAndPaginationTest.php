<?php

namespace App\Tests\Unit\Google;

use App\Service\Google\GoogleEventTime;
use App\Service\GoogleCalendarService;
use Google\Service\Calendar\Event;
use Google\Service\Calendar\EventDateTime;
use Google\Service\Calendar\Events;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class GoogleEventTimeAndPaginationTest extends TestCase
{
    private static function event(?string $dateTime, ?string $date = null): Event
    {
        $start = new EventDateTime();
        if (null !== $dateTime) {
            $start->setDateTime($dateTime);
        }
        if (null !== $date) {
            $start->setDate($date);
        }
        $event = new Event();
        $event->setStart($start);

        return $event;
    }

    public static function dstCases(): iterable
    {
        yield 'veille du passage à l\'heure d\'été (UTC+1)' => ['2026-03-28T08:00:00Z', '2026-03-28 09:00'];
        yield 'jour du passage à l\'heure d\'été (UTC+2)' => ['2026-03-29T08:00:00Z', '2026-03-29 10:00'];
        yield 'jour du retour à l\'heure d\'hiver (UTC+1)' => ['2026-10-25T09:00:00Z', '2026-10-25 10:00'];
        yield 'décalage explicite +02:00' => ['2026-07-01T10:00:00+02:00', '2026-07-01 10:00'];
        yield 'autre fuseau (New York)' => ['2026-07-01T04:00:00-04:00', '2026-07-01 10:00'];
        yield 'minuit UTC change de jour à Paris' => ['2026-07-01T23:30:00Z', '2026-07-02 01:30'];
    }

    #[DataProvider('dstCases')]
    public function testStartIsAlwaysConvertedToParisTime(string $raw, string $expected): void
    {
        self::assertSame($expected, GoogleEventTime::startInParis(self::event($raw))->format('Y-m-d H:i'));
    }

    public function testAllDayEventHasNoStartTime(): void
    {
        self::assertNull(GoogleEventTime::startInParis(self::event(null, '2026-07-01')));
    }

    private static function page(array $ids, ?string $next): Events
    {
        $page = new Events();
        $page->setItems(array_map(static function (string $id): Event {
            $e = new Event();
            $e->setId($id);

            return $e;
        }, $ids));
        $page->setNextPageToken($next);

        return $page;
    }

    public function testAllPagesAreCollected(): void
    {
        $pages = ['' => self::page(['a', 'b'], 'p2'), 'p2' => self::page(['c'], 'p3'), 'p3' => self::page(['d'], null)];
        $calls = [];
        $items = GoogleCalendarService::collectPages(function (?string $token) use ($pages, &$calls) {
            $calls[] = $token;

            return $pages[$token ?? ''];
        });

        self::assertSame(['a', 'b', 'c', 'd'], array_map(static fn (Event $e) => $e->getId(), $items));
        self::assertSame([null, 'p2', 'p3'], $calls);
    }

    public function testErrorOnALaterPageNeverReturnsAPartialList(): void
    {
        $this->expectException(\RuntimeException::class);
        GoogleCalendarService::collectPages(function (?string $token) {
            if (null === $token) {
                return self::page(['a'], 'p2');
            }
            throw new \RuntimeException('cURL error 28: Operation timed out');
        });
    }

    public function testEndlessPaginationIsRefused(): void
    {
        $this->expectExceptionMessage('Pagination Google anormale');
        GoogleCalendarService::collectPages(fn (?string $t) => self::page(['x'], 'encore'), 5);
    }
}
