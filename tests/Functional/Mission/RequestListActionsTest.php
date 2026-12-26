<?php

namespace App\Tests\Functional\Mission;

use App\Entity\CleaningRequest;
use App\Tests\Support\AppWebTestCase;

/** Points A4 et A6 : actions selon le statut (affichées ET contrôlées), libellés français. */
final class RequestListActionsTest extends AppWebTestCase
{
    private function row(\Symfony\Component\DomCrawler\Crawler $c, CleaningRequest $m): string
    {
        return $c->filter('.dem-c')->reduce(fn ($tr) => str_contains($tr->html(), '/admin/requests/'.$m->getId().'/') || str_contains($tr->text(), 'Logement '.$m->getId()))->text('');
    }

    public function testActionsShownDependOnStatusAndLabelsAreFrench(): void
    {
        $admin = $this->createUser('ROLE_ADMIN');
        $owner = $this->createUser('ROLE_OWNER');
        $agent = $this->createUser('ROLE_CLEANER');
        $missions = [];
        foreach ([CleaningRequest::STATUS_PENDING, CleaningRequest::STATUS_VALIDATED, CleaningRequest::STATUS_AWAITING_VALIDATION, CleaningRequest::STATUS_COMPLETED, CleaningRequest::STATUS_CANCELLED] as $s) {
            $missions[$s] = $this->createMission($this->createProperty($owner), $agent, $s);
        }
        $this->login($admin);
        $crawler = $this->client->request('GET', '/admin/requests');
        $html = $this->client->getResponse()->getContent();
        foreach (['VALIDATED', 'AWAITING_VALIDATION', 'COMPLETED', 'CANCELLED'] as $code) {
            self::assertStringNotContainsString('>'.$code.'<', $html, 'Aucun code anglais affiché');
        }
        self::assertStringContainsString('Fin à valider', $html);

        $forms = fn (CleaningRequest $m) => array_map(fn ($n) => $n->getAttribute('action'), iterator_to_array($crawler->filter('form[action^="/admin/requests/'.$m->getId().'/"], a[href^="/admin/requests/'.$m->getId().'/"]')));
        $links = fn (CleaningRequest $m) => array_map(fn ($a) => basename($a ?? ''), $forms($m));
        $hrefs = fn (CleaningRequest $m) => array_map(fn ($n) => basename($n->getAttribute('href') ?? ''), iterator_to_array($crawler->filter('a[href^="/admin/requests/'.$m->getId().'/"]')));

        self::assertEqualsCanonicalizing(['cancel'], array_values(array_filter($links($missions['PENDING']))));
        self::assertSame(['validate'], $hrefs($missions['PENDING']));
        self::assertEqualsCanonicalizing(['complete', 'cancel'], array_values(array_filter($links($missions['VALIDATED']))));
        self::assertEqualsCanonicalizing(['complete', 'reject-completion'], array_values(array_filter($links($missions['AWAITING_VALIDATION']))));
        // LOT 3 : « Contrôler » (raison, checklist, photos) avant de valider la fin.
        self::assertSame(['controle', 'times'], $hrefs($missions['AWAITING_VALIDATION']));
        // Mission terminée : seule la correction des heures réelles reste possible (partie 2 e).
        self::assertSame([], array_values(array_filter($links($missions['COMPLETED']))));
        self::assertSame(['times'], $hrefs($missions['COMPLETED']));
        self::assertSame([], array_values(array_filter($links($missions['CANCELLED']))));
        self::assertStringContainsString('Valider la fin', $crawler->filter('body')->text());
        self::assertStringContainsString('Renvoyer à l\'agent', $crawler->filter('body')->text());
    }

    public function testClosedMissionCannotBeValidatedCompletedOrCancelledEvenDirectly(): void
    {
        $admin = $this->createUser('ROLE_ADMIN');
        $owner = $this->createUser('ROLE_OWNER');
        $this->login($admin);
        foreach ([CleaningRequest::STATUS_COMPLETED, CleaningRequest::STATUS_CANCELLED] as $status) {
            $m = $this->createMission($this->createProperty($owner = $this->reload($owner)), $this->createUser('ROLE_CLEANER'), $status);
            $this->client->request('GET', '/admin/requests/'.$m->getId().'/validate');
            self::assertResponseRedirects('/admin/requests');
            $this->client->request('POST', '/admin/requests/'.$m->getId().'/complete', ['_token' => $this->csrf('complete'.$m->getId())]);
            $this->client->request('POST', '/admin/requests/'.$m->getId().'/cancel', ['_token' => $this->csrf('cancel'.$m->getId())]);
            $this->client->request('POST', '/admin/requests/'.$m->getId().'/reject-completion', ['_token' => $this->csrf('reject_completion'.$m->getId())]);
            self::assertSame($status, $this->reload($m)->getStatus());
        }
        // Une mission « fin à valider » ne s'annule pas : on valide la fin ou on la renvoie.
        $m = $this->createMission($this->createProperty($this->reload($owner)), $this->createUser('ROLE_CLEANER'), CleaningRequest::STATUS_AWAITING_VALIDATION);
        $this->client->request('POST', '/admin/requests/'.$m->getId().'/cancel', ['_token' => $this->csrf('cancel'.$m->getId())]);
        self::assertSame(CleaningRequest::STATUS_AWAITING_VALIDATION, $this->reload($m)->getStatus());
    }
}
