<?php

namespace App\Tests\Functional\Mission;

use App\Entity\CleaningRequest;
use App\Tests\Support\AppWebTestCase;

/** Session 3, point 24 : le motif de « Renvoyer à l'agent » se saisit dans une fenêtre du site, pas avec prompt(). */
final class RejectReasonDialogTest extends AppWebTestCase
{
    public function testRejectFormUsesSiteDialogWithReason(): void
    {
        $m = $this->createMission($this->createProperty($this->createUser('ROLE_OWNER')), $this->createUser('ROLE_CLEANER'), CleaningRequest::STATUS_AWAITING_VALIDATION, new \DateTime('today'));
        $this->login($this->createUser('ROLE_ADMIN'));
        $crawler = $this->client->request('GET', '/admin/requests');
        $form = $crawler->filter('form[action$="/'.$m->getId().'/reject-completion"]');
        self::assertCount(1, $form);
        self::assertSame('', (string) $form->attr('onsubmit'));
        self::assertNotEmpty($form->attr('data-confirm'));
        self::assertStringContainsString('Motif', (string) $form->attr('data-confirm-reason'));
        self::assertCount(1, $form->filter('input[type="hidden"][name="reason"]'));
        self::assertStringNotContainsString('prompt(', $crawler->filter('.dem-cartes')->html(), 'plus de prompt() dans la liste');
    }
}
