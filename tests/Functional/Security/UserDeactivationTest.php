<?php

namespace App\Tests\Functional\Security;

use App\Entity\CleaningRequest;
use App\Entity\Notification;
use App\Entity\User;
use App\Tests\Support\AppWebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class UserDeactivationTest extends AppWebTestCase
{
    private function userWithPassword(string $role, string $plain): User
    {
        $user = $this->createUser($role);
        $hasher = static::getContainer()->get(UserPasswordHasherInterface::class);
        $user->setPassword($hasher->hashPassword($user, $plain));
        $this->em->flush();

        return $user;
    }

    private function loginWithForm(string $email, string $password): void
    {
        $crawler = $this->client->request('GET', '/login');
        $form = $crawler->filter('form:not(.logout-form)')->form(['_username' => $email, '_password' => $password]);
        $this->client->submit($form);
    }

    public function testToggleRefusesGet(): void
    {
        $target = $this->createUser('ROLE_CLEANER');
        $this->login($this->createUser('ROLE_ADMIN'));
        $this->client->request('GET', '/admin/users/'.$target->getId().'/toggle');
        self::assertResponseStatusCodeSame(405);
        self::assertTrue($this->reload($target)->isActive());
    }

    public function testToggleRequiresCsrf(): void
    {
        $target = $this->createUser('ROLE_CLEANER');
        $this->login($this->createUser('ROLE_ADMIN'));
        $this->client->request('POST', '/admin/users/'.$target->getId().'/toggle');
        self::assertTrue($this->reload($target)->isActive());
    }

    public function testDisabledUserCannotLogIn(): void
    {
        $user = $this->userWithPassword('ROLE_CLEANER', 'MotDePasse-Test-123');
        $user->setActive(false);
        $this->em->flush();

        $this->loginWithForm($user->getEmail(), 'MotDePasse-Test-123');
        $this->client->followRedirect();
        self::assertRouteSame('app_login');
        self::assertSelectorTextContains('body', 'désactivé');
    }

    public function testActiveUserCanLogIn(): void
    {
        $user = $this->userWithPassword('ROLE_CLEANER', 'MotDePasse-Test-123');
        $this->loginWithForm($user->getEmail(), 'MotDePasse-Test-123');
        self::assertResponseRedirects('/dashboard');
    }

    public function testDeactivationCutsRunningSession(): void
    {
        $agent = $this->createUser('ROLE_CLEANER');
        $this->login($agent);
        $this->client->request('GET', '/cleaner');
        self::assertResponseIsSuccessful();

        // L'admin désactive le compte pendant que l'agent est connecté.
        $agent->setActive(false);
        $this->em->flush();

        $this->client->request('GET', '/cleaner');
        self::assertResponseRedirects();
        self::assertStringContainsString('/login', (string) $this->client->getResponse()->headers->get('Location'));
    }

    public function testDeactivationUnassignsUpcomingMissionsAndNotifiesAdmin(): void
    {
        $admin = $this->createUser('ROLE_ADMIN');
        $agent = $this->createUser('ROLE_CLEANER');
        $property = $this->createProperty($this->createUser('ROLE_OWNER'));
        $upcoming = $this->createMission($property, $agent, CleaningRequest::STATUS_VALIDATED, new \DateTime('+3 days'));
        $past = $this->createMission($property, $agent, CleaningRequest::STATUS_VALIDATED, new \DateTime('-3 days'));
        $done = $this->createMission($property, $agent, CleaningRequest::STATUS_COMPLETED, new \DateTime('+1 day'));

        $this->login($admin);
        $this->client->request('POST', '/admin/users/'.$agent->getId().'/toggle', ['_token' => $this->csrf('toggle'.$agent->getId())]);
        self::assertResponseRedirects('/admin/users');

        $this->em->clear();
        self::assertFalse($this->em->find(User::class, $agent->getId())->isActive());
        self::assertNull($this->em->find(CleaningRequest::class, $upcoming->getId())->getAssignedCleaner());
        self::assertNotNull($this->em->find(CleaningRequest::class, $past->getId())->getAssignedCleaner());
        self::assertNotNull($this->em->find(CleaningRequest::class, $done->getId())->getAssignedCleaner());

        $notifications = $this->em->getRepository(Notification::class)->findBy(['recipient' => $admin->getId()]);
        self::assertCount(1, $notifications);
        self::assertStringContainsString('1 mission', $notifications[0]->getMessage());
    }

    public function testAdminCannotDisableHimself(): void
    {
        $admin = $this->createUser('ROLE_ADMIN');
        $this->login($admin);
        $this->client->request('POST', '/admin/users/'.$admin->getId().'/toggle', ['_token' => $this->csrf('toggle'.$admin->getId())]);
        self::assertTrue($this->reload($admin)->isActive());
    }

    public function testReactivation(): void
    {
        $agent = $this->createUser('ROLE_CLEANER');
        $agent->setActive(false);
        $this->em->flush();
        $this->login($this->createUser('ROLE_ADMIN'));
        $this->client->request('POST', '/admin/users/'.$agent->getId().'/toggle', ['_token' => $this->csrf('toggle'.$agent->getId())]);
        self::assertTrue($this->reload($agent)->isActive());
    }
}
