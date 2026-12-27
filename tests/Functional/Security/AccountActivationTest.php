<?php

namespace App\Tests\Functional\Security;

use App\Entity\User;
use App\Service\AccountActivationService;
use App\Tests\Support\AppWebTestCase;
use Symfony\Component\Mime\Email;

/**
 * Décision 7 : aucun mot de passe par e-mail ni à l'écran. Lien d'activation
 * à usage unique, valable 48 h, jeton stocké haché, renvoi par l'admin.
 */
final class AccountActivationTest extends AppWebTestCase
{
    private function activationUrlFromEmail(): string
    {
        /** @var Email $email */
        $email = self::getMailerMessage();
        self::assertNotNull($email, 'Un e-mail d\'activation devait partir');
        self::assertSame(1, preg_match('#https?://[^/\s"]+(/activation/[A-Za-z0-9_-]+)#', (string) $email->getTextBody(), $m));

        return $m[1];
    }

    public function testAdminCreatesUserWithoutPasswordAndActivationLinkIsSent(): void
    {
        $this->login($this->createUser('ROLE_ADMIN'));
        $crawler = $this->client->request('GET', '/admin/users/new');
        self::assertCount(0, $crawler->filter('input[type="password"]'), 'L\'admin ne choisit plus le mot de passe');

        $form = $crawler->filter('form:not(.logout-form)')->form();
        $form['user[firstname]'] = 'Lina';
        $form['user[lastname]'] = 'Testeuse';
        $form['user[email]'] = 'lina.activation@example.test';
        $form['user[phone]'] = '0639980000';
        $form['user[roles]'] = ['ROLE_CLEANER'];
        $this->client->submit($form);
        self::assertResponseRedirects('/admin/users');

        self::assertEmailCount(1);
        /** @var Email $email */
        $email = self::getMailerMessage();
        self::assertStringNotContainsStringIgnoringCase('mot de passe :', (string) $email->getHtmlBody());
        $path = $this->activationUrlFromEmail();

        $user = $this->em->getRepository(User::class)->findOneBy(['email' => 'lina.activation@example.test']);
        $token = substr($path, strlen('/activation/'));
        self::assertNotSame($token, $user->getActivationTokenHash(), 'Le jeton ne doit pas être stocké en clair');
        self::assertSame(hash('sha256', $token), $user->getActivationTokenHash());
        self::assertEqualsWithDelta((new \DateTimeImmutable('+48 hours'))->getTimestamp(), $user->getActivationTokenExpiresAt()->getTimestamp(), 120);

        // Le titulaire choisit son mot de passe.
        $this->client->getCookieJar()->clear();
        $this->client->request('GET', $path);
        self::assertResponseIsSuccessful();
        $this->client->submitForm('Activer mon compte', [
            'password' => 'un-mot-de-passe-solide',
            'password_confirm' => 'un-mot-de-passe-solide',
        ]);
        self::assertResponseRedirects('/login');
        $user = $this->reload($user);
        self::assertNull($user->getActivationTokenHash());

        // Lien à usage unique.
        $this->client->request('GET', $path);
        self::assertResponseStatusCodeSame(404);
        self::assertSelectorTextContains('body', 'invalide ou expiré');

        // Connexion avec le mot de passe choisi.
        $crawler = $this->client->request('GET', '/login');
        $this->client->submit($crawler->filter('form:not(.logout-form)')->form(), ['_username' => 'lina.activation@example.test', '_password' => 'un-mot-de-passe-solide']);
        self::assertResponseRedirects('/dashboard');
    }

    public function testExpiredLinkIsRefused(): void
    {
        $user = $this->createUser('ROLE_OWNER');
        $token = static::getContainer()->get(AccountActivationService::class)->createToken($user);
        $user->setActivationTokenExpiresAt(new \DateTimeImmutable('-1 minute'));
        $this->em->flush();

        $this->client->request('GET', '/activation/'.$token);
        self::assertResponseStatusCodeSame(404);
    }

    public function testDisabledAccountCannotBeActivated(): void
    {
        $user = $this->createUser('ROLE_OWNER', ['active' => false]);
        $token = static::getContainer()->get(AccountActivationService::class)->createToken($user);
        $this->em->flush();

        $this->client->request('GET', '/activation/'.$token);
        self::assertResponseStatusCodeSame(404);
    }

    public function testPasswordRulesAreEnforced(): void
    {
        $user = $this->createUser('ROLE_OWNER');
        $token = static::getContainer()->get(AccountActivationService::class)->createToken($user);
        $this->em->flush();

        $this->client->request('GET', '/activation/'.$token);
        $this->client->submitForm('Activer mon compte', ['password' => 'court', 'password_confirm' => 'court']);
        self::assertResponseStatusCodeSame(422);
        $this->client->submitForm('Activer mon compte', ['password' => 'un-mot-de-passe-solide', 'password_confirm' => 'un-autre-mot-de-passe']);
        self::assertResponseStatusCodeSame(422);
        $user = $this->reload($user);
        self::assertNotNull($user->getActivationTokenHash());
    }

    public function testAdminCanResendActivationLink(): void
    {
        $user = $this->createUser('ROLE_CLEANER');
        $this->login($this->createUser('ROLE_ADMIN'));
        $this->client->request('POST', '/admin/users/'.$user->getId().'/send-activation', ['_token' => $this->csrf('send_activation'.$user->getId())]);
        self::assertResponseRedirects('/admin/users');
        self::assertEmailCount(1);
        $user = $this->reload($user);
        self::assertNotNull($user->getActivationTokenHash());
    }

    public function testResendRequiresCsrf(): void
    {
        $user = $this->createUser('ROLE_CLEANER');
        $this->login($this->createUser('ROLE_ADMIN'));
        $this->client->request('POST', '/admin/users/'.$user->getId().'/send-activation');
        self::assertResponseStatusCodeSame(403);
        self::assertEmailCount(0);
    }

    /** SUITE B6 : la conversion ne donne plus aucun accès ; le lien part seulement depuis Utilisateurs. */
    public function testLeadConversionSendsNoAccessAndShowsNoPassword(): void
    {
        $lead = $this->createLead(['email' => 'client.converti@example.test']);
        $this->login($this->createUser('ROLE_ADMIN'));
        $this->client->request('POST', '/acquisition/leads/'.$lead->getId().'/convert', ['_token' => $this->csrf('lead_convert'.$lead->getId())]);
        self::assertResponseRedirects();
        self::assertEmailCount(0);

        $this->client->followRedirect();
        self::assertSelectorTextNotContains('body', 'Mot de passe temporaire');
        self::assertSelectorTextContains('body', 'lien d\'activation');
    }
}
