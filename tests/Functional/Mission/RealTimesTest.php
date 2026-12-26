<?php

namespace App\Tests\Functional\Mission;

use App\Entity\ActivityLog;
use App\Entity\CleaningRequest;
use App\Tests\Support\AppWebTestCase;

/** Partie 2 e : heures réelles enregistrées par le serveur, corrigées par l'admin avec trace. */
final class RealTimesTest extends AppWebTestCase
{
    private function today(): \DateTime
    {
        return new \DateTime('today');
    }

    public function testAgentStartAndFinishUseServerTimeAndFitFinalValidation(): void
    {
        $agent = $this->createUser('ROLE_CLEANER');
        $admin = $this->createUser('ROLE_ADMIN');
        $m = $this->createMission($this->createProperty($this->createUser('ROLE_OWNER')), $agent, CleaningRequest::STATUS_VALIDATED, $this->today());

        $this->login($agent);
        $crawler = $this->client->request('GET', '/cleaner');
        self::assertSelectorExists('form[action="/cleaner/'.$m->getId().'/start"]');
        $before = new \DateTimeImmutable('-1 minute');
        // Une heure envoyée par le téléphone serait ignorée : seul le jeton est lu.
        $this->client->request('POST', '/cleaner/'.$m->getId().'/start', ['_token' => $this->csrf('cleaner_start'.$m->getId()), 'started_at' => '2000-01-01T00:00']);
        // LOT 3 : après « Commencer », l'agent arrive sur la checklist de la mission.
        self::assertResponseRedirects('/cleaner/mission/'.$m->getId().'/checklist');
        $m = $this->reload($m);
        self::assertNotNull($m->getStartedAt());
        self::assertGreaterThanOrEqual($before, $m->getStartedAt());
        self::assertNotNull($m->getOpenedAt(), 'commencer = consulter');

        // Deuxième « Commencer » refusé, l'heure ne bouge pas.
        $first = $m->getStartedAt();
        $this->client->request('POST', '/cleaner/'.$m->getId().'/start', ['_token' => $this->csrf('cleaner_start'.$m->getId())]);
        self::assertEquals($first, $this->reload($m)->getStartedAt());

        $this->client->request('POST', '/cleaner/'.$m->getId().'/complete', ['_token' => $this->csrf('cleaner_complete'.$m->getId()), 'finish_reason' => 'no_network']);
        $m = $this->reload($m);
        self::assertSame(CleaningRequest::STATUS_AWAITING_VALIDATION, $m->getStatus());
        self::assertNotNull($m->getFinishedAt());

        // Renvoi à l'agent : la fin est effacée, le début reste.
        $this->login($admin);
        $this->client->request('POST', '/admin/requests/'.$m->getId().'/reject-completion', ['_token' => $this->csrf('reject_completion'.$m->getId()), 'reason' => 'oubli']);
        $m = $this->reload($m);
        self::assertSame(CleaningRequest::STATUS_VALIDATED, $m->getStatus());
        self::assertNull($m->getFinishedAt());
        self::assertEquals($first, $m->getStartedAt());

        // L'agent termine de nouveau, l'admin valide : heures conservées.
        $this->login($agent);
        $this->client->request('POST', '/cleaner/'.$m->getId().'/complete', ['_token' => $this->csrf('cleaner_complete'.$m->getId()), 'finish_reason' => 'no_network']);
        $this->login($admin);
        $this->client->request('POST', '/admin/requests/'.$m->getId().'/complete', ['_token' => $this->csrf('complete'.$m->getId())]);
        $m = $this->reload($m);
        self::assertSame(CleaningRequest::STATUS_COMPLETED, $m->getStatus());
        self::assertNotNull($m->getStartedAt());
        self::assertNotNull($m->getFinishedAt());
    }

    public function testCannotStartFutureMissionOrSomeoneElses(): void
    {
        $agent = $this->createUser('ROLE_CLEANER');
        $other = $this->createUser('ROLE_CLEANER');
        $future = $this->createMission($this->createProperty($this->createUser('ROLE_OWNER')), $agent, CleaningRequest::STATUS_VALIDATED, new \DateTime('+2 days'));
        $today = $this->createMission($this->createProperty($this->createUser('ROLE_OWNER')), $agent, CleaningRequest::STATUS_VALIDATED, $this->today());

        $this->login($agent);
        $this->client->request('POST', '/cleaner/'.$future->getId().'/start', ['_token' => $this->csrf('cleaner_start'.$future->getId())]);
        self::assertNull($this->reload($future)->getStartedAt(), 'pas avant le jour prévu');

        $this->login($other);
        $this->client->request('POST', '/cleaner/'.$today->getId().'/start', ['_token' => $this->csrf('cleaner_start'.$today->getId())]);
        self::assertResponseStatusCodeSame(403);

        $this->login($agent);
        $this->client->request('POST', '/cleaner/'.$today->getId().'/start', ['_token' => 'faux']);
        self::assertNull($this->reload($today)->getStartedAt(), 'jeton CSRF exigé');
    }

