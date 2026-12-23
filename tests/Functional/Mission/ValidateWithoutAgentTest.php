<?php

namespace App\Tests\Functional\Mission;

use App\Entity\CleaningRequest;
use App\Tests\Support\AppWebTestCase;

/** Session 3, point 8 (décision) : valider une demande sans agent reste permis, avec l'alerte dans « À traiter ». */
final class ValidateWithoutAgentTest extends AppWebTestCase
{
    public function testValidationWithoutAgentIsAllowedAndFlagged(): void
    {
        $admin = $this->createUser('ROLE_ADMIN');
        $m = $this->createMission($this->createProperty($this->createUser('ROLE_OWNER'), ['name' => 'Studio Sans Agent']), null, CleaningRequest::STATUS_PENDING, new \DateTime('+3 days'));
        $this->login($admin);
        $crawler = $this->client->request('GET', '/admin/requests/'.$m->getId().'/validate');
        $form = $crawler->filter('form[name="cleaning_request"]')->form();
        $form['cleaning_request[assignedCleaner]'] = '';
        $this->client->submit($form);
        self::assertResponseRedirects();
        $this->client->followRedirect();
        self::assertSelectorTextContains('.alert--warning', 'sans agent');
        self::assertSame(CleaningRequest::STATUS_VALIDATED, $this->reload($m)->getStatus());

        $crawler = $this->client->request('GET', '/admin');
        self::assertStringContainsString('1 mission validée à venir sans agent', $crawler->filter('.dash-todo')->text());
    }
}
