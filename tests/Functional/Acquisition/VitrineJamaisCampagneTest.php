<?php

namespace App\Tests\Functional\Acquisition;

use App\Entity\Lead;
use App\Entity\ProspectionSend;
use App\Service\Prospection\ProspectionSender;
use App\Tests\Support\AppWebTestCase;

/** SUITE B5 : une demande de la vitrine reçoit une réponse un par un, jamais une campagne. */
final class VitrineJamaisCampagneTest extends AppWebTestCase
{
    public function testReponseUnParUnPermiseCampagneJamais(): void
    {
        $s = static::getContainer()->get(ProspectionSender::class);
        $particulier = $this->createLead(['type' => Lead::TYPE_INDIVIDUAL, 'setters' => ['setSource' => 'vitrine']]);
        $pro = $this->createLead(['type' => Lead::TYPE_PROFESSIONAL, 'setters' => ['setSource' => 'vitrine']]);
        $horsZone = $this->createLead(['type' => Lead::TYPE_INDIVIDUAL, 'status' => Lead::STATUS_HORS_ZONE, 'setters' => ['setSource' => 'vitrine-hors-zone']]);
        $prospect = $this->createLead(['type' => Lead::TYPE_INDIVIDUAL]);

        self::assertNull($s->blockReason($particulier, ProspectionSend::CHANNEL_EMAIL, 'Votre devis', 'Bonjour'), 'réponse à un particulier de la vitrine');
        foreach (['group', 'auto', 'relance'] as $origine) {
            self::assertStringContainsString('jamais dans une campagne', (string) $s->blockReason($pro, ProspectionSend::CHANNEL_EMAIL, 'Objet', 'Texte', $origine), $origine);
        }
        self::assertStringContainsString('hors zone', (string) $s->blockReason($horsZone, ProspectionSend::CHANNEL_EMAIL, 'Objet', 'Texte'));
        self::assertStringContainsString('Particulier', (string) $s->blockReason($prospect, ProspectionSend::CHANNEL_EMAIL, 'Objet', 'Texte'), 'un particulier trouvé en prospection reste bloqué');

        // Envoi (transport inoffensif en test) : la réponse passe ; le groupé est bloqué.
        self::assertContains($s->sendEmail($particulier, 'Votre devis', 'Bonjour')->getStatus(), [ProspectionSend::STATUS_SENT, ProspectionSend::STATUS_SIMULATED], 'faux transport en test : rien ne part');
        $groupe = $s->sendEmail($pro, 'Offre', 'Texte', 'group');
        self::assertSame(ProspectionSend::STATUS_BLOCKED, $groupe->getStatus());

        // La liste de l'e-mail groupé ne propose pas les demandes de la vitrine.
        $this->login($this->createUser('ROLE_ADMIN'));
        $crawler = $this->client->request('GET', '/acquisition/leads/campaign/group-email');
        if (404 === $this->client->getResponse()->getStatusCode()) {
            $crawler = $this->client->request('GET', static::getContainer()->get('router')->generate('app_lead_group_email'));
        }
        self::assertResponseIsSuccessful();
        $ids = $crawler->filter('input[name="lead_ids[]"]')->each(static fn ($n) => (int) $n->attr('value'));
        self::assertNotContains($pro->getId(), $ids);
        self::assertNotContains($particulier->getId(), $ids);
    }
}
