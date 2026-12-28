<?php

namespace App\Tests\Functional\Acquisition;

use App\Tests\Support\AppWebTestCase;

/** Changement d'étape groupé vers « Perdu » : la raison est demandée dans la fenêtre de l'application, plus celle du navigateur. */
final class PerteGroupeeTest extends AppWebTestCase
{
    public function testRaisonDemandeeDansLaFenetreDeLApplication(): void
    {
        $this->login($this->createUser('ROLE_ADMIN'));
        $this->createLead();
        $this->client->request('GET', '/acquisition/leads');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('dialog#site-confirm');
        self::assertSelectorExists('form[data-aq-perte][data-confirm-reason][data-confirm-reason-required] input[type="hidden"][name="reason"]');
        // La fenêtre du navigateur ne reste qu'en secours, si la fenêtre de l'application n'est pas prise en charge.
        $page = (string) $this->client->getResponse()->getContent();
        self::assertSame(1, substr_count($page, 'window.prompt('));
        self::assertStringContainsString("typeof fenetre.showModal === 'function'", $page);
    }
}
