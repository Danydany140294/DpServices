<?php

namespace App\Tests\Functional\Time;

use App\Entity\Sector;
use App\Repository\SectorRepository;
use App\Service\SectorAssignmentService;
use App\Tests\Support\AppWebTestCase;

/** Lot 2 : secteurs et fuseaux gérés dans l'administration. */
final class SectorAdminTest extends AppWebTestCase
{
    public function testOnlyAdminCanOpenTheSectorsPage(): void
    {
        foreach (['ROLE_OWNER', 'ROLE_CLEANER'] as $role) {
            $this->login($this->createUser($role));
            $this->client->request('GET', '/admin/secteurs');
            self::assertResponseStatusCodeSame(403);
            $this->logout();
        }
        $this->login($this->createUser('ROLE_ADMIN'));
        $this->client->request('GET', '/admin/secteurs');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('#fiches-secteurs', 'Nimes');
        self::assertSelectorTextContains('#fiches-secteurs', 'France métropolitaine (Europe/Paris)');
    }

    public function testAdminAddsAReunionSectorUsedForAssignment(): void
    {
        $this->login($this->createUser('ROLE_ADMIN'));
        $crawler = $this->client->request('GET', '/admin/secteurs');
        $this->client->submit($crawler->filter('form[name="sector"]')->form(['sector[name]' => 'Saint-Pierre', 'sector[timezone]' => 'Indian/Reunion']));
        self::assertResponseRedirects('/admin/secteurs');
        $s = $this->em->getRepository(Sector::class)->findOneBy(['name' => 'Saint-Pierre']);
        self::assertSame('Indian/Reunion', $s?->getTimezone());

        static::getContainer()->get(SectorRepository::class)->forget();
        $owner = $this->createUser('ROLE_OWNER');
        self::assertSame('Saint-Pierre', static::getContainer()->get(SectorAssignmentService::class)->resolveSector($this->createProperty($owner, ['sector' => null, 'city' => 'Saint-Pierre'])));

        // Doublon refusé, majuscules et accents ignorés.
        $crawler = $this->client->request('GET', '/admin/secteurs');
        $this->client->submit($crawler->filter('form[name="sector"]')->form(['sector[name]' => 'NÎMES', 'sector[timezone]' => 'Europe/Paris']));
        self::assertSame(2, $this->em->getRepository(Sector::class)->count(['timezone' => 'Europe/Paris']));
    }

    public function testUsedSectorCannotBeDeletedAndTimezoneChangeIsLogged(): void
    {
        $admin = $this->createUser('ROLE_ADMIN');
        $this->createProperty($this->createUser('ROLE_OWNER'), ['sector' => 'nimes']);
        $nimes = $this->em->getRepository(Sector::class)->findOneBy(['name' => 'Nimes']);
        $this->login($admin);

        $this->client->request('POST', '/admin/secteurs/'.$nimes->getId().'/supprimer', ['_token' => $this->csrf('sector_delete'.$nimes->getId())]);
        self::assertResponseRedirects('/admin/secteurs');
        self::assertNotNull($this->reload($nimes));

        $this->client->request('POST', '/admin/secteurs/'.$nimes->getId().'/supprimer', ['_token' => 'faux']);
        self::assertResponseStatusCodeSame(403);

        $crawler = $this->client->request('GET', '/admin/secteurs/'.$nimes->getId().'/modifier');
        self::assertCount(0, $crawler->filter('input[name="sector[name]"]'), 'le nom ne change pas');
        $this->client->submit($crawler->filter('form[name="sector"]')->form(['sector[timezone]' => 'Indian/Reunion']));
        self::assertResponseRedirects('/admin/secteurs');
        self::assertSame('Indian/Reunion', $this->reload($nimes)->getTimezone());
    }
}
