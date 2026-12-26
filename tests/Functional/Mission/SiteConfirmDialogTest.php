<?php

namespace App\Tests\Functional\Mission;

use App\Entity\CleaningRequest;
use App\Tests\Support\AppWebTestCase;

/**
 * Session 3, point 13 : jamais la fenêtre « confirm » du navigateur, toujours celle du site.
 * LOT 3 : « Terminer » se fait sur l'écran Terminer (glisser + vrai bouton) ; s'il reste des envois
 * en attente, assets/js/agent.js pose la question avec la fenêtre du site (data-confirm).
 */
final class SiteConfirmDialogTest extends AppWebTestCase
{
    public function testCompleteButtonUsesSiteDialog(): void
    {
        $agent = $this->createUser('ROLE_CLEANER');
        $today = $this->createMission($this->createProperty($this->createUser('ROLE_OWNER')), $agent, CleaningRequest::STATUS_VALIDATED, new \DateTime('today'));
        $late = $this->createMission($this->createProperty($this->createUser('ROLE_OWNER')), $agent, CleaningRequest::STATUS_VALIDATED, new \DateTime('-2 days'));
        $this->login($agent);

        foreach ([$today, $late] as $m) {
            $crawler = $this->client->request('GET', '/cleaner/mission/'.$m->getId().'/terminer');
            $forms = $crawler->filter('form[action="/cleaner/'.$m->getId().'/complete"]');
            self::assertCount(1, $forms, 'mission du jour et mission « À terminer »');
            self::assertSame('', (string) $forms->attr('onsubmit'));
            self::assertCount(1, $forms->filter('button[type="submit"]'), 'un vrai bouton à côté du « glisser »');
            self::assertCount(1, $crawler->filter('dialog#site-confirm'), 'fenêtre du site présente');
            self::assertStringNotContainsString('confirm(', $crawler->filter('dialog#site-confirm')->ancestors()->first()->html());
        }
        $js = (string) file_get_contents(__DIR__.'/../../../assets/js/agent.js');
        self::assertStringNotContainsString('window.confirm', $js);
        self::assertStringContainsString('dataset.confirm', $js);
    }
}
