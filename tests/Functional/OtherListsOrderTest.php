<?php

namespace App\Tests\Functional;

use App\Entity\CleaningRequest;
use App\Tests\Support\AppWebTestCase;

/** Session 3, point 12 : autres listes. Logements et prestations par ordre alphabétique ; missions terminées de l'agent, la plus récente d'abord. */
final class OtherListsOrderTest extends AppWebTestCase
{
    public function testPropertiesAndServicesAreAlphabetical(): void
    {
        $owner = $this->createUser('ROLE_OWNER');
        foreach (['Zèbre Logement', 'Alpha Logement', 'Mas Logement'] as $name) {
            $this->createProperty($owner, ['name' => $name]);
        }
        foreach (['Zzz Prestation', 'Aaa Prestation'] as $name) {
            $this->createService($name);
        }
        $this->login($this->createUser('ROLE_ADMIN'));

        $text = $this->client->request('GET', '/admin/properties')->filter('.fiches')->text();
        self::assertLessThan(strpos($text, 'Mas Logement'), strpos($text, 'Alpha Logement'));
        self::assertLessThan(strpos($text, 'Zèbre Logement'), strpos($text, 'Mas Logement'));

        $text = $this->client->request('GET', '/admin/services')->filter('.fiches')->text();
        self::assertLessThan(strpos($text, 'Zzz Prestation'), strpos($text, 'Aaa Prestation'));
    }

    public function testAgentCompletedMissionsMostRecentFirst(): void
    {
        $agent = $this->createUser('ROLE_CLEANER');
        $p = $this->createProperty($this->createUser('ROLE_OWNER'));
        $old = $this->createMission($p, $agent, CleaningRequest::STATUS_COMPLETED, new \DateTime('-10 days'));
        $morning = $this->createMission($p, $agent, CleaningRequest::STATUS_COMPLETED, new \DateTime('-1 day'));
        $morning->setScheduledTime(new \DateTime('08:00'));
        $evening = $this->createMission($p, $agent, CleaningRequest::STATUS_COMPLETED, new \DateTime('-1 day'));
        $evening->setScheduledTime(new \DateTime('18:00'));
        $this->em->flush();
        $this->login($agent);

        $ids = $this->client->request('GET', '/cleaner/history')->filter('[data-mission-id]')->each(fn ($n) => (int) $n->attr('data-mission-id'));
        self::assertSame([$evening->getId(), $morning->getId(), $old->getId()], $ids);
    }
}
