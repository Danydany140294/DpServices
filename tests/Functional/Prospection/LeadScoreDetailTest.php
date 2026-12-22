<?php

namespace App\Tests\Functional\Prospection;

use App\Tests\Support\AppWebTestCase;

/** Point E29 : le détail du score est visible sur la fiche prospect. */
final class LeadScoreDetailTest extends AppWebTestCase
{
    public function testLeadPageShowsScoreDetailAndStaleScore(): void
    {
        $this->login($this->createUser('ROLE_ADMIN'));
        $lead = $this->createLead(['city' => 'Nimes', 'score' => 0, 'setters' => ['setWebsite' => 'https://exemple.fr']]);
        $this->client->request('GET', '/acquisition/leads/'.$lead->getId());
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.score-detail', 'Ville prioritaire');
        self::assertSelectorTextContains('.score-detail', 'Site web renseigné');
        self::assertSelectorTextContains('.score-detail', '20');
        self::assertSelectorTextContains('.score-detail__stale', 'Score enregistré : 0');
    }
}
