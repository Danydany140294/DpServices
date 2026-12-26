<?php

namespace App\Tests\Functional\Mission;

use App\Entity\CleaningRequest;
use App\Entity\Notification;
use App\Entity\User;
use App\Tests\Support\AppWebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Point C.b : parcours complets, les trois rôles se connectant et agissant à
 * tour de rôle. À chaque étape : ce que voit chaque rôle, les actions
 * proposées, les actions interdites (même en appelant l'adresse directement)
 * et les notifications reçues.
 */
final class MissionJourneyTest extends AppWebTestCase
{
    private User $admin;
    private User $owner;
    private User $agent;
    private User $otherAgent;
    private User $otherOwner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->createUser('ROLE_ADMIN');
        $this->owner = $this->createUser('ROLE_OWNER', ['firstname' => 'Camille']);
        $this->agent = $this->createUser('ROLE_CLEANER', ['firstname' => 'Léa']);
        $this->otherAgent = $this->createUser('ROLE_CLEANER', ['firstname' => 'Yanis']);
        $this->otherOwner = $this->createUser('ROLE_OWNER');
    }

    // ------------------------------------------------------------ outils

    /** Version gérée par Doctrine, sans vider la mémoire (contrairement à reload). */
    private function fresh(User $u): User
    {
        return $this->em->find(User::class, $u->getId());
    }

    private function as(User $u): void
    {
        $this->login($this->reload($u));
    }

    /** @return list<string> messages reçus (types) depuis le dernier appel */
    private function inbox(User $u): array
    {
        $out = [];
        foreach ($this->em->getRepository(Notification::class)->findBy(['recipient' => $this->reload($u)], ['id' => 'ASC']) as $n) {
            $out[] = $n->getType();
            $this->em->remove($n);
        }
        $this->em->flush();

        return $out;
    }

    private function page(string $url): Crawler
    {
        $c = $this->client->request('GET', $url);
        self::assertResponseIsSuccessful($url);

        return $c;
    }

    /** Actions proposées à l'admin pour cette mission dans la liste (fin d'URL). */
    private function adminActions(CleaningRequest $m): array
    {
        $c = $this->page('/admin/requests?status='.$this->reload($m)->getStatus());
        $found = [];
        foreach ($c->filter('form[action^="/admin/requests/'.$m->getId().'/"]') as $f) {
            $found[] = basename($f->getAttribute('action'));
        }
        foreach ($c->filter('a[href^="/admin/requests/'.$m->getId().'/"]') as $a) {
            $found[] = basename($a->getAttribute('href'));
        }
        sort($found);

        return $found;
    }

    private function ownerActions(CleaningRequest $m): array
    {
        $c = $this->page('/owner/requests');
        $found = [];
        foreach ($c->filter('form[action="/owner/requests/'.$m->getId().'/cancel"]') as $f) {
            $found[] = 'cancel';
        }
        foreach ($c->filter('a[href="/owner/requests/'.$m->getId().'/edit"]') as $a) {
            $found[] = 'edit';
        }
        sort($found);

        return $found;
    }

    private function agentHasCompleteButton(CleaningRequest $m): bool
    {
        // LOT 3 : le bouton « Terminer » est sur l'écran Terminer de la mission (plus sur l'accueil).
        return $this->page('/cleaner/mission/'.$m->getId().'/terminer')->filter('form[action="/cleaner/'.$m->getId().'/complete"]')->count() > 0;
    }

    private function post(string $url, string $tokenId, array $extra = []): int
    {
        $this->client->request('POST', $url, ['_token' => $this->csrf($tokenId)] + $extra);

        return $this->client->getResponse()->getStatusCode();
    }

    private function statusOf(CleaningRequest $m): string
    {
        return $this->reload($m)->getStatus();
    }

    private function ownerCreatesRequest(string $date = '+4 days', string $time = '10:00'): CleaningRequest
    {
        $property = $this->createProperty($this->fresh($this->owner), ['name' => 'Gîte Parcours']);
        $service = $this->createService();
        $this->as($this->owner);
        $c = $this->page('/owner/requests/new');
        $form = $c->filter('form:not(.logout-form)')->form();
        $values = $form->getPhpValues();
        $name = array_key_first($values);
        $values[$name]['property'] = (string) $property->getId();
        $values[$name]['service'] = (string) $service->getId();
        $values[$name]['scheduledDate'] = (new \DateTime($date))->format('Y-m-d');
        $values[$name]['scheduledTime'] = $time;
        $this->client->request('POST', '/owner/requests/new', $values);
        self::assertResponseRedirects('/owner/requests');

        $m = $this->em->getRepository(CleaningRequest::class)->findOneBy(['property' => $property]);
        self::assertNotNull($m);

        return $m;
    }

    private function adminValidates(CleaningRequest $m, ?User $agent, array $changes = []): void
    {
        $this->as($this->admin);
        $c = $this->page('/admin/requests/'.$m->getId().'/validate');
        $form = $c->filter('form[name="cleaning_request"]')->form();
        $form['cleaning_request[assignedCleaner]'] = $agent ? (string) $agent->getId() : '';
        foreach ($changes as $k => $v) {
            $form['cleaning_request['.$k.']'] = $v;
        }
        $this->client->submit($form);
        $this->assertBackToAdminList();
    }

    /** Retour à la liste des demandes ; depuis la session 3 (point 17), avec l'onglet et les filtres où on l'avait laissée. */
    private function assertBackToAdminList(string $message = ''): void
    {
        self::assertResponseRedirects();
        $location = (string) $this->client->getResponse()->headers->get('Location');
        self::assertSame('/admin/requests', parse_url($location, PHP_URL_PATH), $message);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        self::assertSame([], array_diff(array_keys($query), \App\Repository\MissionListQuery::KEPT_PARAMS), $message);
    }

    // --------------------------------------------------------- parcours

    /** 1. Parcours normal : demande du propriétaire → fin validée. */
    public function testNormalJourney(): void
    {
        $m = $this->ownerCreatesRequest();
        self::assertSame(CleaningRequest::STATUS_PENDING, $this->statusOf($m));
        self::assertSame([Notification::TYPE_REQUEST_CREATED], $this->inbox($this->admin), 'Demande créée → admin');
        self::assertSame([], $this->inbox($this->owner), 'Celui qui agit n\'est pas prévenu');

        // Propriétaire : voit sa demande, peut la modifier et l'annuler.
        self::assertSame(['cancel', 'edit'], $this->ownerActions($m));
        // LOT 5 : le propriétaire lit « En attente de confirmation » (il ne valide rien lui-même).
        self::assertStringContainsString('En attente de confirmation', $this->page('/owner/requests')->text());
        // Un autre propriétaire ne voit rien et ne peut rien.
        $this->as($this->otherOwner);
        self::assertStringNotContainsString('Gîte Parcours', $this->page('/owner/requests')->text());
        self::assertSame(403, $this->post('/owner/requests/'.$m->getId().'/cancel', 'owner_cancel'.$m->getId()));
        $this->client->request('GET', '/owner/requests/'.$m->getId().'/edit');
        self::assertResponseStatusCodeSame(403);
        // Un agent ne voit pas une demande qui ne lui est pas assignée.
        $this->as($this->agent);
        $this->client->request('GET', '/api/calendar/events/'.$m->getId().'/details');
        self::assertResponseStatusCodeSame(403);

        // Admin : actions proposées = valider, annuler.
        $this->as($this->admin);
        self::assertSame(['cancel', 'validate'], $this->adminActions($m));
        $this->adminValidates($m, $this->agent);
        self::assertSame(CleaningRequest::STATUS_VALIDATED, $this->statusOf($m));
        self::assertSame([Notification::TYPE_MISSION_ASSIGNED], $this->inbox($this->agent), 'Validée et assignée → agent');
        self::assertSame([Notification::TYPE_MISSION_VALIDATED], $this->inbox($this->owner), 'Validée → propriétaire');
        self::assertSame([], $this->inbox($this->admin));
        self::assertCount(1, $this->sms()->getSent(), 'SMS à l\'agent : mission validée et à venir');

        // Propriétaire : plus de modification, l'annulation reste possible.
        $this->as($this->owner);
        self::assertSame(['cancel'], $this->ownerActions($m));
        $this->client->request('GET', '/owner/requests/'.$m->getId().'/edit');
        self::assertResponseRedirects('/owner/requests');
        // L'agent voit sa mission (fiche), l'autre agent non.
        $this->as($this->agent);
        $this->page('/api/calendar/events/'.$m->getId().'/details');
        self::assertStringContainsString('Gîte Parcours', $this->page('/cleaner')->text());
        $this->as($this->otherAgent);
        $this->client->request('GET', '/api/calendar/events/'.$m->getId().'/details');
        self::assertResponseStatusCodeSame(403);
        self::assertSame(403, $this->post('/cleaner/'.$m->getId().'/complete', 'cleaner_complete'.$m->getId(), ['finish_reason' => 'no_network']));
        // Agent : ne peut ni annuler, ni déplacer, ni valider (adresses admin).
        $this->as($this->agent);
        self::assertSame(403, $this->post('/admin/requests/'.$m->getId().'/cancel', 'cancel'.$m->getId()));
        $this->client->request('POST', '/api/calendar/events/'.$m->getId().'/move', [], [], ['HTTP_X-CSRF-Token' => $this->csrf('calendar_move'), 'CONTENT_TYPE' => 'application/json'], json_encode(['start' => (new \DateTimeImmutable('+6 days'))->format('Y-m-d\TH:i:s.000\Z')]));
        self::assertGreaterThanOrEqual(400, $this->client->getResponse()->getStatusCode());
        self::assertSame(CleaningRequest::STATUS_VALIDATED, $this->statusOf($m));

        // Session 3, point 7 : pas de fin avant le jour prévu.
        self::assertSame(302, $this->post('/cleaner/'.$m->getId().'/complete', 'cleaner_complete'.$m->getId(), ['finish_reason' => 'no_network']));
        self::assertSame(CleaningRequest::STATUS_VALIDATED, $this->statusOf($m), 'Refusé avant le jour prévu');
        // Le jour prévu arrive (on avance la date de la mission plutôt que l'horloge).
        $this->em->getConnection()->executeStatement('UPDATE cleaning_request SET scheduled_date = ? WHERE id = ?', [(new \DateTime('today'))->format('Y-m-d'), $m->getId()]);
        $this->em->clear();

        // Agent termine.
        self::assertSame(302, $this->post('/cleaner/'.$m->getId().'/complete', 'cleaner_complete'.$m->getId(), ['finish_reason' => 'no_network']));
        self::assertSame(CleaningRequest::STATUS_AWAITING_VALIDATION, $this->statusOf($m));
        self::assertSame([Notification::TYPE_MISSION_AWAITING_VALIDATION, Notification::TYPE_FINISH_WITH_REASON], $this->inbox($this->admin), 'Terminée par l\'agent → admin');
        self::assertSame([], $this->inbox($this->agent));
        self::assertFalse($this->agentHasCompleteButton($m), 'Plus de bouton Terminer');
        // Propriétaire : plus aucune action (le ménage est fait).
        $this->as($this->owner);
        self::assertSame([], $this->ownerActions($m));
        self::assertSame(302, $this->post('/owner/requests/'.$m->getId().'/cancel', 'owner_cancel'.$m->getId()));
        self::assertSame(CleaningRequest::STATUS_AWAITING_VALIDATION, $this->statusOf($m));

        // Admin : contrôler (LOT 3), valider la fin, renvoyer, ou corriger les heures réelles (partie 2 e), rien d'autre.
        $this->as($this->admin);
        self::assertSame(['complete', 'controle', 'reject-completion', 'times'], $this->adminActions($m));
        self::assertSame(302, $this->post('/admin/requests/'.$m->getId().'/complete', 'complete'.$m->getId()));
        self::assertSame(CleaningRequest::STATUS_COMPLETED, $this->statusOf($m));
        self::assertSame([Notification::TYPE_MISSION_COMPLETED], $this->inbox($this->owner), 'Fin validée → propriétaire');
        self::assertSame([], $this->inbox($this->agent));
        self::assertSame(['times'], $this->adminActions($m), 'Mission terminée : seule la correction des heures réelles reste (partie 2 e)');
        $this->as($this->owner);
        self::assertStringContainsString('Terminée', $this->page('/owner/requests')->text());
    }

    /** 2. Fin refusée, renvoyée à l'agent, puis terminée à nouveau. */
    public function testRejectedCompletionThenCompletedAgain(): void
    {
        $m = $this->createMission($this->createProperty($this->fresh($this->owner), ['name' => 'Gîte Renvoi']), $this->fresh($this->agent), CleaningRequest::STATUS_AWAITING_VALIDATION, new \DateTime('today'));
        $this->as($this->admin);
        self::assertSame(302, $this->post('/admin/requests/'.$m->getId().'/reject-completion', 'reject_completion'.$m->getId(), ['reason' => 'Salle de bain à refaire']));
        self::assertSame(CleaningRequest::STATUS_VALIDATED, $this->statusOf($m));
        self::assertSame([Notification::TYPE_MISSION_REJECTED], $this->inbox($this->agent), 'Renvoyée → agent');
        self::assertSame([], $this->inbox($this->owner));

        $this->as($this->agent);
        self::assertTrue($this->agentHasCompleteButton($m), 'Le bouton Terminer revient');
        $this->post('/cleaner/'.$m->getId().'/complete', 'cleaner_complete'.$m->getId(), ['finish_reason' => 'no_network']);
        self::assertSame(CleaningRequest::STATUS_AWAITING_VALIDATION, $this->statusOf($m));
        self::assertSame([Notification::TYPE_MISSION_AWAITING_VALIDATION, Notification::TYPE_FINISH_WITH_REASON], $this->inbox($this->admin));

        $this->as($this->admin);
        $this->post('/admin/requests/'.$m->getId().'/complete', 'complete'.$m->getId());
        self::assertSame(CleaningRequest::STATUS_COMPLETED, $this->statusOf($m));
        self::assertSame([Notification::TYPE_MISSION_COMPLETED], $this->inbox($this->owner));
    }

    /** 3. Annulation par le propriétaire, avant puis après validation. */
    public function testOwnerCancellationBeforeAndAfterValidation(): void
    {
        $before = $this->ownerCreatesRequest('+5 days');
        $this->inbox($this->admin);
        $this->as($this->owner);
        self::assertSame(302, $this->post('/owner/requests/'.$before->getId().'/cancel', 'owner_cancel'.$before->getId()));
        self::assertSame(CleaningRequest::STATUS_CANCELLED, $this->statusOf($before));
        self::assertSame([Notification::TYPE_REQUEST_CANCELLED], $this->inbox($this->admin), 'Annulée par le propriétaire → admin');
        self::assertSame([], $this->inbox($this->owner));
        self::assertSame([], $this->ownerActions($before));

        $after = $this->createMission($this->createProperty($this->fresh($this->owner), ['name' => 'Gîte Validé']), $this->fresh($this->agent), CleaningRequest::STATUS_VALIDATED, new \DateTime('+2 days'));
        $this->as($this->owner);
        self::assertSame(['cancel'], $this->ownerActions($after));
        $this->post('/owner/requests/'.$after->getId().'/cancel', 'owner_cancel'.$after->getId());
        self::assertSame(CleaningRequest::STATUS_CANCELLED, $this->statusOf($after));
        self::assertSame([Notification::TYPE_MISSION_CANCELLED], $this->inbox($this->agent), '→ agent');
        self::assertSame([Notification::TYPE_REQUEST_CANCELLED], $this->inbox($this->admin), '→ admin');
        self::assertCount(1, $this->sms()->getSent(), 'SMS à l\'agent : mission validée et à venir');
        $this->as($this->agent);
        self::assertFalse($this->agentHasCompleteButton($after));
        self::assertSame(302, $this->post('/cleaner/'.$after->getId().'/complete', 'cleaner_complete'.$after->getId(), ['finish_reason' => 'no_network']));
        self::assertSame(CleaningRequest::STATUS_CANCELLED, $this->statusOf($after), 'Une mission annulée ne se termine pas');
    }

    /** 4. Annulation par l'admin. */
    public function testAdminCancellation(): void
    {
        $m = $this->createMission($this->createProperty($this->fresh($this->owner), ['name' => 'Gîte Admin']), $this->fresh($this->agent), CleaningRequest::STATUS_VALIDATED, new \DateTime('+3 days'));
        $this->as($this->admin);
        self::assertSame(['cancel', 'complete', 'validate'], $this->adminActions($m), 'Modifier (validate), Marquer terminée, Annuler');
        $this->post('/admin/requests/'.$m->getId().'/cancel', 'cancel'.$m->getId());
        self::assertSame(CleaningRequest::STATUS_CANCELLED, $this->statusOf($m));
        self::assertSame([Notification::TYPE_MISSION_CANCELLED], $this->inbox($this->agent));
        self::assertSame([Notification::TYPE_MISSION_CANCELLED], $this->inbox($this->owner));
        self::assertSame([], $this->inbox($this->admin));
        self::assertCount(1, $this->sms()->getSent());
        self::assertSame([], $this->adminActions($m));
        $this->client->request('GET', '/admin/requests/'.$m->getId().'/validate');
        $this->assertBackToAdminList('Une mission annulée ne se modifie plus');
    }

    /** 5. Changement de date, puis changement d'agent. */
    public function testDateChangeThenAgentChange(): void
    {
        $m = $this->createMission($this->createProperty($this->fresh($this->owner), ['name' => 'Gîte Déplacé']), $this->fresh($this->agent), CleaningRequest::STATUS_VALIDATED, new \DateTime('+3 days'));
        $this->adminValidates($m, $this->agent, ['scheduledDate' => (new \DateTime('+6 days'))->format('Y-m-d')]);
        self::assertSame([Notification::TYPE_MISSION_CHANGED], $this->inbox($this->agent));
        self::assertSame([Notification::TYPE_MISSION_CHANGED], $this->inbox($this->owner));
        self::assertSame(CleaningRequest::STATUS_VALIDATED, $this->statusOf($m));

        $this->adminValidates($m, $this->otherAgent);
        self::assertSame([Notification::TYPE_MISSION_CHANGED], $this->inbox($this->agent), 'Ancien agent : mission retirée');
        self::assertSame([Notification::TYPE_MISSION_ASSIGNED], $this->inbox($this->otherAgent), 'Nouvel agent');
        self::assertSame([Notification::TYPE_MISSION_CHANGED], $this->inbox($this->owner));
        self::assertCount(3, $this->sms()->getSent(), '1 SMS pour le déplacement, 2 pour le changement d\'agent');

        // L'ancien agent n'a plus accès.
        $this->as($this->agent);
        $this->client->request('GET', '/api/calendar/events/'.$m->getId().'/details');
        self::assertResponseStatusCodeSame(403);
        self::assertSame(403, $this->post('/cleaner/'.$m->getId().'/complete', 'cleaner_complete'.$m->getId(), ['finish_reason' => 'no_network']));
    }

    /** 6. Agent désactivé avec une mission à venir. */
    public function testDeactivatedAgentWithUpcomingMission(): void
    {
        $m = $this->createMission($this->createProperty($this->fresh($this->owner), ['name' => 'Gîte Désactivé']), $this->fresh($this->agent), CleaningRequest::STATUS_VALIDATED, new \DateTime('+3 days'));
        $this->as($this->admin);
        $this->post('/admin/users/'.$this->agent->getId().'/toggle', 'toggle'.$this->agent->getId());
        $m = $this->reload($m);
        self::assertNull($m->getAssignedCleaner(), 'Mission repassée sans agent');
        self::assertSame(CleaningRequest::STATUS_VALIDATED, $m->getStatus());
        self::assertSame([Notification::TYPE_USER_DEACTIVATED], $this->inbox($this->admin));
        self::assertSame([], $this->inbox($this->agent), 'Compte désactivé : aucun message');
        self::assertStringContainsString('1 mission validée à venir sans agent', $this->page('/admin')->filter('.dash-todo')->text());
        self::assertCount(1, $this->page('/admin/requests?unassigned=1')->filter('a[href="/admin/requests/'.$m->getId().'/validate"]'));

        // L'agent désactivé ne peut plus se connecter à son espace.
        $this->as($this->agent);
        $this->client->request('GET', '/cleaner');
        self::assertNotSame(200, $this->client->getResponse()->getStatusCode());
        // L'agent désactivé n'est plus proposé.
        $this->as($this->admin);
        $options = $this->page('/admin/requests/'.$m->getId().'/validate')->filter('select[name="cleaning_request[assignedCleaner]"] option');
        foreach ($options as $o) {
            self::assertNotSame((string) $this->agent->getId(), $o->getAttribute('value'));
        }
        // Réassignation : seul le nouvel agent est prévenu.
        $this->adminValidates($m, $this->otherAgent);
        self::assertSame([Notification::TYPE_MISSION_ASSIGNED], $this->inbox($this->otherAgent));
        self::assertSame([], $this->inbox($this->agent));
    }

    /** 7. Mission sans agent assigné. */
    public function testMissionWithoutAgent(): void
    {
        $m = $this->ownerCreatesRequest();
        $this->inbox($this->admin);
        $this->adminValidates($m, null);
        self::assertSame(CleaningRequest::STATUS_VALIDATED, $this->statusOf($m));
        self::assertSame([Notification::TYPE_MISSION_VALIDATED], $this->inbox($this->owner));
        self::assertCount(0, $this->sms()->getSent());
        self::assertStringContainsString('sans agent', $this->page('/admin')->filter('.dash-todo')->text());
        // Aucun agent ne peut la terminer ni la voir.
        $this->as($this->agent);
        self::assertSame(403, $this->post('/cleaner/'.$m->getId().'/complete', 'cleaner_complete'.$m->getId(), ['finish_reason' => 'no_network']));
        $this->client->request('GET', '/api/calendar/events/'.$m->getId().'/details');
        self::assertResponseStatusCodeSame(403);
        // Assignation ensuite : l'agent est prévenu.
        $this->adminValidates($m, $this->agent);
        self::assertSame([Notification::TYPE_MISSION_ASSIGNED], $this->inbox($this->agent));
    }

    /** 8. Mission oubliée, non terminée le jour prévu. */
    public function testForgottenMission(): void
    {
        $m = $this->createMission($this->createProperty($this->fresh($this->owner), ['name' => 'Gîte Oublié']), $this->fresh($this->agent), CleaningRequest::STATUS_VALIDATED, new \DateTime('-2 days'));
        $this->as($this->agent);
        $c = $this->page('/cleaner');
        self::assertStringContainsString('À terminer', $c->text());
        self::assertTrue($this->agentHasCompleteButton($m));
        $this->as($this->admin);
        self::assertStringContainsString('1 mission passée jamais terminée', $this->page('/admin')->filter('.dash-todo')->text());
        self::assertCount(1, $this->page('/admin/requests?overdue=1')->filter('a[href="/admin/requests/'.$m->getId().'/validate"]'));
        // L'agent la termine en retard.
        $this->as($this->agent);
        $this->post('/cleaner/'.$m->getId().'/complete', 'cleaner_complete'.$m->getId(), ['finish_reason' => 'no_network']);
        self::assertSame(CleaningRequest::STATUS_AWAITING_VALIDATION, $this->statusOf($m));
        self::assertSame([Notification::TYPE_MISSION_AWAITING_VALIDATION, Notification::TYPE_FINISH_WITH_REASON], $this->inbox($this->admin));
        self::assertStringNotContainsString('Gîte Oublié', $this->page('/cleaner')->filter('.mission-list')->text(''));
    }
}
