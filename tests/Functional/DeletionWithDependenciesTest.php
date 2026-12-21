<?php

namespace App\Tests\Functional;

use App\Entity\CleaningService;
use App\Entity\Notification;
use App\Entity\Property;
use App\Entity\User;
use App\Tests\Support\AppWebTestCase;

/**
 * Supprimer un élément encore utilisé ne doit plus provoquer d'erreur 500
 * (clé étrangère) : la suppression est refusée avec un message clair.
 */
final class DeletionWithDependenciesTest extends AppWebTestCase
{
    public function testServiceInUseIsNotDeleted(): void
    {
        $service = $this->createService();
        $this->createMission($this->createProperty($this->createUser('ROLE_OWNER')), null, service: $service);
        $id = $service->getId();
        $this->login($this->createUser('ROLE_ADMIN'));

        $this->client->request('POST', '/admin/services/'.$id.'/delete', ['_token' => $this->csrf('delete_service'.$id)]);
        self::assertResponseRedirects('/admin/services');
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'utilisée par 1 demande');
        self::assertNotNull($this->em->find(CleaningService::class, $id));
    }

    public function testUnusedServiceIsDeleted(): void
    {
        $id = $this->createService()->getId();
        $this->login($this->createUser('ROLE_ADMIN'));
        $this->client->request('POST', '/admin/services/'.$id.'/delete', ['_token' => $this->csrf('delete_service'.$id)]);
        self::assertResponseRedirects('/admin/services');
        $this->em->clear();
        self::assertNull($this->em->find(CleaningService::class, $id));
    }

    public function testPropertyWithMissionsIsNotDeleted(): void
    {
        $property = $this->createProperty($this->createUser('ROLE_OWNER'));
        $this->createMission($property);
        $id = $property->getId();
        $this->login($this->createUser('ROLE_ADMIN'));

        $this->client->request('POST', '/admin/properties/'.$id.'/delete', ['_token' => $this->csrf('delete_property'.$id)]);
        self::assertResponseRedirects('/admin/properties');
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', '1 demande');
        self::assertNotNull($this->em->find(Property::class, $id));
    }

    public function testUserWithHistoryIsNotDeletedButCanBeDeactivated(): void
    {
        $owner = $this->createUser('ROLE_OWNER');
        $this->createProperty($owner);
        $id = $owner->getId();
        $this->login($this->createUser('ROLE_ADMIN'));

        $this->client->request('POST', '/admin/users/'.$id.'/delete', ['_token' => $this->csrf('delete'.$id)]);
        self::assertResponseRedirects('/admin/users');
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'désactivez-le');
        self::assertNotNull($this->em->find(User::class, $id));
    }

    public function testUserWithoutHistoryIsDeletedWithNotifications(): void
    {
        $agent = $this->createUser('ROLE_CLEANER');
        $this->createNotification($agent);
        $id = $agent->getId();
        $this->login($this->createUser('ROLE_ADMIN'));

        $this->client->request('POST', '/admin/users/'.$id.'/delete', ['_token' => $this->csrf('delete'.$id)]);
        self::assertResponseRedirects('/admin/users');
        $this->em->clear();
        self::assertNull($this->em->find(User::class, $id));
        self::assertSame([], $this->em->getRepository(Notification::class)->findBy(['recipient' => $id]));
    }

    public function testAdminCannotDeleteThemself(): void
    {
        $admin = $this->createUser('ROLE_ADMIN');
        $id = $admin->getId();
        $this->login($admin);
        $this->client->request('POST', '/admin/users/'.$id.'/delete', ['_token' => $this->csrf('delete'.$id)]);
        self::assertResponseRedirects('/admin/users');
        self::assertNotNull($this->em->find(User::class, $id));
    }
}
