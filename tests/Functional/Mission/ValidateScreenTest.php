<?php

namespace App\Tests\Functional\Mission;

use App\Entity\CleaningRequest;
use App\Tests\Support\AppWebTestCase;

/** Session 3, point 25 : même écran pour valider une demande et modifier une mission validée, titre et bouton adaptés. */
final class ValidateScreenTest extends AppWebTestCase
{
    public function testTitlesAndButtonDependOnCase(): void
    {
        $owner = $this->createUser('ROLE_OWNER');
        $pending = $this->createMission($this->createProperty($owner), null, CleaningRequest::STATUS_PENDING, new \DateTime('+3 days'));
        $validated = $this->createMission($this->createProperty($owner), $this->createUser('ROLE_CLEANER'), CleaningRequest::STATUS_VALIDATED, new \DateTime('+3 days'));
        $this->login($this->createUser('ROLE_ADMIN'));

        $c = $this->client->request('GET', '/admin/requests/'.$pending->getId().'/validate');
        self::assertSelectorTextContains('.form-card__head h2', 'Valider la demande');
        self::assertSelectorTextContains('.form-card__actions button[type="submit"]', 'Valider');
        self::assertSelectorTextContains('title', 'Valider');

        $c = $this->client->request('GET', '/admin/requests/'.$validated->getId().'/validate');
        self::assertSelectorTextContains('.form-card__head h2', 'Modifier la mission');
        self::assertSelectorTextContains('.form-card__actions button[type="submit"]', 'Enregistrer les modifications');
        self::assertSelectorTextContains('title', 'Modifier');
        self::assertStringNotContainsString('Valider et assigner', $c->filter('.form-card')->text());

        // Tous les champs sont au-dessus du bouton (rien n'est rendu après les actions).
        $html = $c->filter('form.form-card__body')->html();
        self::assertGreaterThan(strpos($html, 'scheduledDate'), strpos($html, 'form-card__actions'));
        self::assertGreaterThan(strpos($html, 'assignedCleaner'), strpos($html, 'form-card__actions'));
    }
}
