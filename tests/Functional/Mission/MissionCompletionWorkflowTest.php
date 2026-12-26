<?php

namespace App\Tests\Functional\Mission;

use App\Entity\CleaningRequest;
use App\Entity\Notification;
use App\Entity\User;
use App\Tests\Support\AppWebTestCase;

/**
 * Décision 11 : l'agent termine → « en attente de validation » (admin notifié) ;
 * l'admin valide → terminée (propriétaire notifié) ; l'admin refuse → retour à l'agent.
 */
final class MissionCompletionWorkflowTest extends AppWebTestCase
{
    private function notificationsFor(User $user, string $type): array
    {
        return $this->em->getRepository(Notification::class)->findBy(['recipient' => $user, 'type' => $type]);
    }

    public function testCleanerCompletionAwaitsAdminValidation(): void
    {
        $admin = $this->createUser('ROLE_ADMIN');
        $owner = $this->createUser('ROLE_OWNER');
        $agent = $this->createUser('ROLE_CLEANER');
        $mission = $this->createMission($this->createProperty($owner), $agent, CleaningRequest::STATUS_VALIDATED, new \DateTime('today'));

        $this->login($agent);
        $this->client->request('POST', '/cleaner/'.$mission->getId().'/complete', ['_token' => $this->csrf('cleaner_complete'.$mission->getId()), 'finish_reason' => 'no_network']);
        self::assertResponseRedirects('/cleaner');

        self::assertSame(CleaningRequest::STATUS_AWAITING_VALIDATION, $this->reload($mission)->getStatus());
        self::assertCount(1, $this->notificationsFor($admin, Notification::TYPE_MISSION_AWAITING_VALIDATION));
        self::assertCount(0, $this->notificationsFor($owner, Notification::TYPE_MISSION_COMPLETED), 'Le propriétaire n\'est prévenu qu\'après validation');

        $this->client->request('GET', '/cleaner');
        self::assertSelectorTextContains('body', 'Fin à valider');
    }

    public function testAdminValidationCompletesAndNotifiesOwner(): void
    {
        $owner = $this->createUser('ROLE_OWNER');
        $mission = $this->createMission($this->createProperty($owner), $this->createUser('ROLE_CLEANER'), CleaningRequest::STATUS_AWAITING_VALIDATION);

        $this->login($this->createUser('ROLE_ADMIN'));
        $this->client->request('POST', '/admin/requests/'.$mission->getId().'/complete', ['_token' => $this->csrf('complete'.$mission->getId())]);
        self::assertResponseRedirects();

        self::assertSame(CleaningRequest::STATUS_COMPLETED, $this->reload($mission)->getStatus());
        self::assertCount(1, $this->notificationsFor($owner, Notification::TYPE_MISSION_COMPLETED));
    }

    /** Session 3, point 14 : l'admin marque lui-même la mission terminée : l'agent est prévenu dans l'appli. */
    public function testAdminMarkingCompletedNotifiesAgentInApp(): void
    {
        $admin = $this->createUser('ROLE_ADMIN');
        $agent = $this->createUser('ROLE_CLEANER');
        $mission = $this->createMission($this->createProperty($this->createUser('ROLE_OWNER'), ['name' => 'Studio Fini']), $agent, CleaningRequest::STATUS_VALIDATED, new \DateTime('-1 day'));
        $this->login($admin);
        $this->client->request('POST', '/admin/requests/'.$mission->getId().'/complete', ['_token' => $this->csrf('complete'.$mission->getId())]);
        self::assertSame(CleaningRequest::STATUS_COMPLETED, $this->reload($mission)->getStatus());
        $notes = $this->notificationsFor($this->em->find(User::class, $agent->getId()), Notification::TYPE_MISSION_COMPLETED);
        self::assertCount(1, $notes);
        self::assertStringContainsString('Studio Fini', $notes[0]->getMessage());
        self::assertStringContainsString('marquée terminée par l\'administrateur', $notes[0]->getMessage());
    }

    public function testAdminRejectionSendsMissionBackToCleaner(): void
    {
        $agent = $this->createUser('ROLE_CLEANER');
        $mission = $this->createMission($this->createProperty($this->createUser('ROLE_OWNER')), $agent, CleaningRequest::STATUS_AWAITING_VALIDATION);

        $this->login($this->createUser('ROLE_ADMIN'));
        $this->client->request('POST', '/admin/requests/'.$mission->getId().'/reject-completion', [
            '_token' => $this->csrf('reject_completion'.$mission->getId()),
            'reason' => 'Salle de bain non faite',
        ]);
        self::assertResponseRedirects();

        self::assertSame(CleaningRequest::STATUS_VALIDATED, $this->reload($mission)->getStatus());
        $notifications = $this->notificationsFor($agent, Notification::TYPE_MISSION_REJECTED);
        self::assertCount(1, $notifications);
        self::assertStringContainsString('Salle de bain non faite', $notifications[0]->getMessage());
    }

    public function testRejectionRequiresAwaitingStatusAndCsrf(): void
    {
        $mission = $this->createMission($this->createProperty($this->createUser('ROLE_OWNER')), $this->createUser('ROLE_CLEANER'), CleaningRequest::STATUS_COMPLETED);
        $this->login($this->createUser('ROLE_ADMIN'));

        $this->client->request('POST', '/admin/requests/'.$mission->getId().'/reject-completion');
        self::assertResponseStatusCodeSame(403);

        $this->client->request('POST', '/admin/requests/'.$mission->getId().'/reject-completion', ['_token' => $this->csrf('reject_completion'.$mission->getId())]);
        self::assertSame(CleaningRequest::STATUS_COMPLETED, $this->reload($mission)->getStatus());
    }

    public function testAdminCannotCompleteCancelledMission(): void
    {
        $owner = $this->createUser('ROLE_OWNER');
        $mission = $this->createMission($this->createProperty($owner), null, CleaningRequest::STATUS_CANCELLED);
        $this->login($this->createUser('ROLE_ADMIN'));
        $this->client->request('POST', '/admin/requests/'.$mission->getId().'/complete', ['_token' => $this->csrf('complete'.$mission->getId())]);

        self::assertSame(CleaningRequest::STATUS_CANCELLED, $this->reload($mission)->getStatus());
        self::assertCount(0, $this->notificationsFor($owner, Notification::TYPE_MISSION_COMPLETED));
    }

    public function testAdminCannotCancelCompletedMission(): void
    {
        $mission = $this->createMission($this->createProperty($this->createUser('ROLE_OWNER')), null, CleaningRequest::STATUS_COMPLETED);
        $this->login($this->createUser('ROLE_ADMIN'));
        $this->client->request('POST', '/admin/requests/'.$mission->getId().'/cancel', ['_token' => $this->csrf('cancel'.$mission->getId())]);

        self::assertSame(CleaningRequest::STATUS_COMPLETED, $this->reload($mission)->getStatus());
    }

    public function testAdminListShowsAwaitingBadgeAndRejectButton(): void
    {
        $mission = $this->createMission($this->createProperty($this->createUser('ROLE_OWNER')), $this->createUser('ROLE_CLEANER'), CleaningRequest::STATUS_AWAITING_VALIDATION);
        $this->login($this->createUser('ROLE_ADMIN'));
        $crawler = $this->client->request('GET', '/admin/requests');
        self::assertSelectorTextContains('body', 'Fin à valider');
        self::assertCount(1, $crawler->filter('form[action$="/'.$mission->getId().'/reject-completion"]'));
    }
}
