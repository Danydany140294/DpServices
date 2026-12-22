<?php

namespace App\Tests\Functional\Security;

use App\Controller\PasswordResetController;
use App\Entity\User;
use App\Service\PasswordResetService;
use App\Tests\Support\AppWebTestCase;

/** Partie 2 b : mot de passe oublié. */
final class PasswordResetTest extends AppWebTestCase
{
    /** @var list<\Symfony\Component\Mime\RawMessage> e-mails envoyés par la dernière demande */
    private array $sent = [];

    private function ask(string $email, string $ip = '10.0.0.1'): void
    {
        $this->client->request('GET', '/mot-de-passe/oublie', [], [], ['REMOTE_ADDR' => $ip]);
        $this->client->request('POST', '/mot-de-passe/oublie', ['email' => $email, '_token' => $this->csrf('forgot_password')], [], ['REMOTE_ADDR' => $ip]);
        $this->sent = self::getMailerMessages();
    }

    private function answer(): string
    {
        self::assertResponseRedirects('/login');
        $this->client->followRedirect();

        return $this->client->getCrawler()->filter('.success')->text();
    }

    private function linkFromLastEmail(): string
    {
        self::assertCount(1, $this->sent);
        $email = $this->sent[0];
        \assert($email instanceof \Symfony\Component\Mime\Email);
        self::assertSame(1, preg_match('#https?://[^/\s"]+(/mot-de-passe/nouveau/[A-Za-z0-9_-]+)#', (string) $email->getTextBody(), $m));

        return $m[1];
    }

    public function testFullResetIsSingleUseAndShortLived(): void
    {
        $user = $this->createUser('ROLE_OWNER', ['email' => 'reset1@example.test']);
        $this->ask('RESET1@example.test ');
        $answer = $this->answer();
        self::assertStringContainsString('Si un compte actif existe', $answer);
        $path = $this->linkFromLastEmail();

        $u = $this->reload($user);
        self::assertNotNull($u->getPasswordResetTokenHash());
        self::assertStringNotContainsString($u->getPasswordResetTokenHash(), $path, 'seule l\'empreinte est stockée');
        $minutes = ($u->getPasswordResetExpiresAt()->getTimestamp() - time()) / 60;
        self::assertEqualsWithDelta(PasswordResetService::VALIDITY_MINUTES, $minutes, 1.5);

        $this->client->request('GET', $path);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));
        self::assertResponseHeaderSame('Referrer-Policy', 'no-referrer');
        $this->client->request('POST', $path, ['password' => 'court', 'password_confirm' => 'court', '_token' => $this->csrf('reset_password')]);
        self::assertResponseStatusCodeSame(422);
        $this->client->request('POST', $path, ['password' => 'nouveau-mot-de-passe-solide', 'password_confirm' => 'nouveau-mot-de-passe-solide', '_token' => $this->csrf('reset_password')]);
        self::assertResponseRedirects('/login');

        // Connexion avec le nouveau mot de passe.
        $this->client->request('GET', '/login');
        $this->client->submitForm('Se connecter', ['_username' => 'reset1@example.test', '_password' => 'nouveau-mot-de-passe-solide']);
        self::assertResponseRedirects();
        self::assertStringNotContainsString('/login', (string) $this->client->getResponse()->headers->get('Location'));

        // Usage unique.
        $this->client->request('GET', '/logout');
        $this->client->getCookieJar()->clear();
        $this->client->request('GET', $path);
        self::assertResponseStatusCodeSame(404);
    }

    public function testSameAnswerWhetherAccountExistsOrNot(): void
    {
        $this->createUser('ROLE_CLEANER', ['email' => 'exists@example.test']);
        $this->createUser('ROLE_CLEANER', ['email' => 'off@example.test', 'active' => false]);

        $this->ask('exists@example.test', '10.0.0.2');
        self::assertCount(1, $this->sent, 'compte actif : e-mail envoyé');
        $a = $this->answer();
        $this->ask('nobody@example.test', '10.0.0.3');
        self::assertCount(0, $this->sent, 'compte inconnu : rien');
        $b = $this->answer();
        $this->ask('off@example.test', '10.0.0.4');
        self::assertCount(0, $this->sent, 'compte désactivé : rien');
        $c = $this->answer();

        self::assertSame($a, $b);
        self::assertSame($a, $c);
        self::assertSame(sprintf(PasswordResetController::SAME_ANSWER, PasswordResetService::VALIDITY_MINUTES), $a);
    }

    public function testExpiredLinkIsRefused(): void
    {
        $user = $this->createUser('ROLE_OWNER', ['email' => 'late@example.test']);
        $this->ask('late@example.test');
        $path = $this->linkFromLastEmail();
        $u = $this->reload($user);
        $u->setPasswordResetExpiresAt(new \DateTimeImmutable('-1 minute'));
        $this->em->flush();
        $this->client->request('GET', $path);
        self::assertResponseStatusCodeSame(404);
        self::assertSelectorTextContains('.error', 'invalide, expiré ou déjà utilisé');
    }

    public function testAttemptsAreLimitedWithoutChangingTheAnswer(): void
    {
        $this->createUser('ROLE_OWNER', ['email' => 'spam@example.test']);
        $sent = 0;
        for ($i = 0; $i < 5; ++$i) {
            // IP différente à chaque fois : seule la limite par adresse joue.
            $this->ask('spam@example.test', '10.1.0.'.$i);
            $sent += count($this->sent);
            self::assertStringContainsString('Si un compte actif existe', $this->answer());
        }
        self::assertSame(3, $sent, '3 e-mails par heure au plus pour une même adresse');

        $users = [];
        for ($i = 0; $i < 7; ++$i) {
            $users[] = $this->createUser('ROLE_OWNER', ['email' => 'ip'.$i.'@example.test']);
        }
        $sent = 0;
        foreach ($users as $u) {
            $this->ask((string) $u->getEmail(), '10.9.9.9');
            $sent += count($this->sent);
            $this->answer();
        }
        self::assertSame(5, $sent, '5 demandes par 15 minutes au plus pour une même IP');
    }

    public function testCsrfRequiredAndLoginPageLinksToIt(): void
    {
        $this->createUser('ROLE_OWNER', ['email' => 'csrf@example.test']);
        $this->client->request('POST', '/mot-de-passe/oublie', ['email' => 'csrf@example.test']);
        self::assertResponseStatusCodeSame(403);
        self::assertCount(0, self::getMailerMessages());

        $this->client->request('GET', '/login');
        self::assertSelectorExists('a[href="/mot-de-passe/oublie"]');
    }

    public function testResetDoesNotLogTheToken(): void
    {
        $this->createUser('ROLE_OWNER', ['email' => 'log@example.test']);
        $this->ask('log@example.test');
        $path = $this->linkFromLastEmail();
        $token = basename($path);
        $logs = $this->em->getConnection()->fetchFirstColumn('SELECT coalesce(action, \'\') || \' \' || coalesce(description, \'\') FROM activity_log');
        foreach ($logs as $line) {
            self::assertStringNotContainsString($token, (string) $line);
        }
    }
}
