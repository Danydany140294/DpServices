<?php

namespace App\Tests\Functional\Mission;

use App\Entity\CleaningRequest;
use App\Entity\Notification;
use App\Tests\Support\AppWebTestCase;

/** Point C.d : l'ancienne file « modification à confirmer » ne peut plus rouvrir une mission close. */
final class LegacyModificationGuardTest extends AppWebTestCase
{
    public function testClosedMissionIsNotReopenedByForgedAcceptOrReject(): void
    {
        $owner = $this->createUser('ROLE_OWNER');
        $this->login($this->createUser('ROLE_ADMIN'));
        foreach ([CleaningRequest::STATUS_COMPLETED, CleaningRequest::STATUS_CANCELLED, CleaningRequest::STATUS_AWAITING_VALIDATION] as $status) {
            $m = $this->createMission($this->createProperty($this->em->find(\App\Entity\User::class, $owner->getId())), null, $status);
            $this->client->request('POST', '/admin/requests/'.$m->getId().'/accept-modification', ['_token' => $this->csrf('accept'.$m->getId())]);
            $this->client->request('POST', '/admin/requests/'.$m->getId().'/reject-modification', ['_token' => $this->csrf('reject'.$m->getId())]);
            self::assertSame($status, $this->reload($m)->getStatus(), $status.' : inchangé');
        }
    }

    public function testAcceptedModificationNotifiesAgentWithOldAndNewDate(): void
    {
        $agent = $this->createUser('ROLE_CLEANER');
        $m = $this->createMission($this->createProperty($this->createUser('ROLE_OWNER')), $agent, CleaningRequest::STATUS_VALIDATED, new \DateTime('+3 days'));
        $m->setNeedsConfirmation(true);
        $m->setPendingScheduledDate(new \DateTime('+5 days'));
        $this->em->flush();
        $this->login($this->createUser('ROLE_ADMIN'));
        $this->client->request('POST', '/admin/requests/'.$m->getId().'/accept-modification', ['_token' => $this->csrf('accept'.$m->getId())]);
        $m = $this->reload($m);
        self::assertSame((new \DateTime('+5 days'))->format('Y-m-d'), $m->getScheduledDate()->format('Y-m-d'));
        self::assertSame(CleaningRequest::STATUS_VALIDATED, $m->getStatus());
        self::assertCount(1, $this->em->getRepository(Notification::class)->findBy(['recipient' => $agent, 'type' => Notification::TYPE_MISSION_CHANGED]));
    }
}
