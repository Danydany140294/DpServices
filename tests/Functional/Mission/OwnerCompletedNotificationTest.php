<?php

namespace App\Tests\Functional\Mission;

use App\Entity\CleaningRequest;
use App\Tests\Support\AppWebTestCase;

/** Point A2 : « Ménage terminé » apparaît dans la cloche du propriétaire. */
final class OwnerCompletedNotificationTest extends AppWebTestCase
{
    public function testCompletedNotificationIsShownInOwnerBell(): void
    {
        $admin = $this->createUser('ROLE_ADMIN');
        $owner = $this->createUser('ROLE_OWNER');
        $m = $this->createMission($this->createProperty($owner, ['name' => 'Studio Cloche']), $this->createUser('ROLE_CLEANER'), CleaningRequest::STATUS_AWAITING_VALIDATION);

        $this->login($admin);
        $this->client->request('POST', '/admin/requests/'.$m->getId().'/complete', ['_token' => $this->csrf('complete'.$m->getId())]);
        self::assertSame(CleaningRequest::STATUS_COMPLETED, $this->reload($m)->getStatus());

        $this->login($owner);
        $this->client->request('GET', '/owner');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Ménage terminé : Studio Cloche');
        $count = static::getContainer()->get(\App\Repository\NotificationRepository::class)->countUnreadFor($this->reload($owner));
        self::assertSame(1, $count);
    }
}
