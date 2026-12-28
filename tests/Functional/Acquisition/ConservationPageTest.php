<?php

namespace App\Tests\Functional\Acquisition;

use App\Entity\CompanySettings;
use App\Entity\Lead;
use App\Tests\Support\AppWebTestCase;

/** Paramètres → Conservation des prospects : désactivée par défaut, simulation avant d'activer, rien n'est effacé ici. */
final class ConservationPageTest extends AppWebTestCase
{
    private function reglage(): ?int
    {
        $this->em->clear();

        return $this->em->find(CompanySettings::class, CompanySettings::SINGLE_ID)?->getProspectConservationMois();
    }

    public function testDesactiveeParDefautPuisSimulationEtActivation(): void
    {
        $this->login($this->createUser('ROLE_ADMIN'));
        $this->createLead(['company' => 'Ancien Fictif', 'setters' => ['setCreatedAt' => new \DateTimeImmutable('-30 months')]]);
        $this->createLead(['company' => 'Client Fictif', 'status' => 'CLIENT', 'setters' => ['setCreatedAt' => new \DateTimeImmutable('-30 months')]]);
        $this->createLead(['company' => 'Récent Fictif']);

        $this->client->request('GET', '/admin/parametres/conservation-prospects');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-cons-etat="desactivee"]');
        self::assertSelectorNotExists('[data-cons-simulation]');

        $crawler = $this->client->request('GET', '/admin/parametres/conservation-prospects?mois=24');
        self::assertSelectorExists('[data-cons-simulation="1"]');
        self::assertStringContainsString('Ancien Fictif', $crawler->filter('[data-cons-simulation]')->text());
        self::assertStringNotContainsString('Client Fictif', $crawler->filter('[data-cons-simulation]')->text());
        self::assertSelectorCount(1, '.aq .btn--principal');
        self::assertSame(3, $this->em->getRepository(Lead::class)->count([]), 'simulation : rien n’est effacé');

        $this->client->submit($crawler->filter('[data-cons-simulation] form[data-confirm]')->form());
        self::assertResponseRedirects('/admin/parametres/conservation-prospects');
        self::assertSame(24, $this->reglage());
        self::assertSame(3, $this->em->getRepository(Lead::class)->count([]), 'activer n’efface rien');
        $this->client->followRedirect();
        self::assertSelectorExists('[data-cons-etat="active"]');

        $crawler = $this->client->getCrawler();
        $this->client->submit($crawler->filter('form[data-confirm] button[value="desactiver"]')->form());
        self::assertNull($this->reglage());
    }

    public function testDureeHorsListeRefusee(): void
    {
        $this->login($this->createUser('ROLE_ADMIN'));
        $this->client->request('POST', '/admin/parametres/conservation-prospects', ['_token' => $this->csrf('conservation_prospects'), 'mois' => 1]);
        self::assertResponseRedirects('/admin/parametres/conservation-prospects');
        self::assertNull($this->reglage());
        $this->client->request('GET', '/admin/parametres/conservation-prospects?mois=1');
        self::assertSelectorNotExists('[data-cons-simulation]');
    }

    public function testReserveALAdministrateur(): void
    {
        $this->login($this->createUser('ROLE_OWNER'));
        $this->client->request('GET', '/admin/parametres/conservation-prospects');
        self::assertResponseStatusCodeSame(403);
    }
}
