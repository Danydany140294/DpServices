<?php

namespace App\Tests\Functional\Security;

use App\Entity\User;
use App\Tests\Support\AppWebTestCase;

/** Points B17 et B18 : modification d'un utilisateur. */
final class UserEditRulesTest extends AppWebTestCase
{
    public function testEditFormHasNoPasswordFieldAndPostedPasswordIsIgnored(): void
    {
        $admin = $this->createUser('ROLE_ADMIN');
        $owner = $this->createUser('ROLE_OWNER');
        $hashBefore = $owner->getPassword();
        $this->login($admin);
        $crawler = $this->client->request('GET', '/admin/users/'.$owner->getId().'/edit');
        self::assertCount(0, $crawler->filter('input[type="password"]'));

        $form = $crawler->filter('form:not(.logout-form)')->form();
        $values = $form->getPhpValues();
        $name = array_key_first($values);
        $values[$name]['plainPassword'] = 'MotDePasseImposeParAdmin1';
        $this->client->request('POST', '/admin/users/'.$owner->getId().'/edit', $values);
        self::assertSame($hashBefore, $this->reload($owner)->getPassword(), 'Le mot de passe ne change jamais par ce formulaire');
    }

    public function testResendLinkWorksForAlreadyActivatedAccountAndSetsNewPassword(): void
    {
        $admin = $this->createUser('ROLE_ADMIN');
        $owner = $this->createUser('ROLE_OWNER');
        $this->login($admin);
        $this->client->request('POST', '/admin/users/'.$owner->getId().'/send-activation', ['_token' => $this->csrf('send_activation'.$owner->getId())]);
        self::assertResponseRedirects('/admin/users');
        self::assertEmailCount(1);
        $body = (string) $this->getMailerMessage()->getHtmlBody().$this->getMailerMessage()->getTextBody();
        self::assertMatchesRegularExpression('#/activation/([A-Za-z0-9_-]{20,100})#', $body);
        preg_match('#/activation/([A-Za-z0-9_-]{20,100})#', $body, $m);

        $this->logout();
        $crawler = $this->client->request('GET', '/activation/'.$m[1]);
        self::assertResponseIsSuccessful();
        $this->client->submit($crawler->filter('form:not(.logout-form)')->form(), ['password' => 'NouveauMotDePasse42', 'password_confirm' => 'NouveauMotDePasse42']);
        self::assertResponseRedirects('/login');
        $hasher = static::getContainer()->get('security.user_password_hasher');
        self::assertTrue($hasher->isPasswordValid($this->reload($owner), 'NouveauMotDePasse42'));
    }

    public function testEditingAnAdminNeverRemovesTheRole(): void
    {
        $admin = $this->createUser('ROLE_ADMIN');
        $other = $this->createUser('ROLE_ADMIN');
        $this->login($admin);
        $crawler = $this->client->request('GET', '/admin/users/'.$other->getId().'/edit');
        self::assertCount(0, $crawler->filter('select[name$="[roles][]"]'));
        $form = $crawler->filter('form:not(.logout-form)')->form();
        $values = $form->getPhpValues();
        $name = array_key_first($values);
        $values[$name]['firstname'] = 'Renommé';
        $values[$name]['roles'] = ['ROLE_OWNER'];
        $this->client->request('POST', '/admin/users/'.$other->getId().'/edit', $values);
        $other = $this->reload($other);
        self::assertContains('ROLE_ADMIN', $other->getRoles());
    }

    public function testLastActiveAdminCannotBeDeactivatedOrDeleted(): void
    {
        $actor = $this->createUser('ROLE_ADMIN');
        $last = $this->createUser('ROLE_ADMIN');
        $repo = $this->em->getRepository(User::class);
        self::assertFalse($repo->isLastActiveAdmin($last), 'Deux admins actifs');

        $actor->setActive(false);
        $this->em->flush();
        self::assertTrue($repo->isLastActiveAdmin($last));

        // Contrôle côté serveur : la session de l'acteur est simulée directement.
        $this->client->loginUser($actor);
        $this->client->request('POST', '/admin/users/'.$last->getId().'/toggle', ['_token' => $this->csrf('toggle'.$last->getId())]);
        $this->client->request('POST', '/admin/users/'.$last->getId().'/delete', ['_token' => $this->csrf('delete'.$last->getId())]);
        $last = $this->reload($last);
        self::assertNotNull($last);
        self::assertTrue($last->isActive());
    }
}
