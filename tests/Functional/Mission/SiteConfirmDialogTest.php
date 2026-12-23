<?php

namespace App\Tests\Functional\Mission;

use App\Entity\CleaningRequest;
use App\Tests\Support\AppWebTestCase;

/** Session 3, point 13 : « Terminer » demande une confirmation dans une fenêtre du site, pas celle du navigateur. */
final class SiteConfirmDialogTest extends AppWebTestCase
{
    public function testCompleteButtonUsesSiteDialog(): void
    {
        $agent = $this->createUser('ROLE_CLEANER');
        $this->createMission($this->createProperty($this->createUser('ROLE_OWNER')), $agent, CleaningRequest::STATUS_VALIDATED, new \DateTime('today'));
        $this->createMission($this->createProperty($this->createUser('ROLE_OWNER')), $agent, CleaningRequest::STATUS_VALIDATED, new \DateTime('-2 days'));
        $this->login($agent);
        $crawler = $this->client->request('GET', '/cleaner');

        $forms = $crawler->filter('form[action$="/complete"]');
        self::assertCount(2, $forms, 'mission du jour et mission « À terminer »');
        foreach ($forms as $form) {
            self::assertStringContainsString('terminée', (string) $form->getAttribute('data-confirm'));
            self::assertSame('', (string) $form->getAttribute('onsubmit'));
        }
        self::assertCount(1, $crawler->filter('dialog#site-confirm'), 'fenêtre du site présente');
        self::assertStringNotContainsString('confirm(', $crawler->filter('dialog#site-confirm')->ancestors()->first()->html());
    }
}
