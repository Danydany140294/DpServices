<?php

namespace App\Tests\Functional;

use App\Entity\ActivityLog;
use App\Entity\CleaningRequest;
use App\Entity\Notification;
use App\Entity\User;
use App\Service\Privacy\PersonalDataService;
use App\Tests\Support\AppWebTestCase;

/**
 * Partie 2 h : export et anonymisation d'une personne par l'admin.
 * Exécuté UNIQUEMENT sur la base de test (AppWebTestCase refuse toute base sans suffixe _test).
 */
final class PersonalDataTest extends AppWebTestCase
{
    public function testExportContainsDataButNoSecret(): void
    {
        $admin = $this->createUser('ROLE_ADMIN');
        $owner = $this->createUser('ROLE_OWNER', ['firstname' => 'Jeanne', 'email' => 'jeanne@example.test']);
        $property = $this->createProperty($owner, ['name' => 'Gîte des Pins']);
        $this->createMission($property, null, CleaningRequest::STATUS_PENDING, new \DateTime('+2 days'));
        $this->login($admin);

        $this->client->request('GET', '/admin/users/'.$owner->getId().'/donnees');
        self::assertResponseIsSuccessful();
        $this->client->request('POST', '/admin/users/'.$owner->getId().'/donnees/export', ['_token' => $this->csrf('personal_export'.$owner->getId())]);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('attachment', (string) $this->client->getResponse()->headers->get('Content-Disposition'));
        self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));

        $raw = (string) $this->client->getResponse()->getContent();
        $data = json_decode($raw, true, 512, \JSON_THROW_ON_ERROR);
        self::assertSame('Jeanne', $data['compte']['prenom']);
        self::assertSame('jeanne@example.test', $data['compte']['email']);
        self::assertSame('Gîte des Pins', $data['logements'][0]['nom']);
        self::assertCount(1, $data['missions']);
        self::assertStringNotContainsString('$2y$', $raw, 'pas d\'empreinte de mot de passe');
        self::assertStringNotContainsStringIgnoringCase('password', $raw);
        self::assertStringNotContainsStringIgnoringCase('token', $raw);
        self::assertStringNotContainsStringIgnoringCase('access_codes', $raw);

        $this->client->request('POST', '/admin/users/'.$owner->getId().'/donnees/export');
        self::assertResponseStatusCodeSame(403, 'jeton CSRF exigé');
    }

    public function testAnonymizationNeedsDoubleConfirmation(): void
    {
        $admin = $this->createUser('ROLE_ADMIN');
        $agent = $this->createUser('ROLE_CLEANER', ['email' => 'agent.x@example.test']);
        $this->login($admin);
        $url = '/admin/users/'.$agent->getId().'/donnees/anonymiser';
        $token = $this->csrf('personal_anonymize'.$agent->getId());

        $this->client->request('POST', $url, ['_token' => $token, 'email_confirm' => 'agent.x@example.test']);
        self::assertResponseRedirects();
        self::assertSame('agent.x@example.test', $this->reload($agent)->getEmail(), 'sans la case : rien');

        $this->client->request('POST', $url, ['_token' => $token, 'confirm' => '1', 'email_confirm' => 'autre@example.test']);
        self::assertSame('agent.x@example.test', $this->reload($agent)->getEmail(), 'mauvais e-mail : rien');

        $this->client->request('POST', $url, ['confirm' => '1', 'email_confirm' => 'agent.x@example.test']);
        self::assertResponseStatusCodeSame(403, 'sans jeton : refusé');
        self::assertSame('agent.x@example.test', $this->reload($agent)->getEmail());
    }

    public function testAnonymizationErasesIdentityKeepsActivity(): void
    {
        $admin = $this->createUser('ROLE_ADMIN');
        $agent = $this->createUser('ROLE_CLEANER', ['firstname' => 'Rosalie', 'email' => 'rosalie@example.test']);
        $agentId = $agent->getId();
        $owner = $this->createUser('ROLE_OWNER');
        $past = $this->createMission($this->createProperty($owner), $agent, CleaningRequest::STATUS_COMPLETED, new \DateTime('-3 days'));
        $future = $this->createMission($this->createProperty($owner), $agent, CleaningRequest::STATUS_VALIDATED, new \DateTime('+3 days'));
        $this->createNotification($agent);
        $this->em->flush();
        $this->login($admin);
        // Une ligne d'historique qui cite la personne.
        static::getContainer()->get(\App\Service\ActivityLogService::class)->log('Utilisateur modifié', 'Rosalie '.$agent->getLastname(), 'Utilisateur n° '.$agentId, [['field' => 'E-mail', 'old' => 'rosalie@example.test', 'new' => 'rosalie@example.test']]);

        $this->client->request('POST', '/admin/users/'.$agentId.'/donnees/anonymiser', ['_token' => $this->csrf('personal_anonymize'.$agentId), 'confirm' => '1', 'email_confirm' => ' Rosalie@Example.test ']);
        self::assertResponseRedirects('/admin/users');

        $this->em->clear();
        $u = $this->em->find(User::class, $agentId);
        self::assertSame('anonyme-'.$agentId.'@'.PersonalDataService::ANONYMOUS_DOMAIN, $u->getEmail());
        self::assertSame('Anonyme', $u->getFirstname());
        self::assertNull($u->getPhone());
        self::assertFalse($u->isActive());
        self::assertStringStartsWith('!anonymise-', (string) $u->getPassword(), 'connexion impossible');
        self::assertSame(0, $this->em->getRepository(Notification::class)->count(['recipient' => $agentId]));
        self::assertNotNull($this->em->find(CleaningRequest::class, $past->getId())?->getAssignedCleaner(), 'mission passée gardée');
        self::assertNull($this->em->find(CleaningRequest::class, $future->getId())?->getAssignedCleaner(), 'mission à venir libérée');

        $history = (string) json_encode($this->em->getConnection()->fetchAllAssociative('SELECT description, subject, changes FROM activity_log'), \JSON_UNESCAPED_UNICODE);
        self::assertStringNotContainsString('Rosalie', $history);
        self::assertStringNotContainsString('rosalie@example.test', $history);
        self::assertNotNull($this->em->getRepository(ActivityLog::class)->findOneBy(['action' => 'Données personnelles anonymisées', 'subject' => 'Utilisateur n° '.$agentId]));

        // Déjà anonymisé : refusé ensuite.
        $this->client->request('GET', '/admin/users/'.$agentId.'/donnees');
        self::assertSelectorTextContains('body', 'déjà anonymisé');
        self::assertSelectorNotExists('form[action$="/anonymiser"]');
    }

    public function testAdminAccountsAndSelfAreProtected(): void
    {
        $admin = $this->createUser('ROLE_ADMIN', ['email' => 'chef@example.test']);
        $other = $this->createUser('ROLE_ADMIN', ['email' => 'second@example.test']);
        $this->login($admin);
        foreach ([$admin, $other] as $target) {
            $this->client->request('POST', '/admin/users/'.$target->getId().'/donnees/anonymiser', ['_token' => $this->csrf('personal_anonymize'.$target->getId()), 'confirm' => '1', 'email_confirm' => $target->getEmail()]);
            self::assertSame($target->getEmail(), $this->reload($target)->getEmail());
        }
    }
}
