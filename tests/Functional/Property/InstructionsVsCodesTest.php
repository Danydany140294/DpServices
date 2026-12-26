<?php

namespace App\Tests\Functional\Property;

use App\Entity\ActivityLog;
use App\Entity\CleaningRequest;
use App\Service\ActivityLogService;
use App\Service\Property\AccessCodeHeuristic;
use App\Tests\Support\AppWebTestCase;

/**
 * Session 3, point 3 : un code écrit dans « Consignes » n'est pas chiffré et restait
 * en clair dans l'historique. Zones séparées, avertissement, alerte non bloquante,
 * consignes jamais écrites dans l'historique.
 */
final class InstructionsVsCodesTest extends AppWebTestCase
{
    public function testHeuristicSpotsCodesWithoutFlaggingOrdinaryText(): void
    {
        foreach (['Digicode 4821B', 'Code portail : 1234', 'Boîte à clés 0907 sous le compteur', 'Alarme #2580', 'Wifi : maison2024'] as $text) {
            self::assertTrue(AccessCodeHeuristic::looksLikeCode($text), $text);
        }
        foreach (['Se garer devant le portail.', 'Linge dans le placard du couloir.', 'Appeler le 06 39 98 00 00 en arrivant', 'Code postal 34000', null, ''] as $text) {
            self::assertFalse(AccessCodeHeuristic::looksLikeCode($text), (string) $text);
        }
    }

    public function testFormSeparatesZonesWarnsAndNeverLogsInstructionsText(): void
    {
        $admin = $this->createUser('ROLE_ADMIN');
        $owner = $this->createUser('ROLE_OWNER');
        $p = $this->createProperty($owner);
        $this->login($admin);

        $crawler = $this->client->request('GET', '/admin/properties/'.$p->getId().'/edit');
        self::assertCount(1, $crawler->filter('fieldset.form-section--instructions textarea[name="property[instructions]"]'));
        self::assertCount(1, $crawler->filter('fieldset.form-section--codes textarea[name="property[accessCodes]"]'));
        self::assertStringContainsString('pas chiffré', $crawler->filter('fieldset.form-section--instructions')->text());
        self::assertCount(1, $crawler->filter('[data-code-warning]'));
        self::assertStringContainsString('Chiffrés en base', $crawler->filter('#property_accessCodes_help')->text(), 'texte d\'aide affiché');

        $form = $crawler->filter('form[name="property"]')->form();
        $form['property[instructions]'] = 'Digicode 4821B puis 2e étage';
        $this->client->submit($form);
        self::assertResponseRedirects('/admin/properties');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.msg--attention', 'ressemble à un code');
        self::assertSame('Digicode 4821B puis 2e étage', $this->reload($p)->getInstructions(), 'enregistré quand même : pas de blocage');

        $rows = $this->em->getConnection()->fetchAllAssociative('SELECT description, changes::text AS changes FROM activity_log');
        self::assertNotEmpty($rows);
        foreach ($rows as $row) {
            self::assertStringNotContainsString('4821', (string) $row['description']);
            self::assertStringNotContainsString('4821', (string) $row['changes'], 'consignes jamais en clair dans l\'historique');
        }
        self::assertStringContainsString('Consignes', implode(' ', array_column($rows, 'changes')));
    }

    public function testOldHistoryLinesWithInstructionsTextAreMaskedOnDisplay(): void
    {
        $admin = $this->createUser('ROLE_ADMIN');
        $log = (new ActivityLog())->setAction('Logement modifié')->setDescription('Villa')->setCreatedAt(new \DateTimeImmutable());
        $this->em->persist($log);
        $this->em->flush();
        // Ligne écrite par l'ancienne version, sans passer par le masquage.
        $this->em->getConnection()->executeStatement('UPDATE activity_log SET changes = ? WHERE id = ?', [json_encode([['field' => 'Consignes', 'old' => null, 'new' => 'Digicode 9931']]), $log->getId()]);
        $this->em->clear();
        $admin = $this->em->find($admin::class, $admin->getId());
        $this->login($admin);
        $this->client->request('GET', '/admin/logs');
        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringNotContainsString('9931', $html);
        self::assertStringContainsString(ActivityLogService::MASK, $html);
    }

    public function testAgentSeesSeparateAccessCodesTitle(): void
    {
        $owner = $this->createUser('ROLE_OWNER');
        $agent = $this->createUser('ROLE_CLEANER');
        $p = $this->createProperty($owner);
        $p->setInstructions('Se garer devant le portail.');
        $p->setAccessCodesEncrypted(static::getContainer()->get(\App\Service\Property\AccessCodeCipher::class)->encrypt('Digicode 4821B'));
        $this->em->flush();
        $m = $this->createMission($p, $agent, CleaningRequest::STATUS_VALIDATED, new \DateTime('today'));
        $this->login($agent);
        // LOT 3 : fiche en 4 étapes ; « Entrer » (codes) puis « Consignes et matériel ».
        $crawler = $this->client->request('GET', '/cleaner/mission/'.$m->getId());
        $titles = $crawler->filter('.property-access__title')->each(fn ($n) => trim($n->text()));
        self::assertSame(['Codes d\'accès', 'Consignes'], $titles);
    }
}
