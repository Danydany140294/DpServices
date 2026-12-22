<?php

namespace App\Tests\Functional\Security;

use App\Tests\Support\AppWebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class LoginThrottlingTest extends AppWebTestCase
{
    private const PASSWORD = 'mot-de-passe-de-test-123';

    private function userWithPassword(): string
    {
        $user = $this->createUser('ROLE_ADMIN');
        /** @var UserPasswordHasherInterface $hasher */
        $hasher = static::getContainer()->get(UserPasswordHasherInterface::class);
        $user->setPassword($hasher->hashPassword($user, self::PASSWORD));
        $this->em->flush();

        return $user->getEmail();
    }

    private function attempt(string $email, string $password, bool $withToken = true): void
    {
        $crawler = $this->client->request('GET', '/login');
        $form = $crawler->filter('form:not(.logout-form)')->form();
        $values = ['_username' => $email, '_password' => $password];
        if (!$withToken) {
            $values['_csrf_token'] = 'jeton-invalide';
        }
        $this->client->submit($form, $values);
    }

    public function testValidLoginWorks(): void
    {
        $email = $this->userWithPassword();
        $this->attempt($email, self::PASSWORD);
        self::assertResponseRedirects('/dashboard');
    }

    public function testLoginIsBlockedAfterFiveFailures(): void
    {
        $email = $this->userWithPassword();
        for ($i = 0; $i < 5; ++$i) {
            $this->attempt($email, 'mauvais');
            self::assertResponseRedirects('/login');
        }
        // Même avec le bon mot de passe, la 6e tentative est refusée.
        $this->attempt($email, self::PASSWORD);
        self::assertResponseRedirects('/login');
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'tentatives de connexion');
    }

    public function testLoginRequiresCsrfToken(): void
    {
        $email = $this->userWithPassword();
        $this->attempt($email, self::PASSWORD, false);
        self::assertResponseRedirects('/login');
    }
}
