<?php

namespace App\Tests\Functional;

use App\Entity\Notification;
use App\Tests\Support\AppWebTestCase;

/** Point A10 : l'application est à l'heure de Paris, indépendamment du php.ini. */
final class TimezoneTest extends AppWebTestCase
{
    public function testApplicationTimezoneIsParis(): void
    {
        self::assertSame('Europe/Paris', date_default_timezone_get());
    }

    public function testNotificationTimeIsShownInParisTime(): void
    {
        $user = $this->createUser('ROLE_OWNER');
        $n = $this->createNotification($user, 'Heure test');
        $paris = new \DateTimeImmutable('now', new \DateTimeZone('Europe/Paris'));
        self::assertSame($paris->format('H'), $n->getCreatedAt()->format('H'));

        $this->login($user);
        $this->client->request('GET', '/owner');
        self::assertStringContainsString($n->getCreatedAt()->format('d/m H:i'), $this->client->getResponse()->getContent());
    }
}
