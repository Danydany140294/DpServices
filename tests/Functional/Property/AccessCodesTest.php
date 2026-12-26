<?php

namespace App\Tests\Functional\Property;

use App\Entity\CleaningRequest;
use App\Entity\Property;
use App\Service\Property\AccessCodeCipher;
use App\Tests\Support\AppWebTestCase;

/** Partie 2 c : codes d'accès chiffrés en base, visibles seulement par les bonnes personnes. */
final class AccessCodesTest extends AppWebTestCase
{
    private const CODES = 'Digicode 4821B, boîte à clés 0907';

    private function propertyWithCodes(\App\Entity\User $owner): Property
    {
        $p = $this->createProperty($owner, ['name' => 'Villa Codes']);
        $p->setAccessCodesEncrypted(static::getContainer()->get(AccessCodeCipher::class)->encrypt(self::CODES));
        $p->setInstructions('Se garer devant le portail.');
        $this->em->flush();

        return $p;
    }

    public function testCipherRoundTripAndWrongKey(): void
    {
        $c = static::getContainer()->get(AccessCodeCipher::class);
        $a = $c->encrypt(self::CODES);
        $b = $c->encrypt(self::CODES);
        self::assertNotSame($a, $b, 'IV aléatoire');
        self::assertStringNotContainsString('4821', (string) $a);
        self::assertSame(self::CODES, $c->decrypt($a));
        self::assertNull($c->encrypt('  '));

        $other = new AccessCodeCipher(base64_encode(str_repeat('z', 32)));
        $this->expectException(\RuntimeException::class);
        $other->decrypt($a);
    }

    public function testMissingKeyRefusesToStore(): void
    {
        $none = new AccessCodeCipher('');
        self::assertFalse($none->isConfigured());
        self::assertNull($none->encrypt(''));
        $this->expectException(\RuntimeException::class);
        $none->encrypt('1234');
    }

    public function testAdminSavesCodesEncryptedAndTracedWithoutValue(): void
    {
        $admin = $this->createUser('ROLE_ADMIN');
        $owner = $this->createUser('ROLE_OWNER');
        $p = $this->createProperty($owner);
        $this->login($admin);
        $crawler = $this->client->request('GET', '/admin/properties/'.$p->getId().'/edit');
        $form = $crawler->filter('form[name="property"]')->form();
        $form['property[accessCodes]'] = self::CODES;
        $form['property[instructions]'] = 'Linge dans le placard du couloir.';
        $this->client->submit($form);
        self::assertResponseRedirects('/admin/properties');

        $raw = $this->em->getConnection()->fetchAssociative('SELECT access_codes_encrypted, instructions FROM property WHERE id = ?', [$p->getId()]);
        self::assertStringStartsWith('v1:', (string) $raw['access_codes_encrypted']);
        self::assertStringNotContainsString('4821', (string) $raw['access_codes_encrypted'], 'jamais en clair en base');
        self::assertSame('Linge dans le placard du couloir.', $raw['instructions']);

        $logs = $this->em->getConnection()->fetchFirstColumn("SELECT coalesce(action,'') || ' ' || coalesce(description,'') FROM activity_log");
        self::assertContains('Codes d\'accès modifiés '.$p->getName(), $logs);
        foreach ($logs as $line) {
            self::assertStringNotContainsString('4821', (string) $line, 'jamais dans le journal');
        }

        // Relecture dans le formulaire, page jamais mise en cache.
        $crawler = $this->client->request('GET', '/admin/properties/'.$p->getId().'/edit');
        self::assertSame(self::CODES, $crawler->filter('textarea[name="property[accessCodes]"]')->text());
        self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));
    }

    public function testOwnerSeesOwnCodesOnlyAndAgentOnlyAroundMissionDate(): void
    {
        $owner = $this->createUser('ROLE_OWNER');
        $stranger = $this->createUser('ROLE_OWNER');
        $p = $this->propertyWithCodes($owner);
        $this->createProperty($stranger, ['name' => 'Autre logement']);

        $this->login($owner);
        $this->client->request('GET', '/owner/properties');
        self::assertStringContainsString('4821B', (string) $this->client->getResponse()->getContent());
        self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));

        $this->login($stranger);
        $this->client->request('GET', '/owner/properties');
        self::assertStringNotContainsString('4821B', (string) $this->client->getResponse()->getContent());

        $p = $this->em->find(Property::class, $p->getId());
        $agent = $this->createUser('ROLE_CLEANER');
        $far = $this->createMission($p, $agent, CleaningRequest::STATUS_VALIDATED, new \DateTime('+5 days'));
        $this->login($agent);
        $this->client->request('GET', '/api/calendar/events/'.$far->getId().'/details');
        $data = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertNull($data['accessCodes'], 'mission dans 5 jours : pas encore');
        self::assertSame('Se garer devant le portail.', $data['instructions'], 'les consignes, elles, sont visibles');

        $p = $this->em->find(Property::class, $p->getId());
        $agent = $this->em->find(\App\Entity\User::class, $agent->getId());
        $today = $this->createMission($p, $agent, CleaningRequest::STATUS_VALIDATED, new \DateTime('today'));
        $this->client->request('GET', '/api/calendar/events/'.$today->getId().'/details');
        $data = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertSame(self::CODES, $data['accessCodes']);
        self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));
        // LOT 3 : les codes sont sur la fiche (étape « Entrer »), masqués jusqu'au geste « Afficher », jamais en cache.
        $this->client->request('GET', '/cleaner/mission/'.$today->getId());
        self::assertStringContainsString('4821B', (string) $this->client->getResponse()->getContent());
        self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));
        $this->client->request('GET', '/cleaner');
        self::assertStringNotContainsString('4821B', (string) $this->client->getResponse()->getContent(), 'jamais sur l\'accueil');

        // Mission annulée : plus de codes.
        $today = $this->em->find(CleaningRequest::class, $today->getId());
        $today->setStatus(CleaningRequest::STATUS_CANCELLED);
        $this->em->flush();
        $this->client->request('GET', '/api/calendar/events/'.$far->getId().'/details');
        self::assertNull(json_decode((string) $this->client->getResponse()->getContent(), true)['accessCodes']);

        // Un autre agent ne voit pas la mission du tout.
        $this->login($this->createUser('ROLE_CLEANER'));
        $this->client->request('GET', '/api/calendar/events/'.$today->getId().'/details');
        self::assertResponseStatusCodeSame(403);
    }

    /** Session 3, point 5 (décision) : l'agent voit les codes seulement le JOUR de sa mission. */
    public function testAgentSeesCodesOnlyOnMissionDay(): void
    {
        $owner = $this->createUser('ROLE_OWNER');
        $p = $this->propertyWithCodes($owner);
        $policy = static::getContainer()->get(\App\Service\Property\AccessCodePolicy::class);
        foreach (['-2 days' => false, '-1 day' => false, 'today' => true, '+1 day' => false, '+2 days' => false] as $when => $expected) {
            $agent = $this->createUser('ROLE_CLEANER');
            $this->createMission($p, $agent, CleaningRequest::STATUS_VALIDATED, new \DateTime($when));
            self::assertSame($expected, $policy->canSee($agent, $p), $when);
        }
        $done = $this->createUser('ROLE_CLEANER');
        $this->createMission($p, $done, CleaningRequest::STATUS_COMPLETED, new \DateTime('today'));
        self::assertFalse($policy->canSee($done, $p), 'mission terminée et validée : plus de codes');
    }
}
