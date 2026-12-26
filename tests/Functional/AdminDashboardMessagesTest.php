<?php

namespace App\Tests\Functional;

use App\Tests\Support\AppWebTestCase;

/** Session 3, point 21 : le bloc « Messages » du tableau de bord montre les dernières notifications de l'admin. */
final class AdminDashboardMessagesTest extends AppWebTestCase
{
    public function testLatestNotificationsOfTheAdminOnly(): void
    {
        $admin = $this->createUser('ROLE_ADMIN');
        $other = $this->createUser('ROLE_ADMIN');
        for ($i = 1; $i <= 7; ++$i) {
            $this->createNotification($admin, 'Message numéro '.$i);
        }
        $this->createNotification($other, 'Message d\'un autre admin');
        $this->login($admin);
        $crawler = $this->client->request('GET', '/admin');
        $items = $crawler->filter('[data-dashboard-messages] [data-notification]');
        self::assertCount(3, $items, 'LOT 6 : trois messages, la cloche donne les autres');
        self::assertStringContainsString('Message numéro 7', $items->first()->text(), 'la plus récente en premier');
        self::assertStringNotContainsString('autre admin', $crawler->filter('[data-dashboard-messages]')->text());
        self::assertStringNotContainsString('Aucun message récent', $crawler->filter('[data-dashboard-messages]')->text());
    }
}