    public function testAdminCorrectsTimesWithMandatoryReasonAndTrace(): void
    {
        $admin = $this->createUser('ROLE_ADMIN');
        $agent = $this->createUser('ROLE_CLEANER');
        $m = $this->createMission($this->createProperty($this->createUser('ROLE_OWNER'), ['name' => 'Villa Trace']), $agent, CleaningRequest::STATUS_AWAITING_VALIDATION, new \DateTime('-1 day'));
        $m->setFinishedAt(new \DateTimeImmutable('-1 day 12:30'));
        $this->em->flush();
        $day = (new \DateTime('-1 day'))->format('Y-m-d');

        $this->login($admin);
        $this->client->request('GET', '/admin/requests/'.$m->getId().'/times');
        self::assertResponseIsSuccessful();
        $token = $this->csrf('request_times'.$m->getId());

        // Sans motif : refusé.
        $this->client->request('POST', '/admin/requests/'.$m->getId().'/times', ['_token' => $token, 'started_at' => $day.'T10:00', 'finished_at' => $day.'T12:30', 'reason' => '']);
        self::assertResponseStatusCodeSame(422);
        self::assertNull($this->reload($m)->getStartedAt());

        // Fin avant début : refusé.
        $this->client->request('POST', '/admin/requests/'.$m->getId().'/times', ['_token' => $token, 'started_at' => $day.'T13:00', 'finished_at' => $day.'T12:30', 'reason' => 'x']);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.alert--danger', 'La fin doit être après le début');

        // Mission à valider sans fin : refusé.
        $this->client->request('POST', '/admin/requests/'.$m->getId().'/times', ['_token' => $token, 'started_at' => $day.'T10:00', 'finished_at' => '', 'reason' => 'x']);
        self::assertResponseStatusCodeSame(422);

        $this->client->request('POST', '/admin/requests/'.$m->getId().'/times', ['_token' => $token, 'started_at' => $day.'T10:00', 'finished_at' => $day.'T12:15', 'reason' => 'oubli du bouton Commencer']);
        self::assertResponseRedirects('/admin/requests');
        $m = $this->reload($m);
        self::assertSame('10:00', $m->getStartedAt()?->format('H:i'));
        self::assertSame('12:15', $m->getFinishedAt()?->format('H:i'));
        self::assertSame(135, $m->getRealMinutes());

        $log = $this->em->getRepository(ActivityLog::class)->findOneBy(['action' => 'Heures réelles corrigées']);
        self::assertNotNull($log);
        self::assertStringContainsString('avant : début aucune, fin '.(new \DateTime('-1 day'))->format('d/m/Y').' 12:30', (string) $log->getDescription());
        self::assertStringContainsString('après : début '.(new \DateTime('-1 day'))->format('d/m/Y').' 10:00', (string) $log->getDescription());
        self::assertStringContainsString('motif : oubli du bouton Commencer', (string) $log->getDescription());
        self::assertSame($admin->getId(), $log->getAuthor()?->getId());

        // Sans jeton : 403.
        $this->client->request('POST', '/admin/requests/'.$m->getId().'/times', ['started_at' => $day.'T09:00', 'finished_at' => $day.'T12:15', 'reason' => 'x']);
        self::assertResponseStatusCodeSame(403);
    }

    public function testOnlyAdminCanCorrectAndNotOnPendingOrCancelled(): void
    {
        $admin = $this->createUser('ROLE_ADMIN');
        $agent = $this->createUser('ROLE_CLEANER');
        $m = $this->createMission($this->createProperty($this->createUser('ROLE_OWNER')), $agent, CleaningRequest::STATUS_COMPLETED, new \DateTime('-1 day'));
        $x = $this->createMission($this->createProperty($this->createUser('ROLE_OWNER')), $agent, CleaningRequest::STATUS_CANCELLED, new \DateTime('-1 day'));

        $this->login($agent);
        $this->client->request('GET', '/admin/requests/'.$m->getId().'/times');
        self::assertResponseStatusCodeSame(403);

        $this->login($admin);
        $this->client->request('GET', '/admin/requests/'.$x->getId().'/times');
        self::assertResponseRedirects('/admin/requests');
    }
}
