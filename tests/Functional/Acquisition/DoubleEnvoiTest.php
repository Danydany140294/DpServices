<?php

namespace App\Tests\Functional\Acquisition;

use App\Entity\ProspectionSend;
use App\Service\Prospection\ProspectionSender;
use App\Tests\Support\AppWebTestCase;

/** SUITE B8 : un double clic n'envoie jamais deux fois ; les garde-fous restent en place. */
final class DoubleEnvoiTest extends AppWebTestCase
{
    public function testDoubleClicBloqueParFormulaireEtParService(): void
    {
        $this->login($this->createUser('ROLE_ADMIN'));
        $lead = $this->createLead();
        $donnees = ['_token' => $this->csrf('campaign_email'.$lead->getId()), 'subject' => 'Présentation', 'body' => 'Bonjour', 'confirmed' => '1'];
        $this->client->request('POST', '/acquisition/campaign/email/'.$lead->getId(), $donnees);
        if (404 === $this->client->getResponse()->getStatusCode()) {
            $url = static::getContainer()->get('router')->generate('app_lead_email', ['id' => $lead->getId()]);
            $this->client->request('POST', $url, $donnees);
        } else {
            $url = '/acquisition/campaign/email/'.$lead->getId();
        }
        $this->client->request('POST', $url, $donnees);
        self::assertEmailCount(0, 'le second clic n\'envoie rien');

        $partis = $this->em->getRepository(ProspectionSend::class)->findBy(['lead' => $lead->getId()]);
        $statuts = array_map(static fn (ProspectionSend $s) => $s->getStatus(), $partis);
        self::assertSame(1, count(array_filter($statuts, static fn ($s) => in_array($s, [ProspectionSend::STATUS_SENT, ProspectionSend::STATUS_SIMULATED], true))));
        $bloque = array_values(array_filter($partis, static fn (ProspectionSend $s) => ProspectionSend::STATUS_BLOCKED === $s->getStatus()));
        self::assertStringContainsString('vient déjà de partir', (string) $bloque[0]->getReason());

        // Un autre objet, ou un SMS, reste possible.
        $s = static::getContainer()->get(ProspectionSender::class);
        $l = $this->em->find(\App\Entity\Lead::class, $lead->getId());
        self::assertNotSame(ProspectionSend::STATUS_BLOCKED, $s->sendEmail($l, 'Autre objet', 'Bonjour')->getStatus());
    }
}
