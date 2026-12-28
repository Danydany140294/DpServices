<?php

namespace App\Tests\Functional\Acquisition;

use App\Entity\Lead;
use App\Entity\ModeleMessage;
use App\Entity\ProspectionSend;
use App\Tests\Support\AppWebTestCase;

/** Q6 a « Texte puis aperçu », avec les contrôles de la b quand un envoi est bloqué. */
final class EcrireMessageTest extends AppWebTestCase
{
    public function testModelesApercuEtVariablesRempliesAvantEnvoi(): void
    {
        $this->login($this->createUser('ROLE_ADMIN'));
        $lead = $this->createLead(['setters' => ['setContactName' => 'Camille Exemple', 'setCity' => 'Sète']]);
        $this->em->persist((new ModeleMessage())->setNom('Premier contact')->setObjet('Pour {entreprise}')->setCorps('Bonjour {prenom}'));
        $this->em->persist((new ModeleMessage())->setNom('Relance SMS')->setCanal(ModeleMessage::SMS)->setCorps('Bonjour {prenom}'));
        $this->em->flush();

        $crawler = $this->client->request('GET', '/acquisition/campaign/email/'.$lead->getId());
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.aq-onglet[aria-current="page"]', 'E-mail');
        self::assertSame(['Premier contact'], $crawler->filter('[data-modele]')->each(static fn ($b) => $b->text()), 'seulement les modèles e-mail');
        self::assertCount(4, $crawler->filter('[data-variable]'));
        self::assertSelectorExists('[data-blocage][hidden]');
        self::assertSelectorCount(1, '.aq .btn--principal');
        self::assertSame('Camille', json_decode((string) $crawler->filter('[data-ecrire]')->attr('data-valeurs'), true)['prenom']);

        // « Envoyer » part directement : les variables sont remplies par le serveur.
        $this->client->request('POST', '/acquisition/campaign/email/'.$lead->getId(), ['_token' => $this->csrf('campaign_email'.$lead->getId()), 'subject' => 'Pour {entreprise}', 'body' => 'Bonjour {prenom}', 'confirmed' => '1']);
        self::assertResponseRedirects('/acquisition/leads/'.$lead->getId());
        $envoi = $this->em->getRepository(ProspectionSend::class)->findOneBy(['lead' => $lead->getId()]);
        self::assertContains($envoi->getStatus(), [ProspectionSend::STATUS_SENT, ProspectionSend::STATUS_SIMULATED]);
        self::assertSame('Pour '.$lead->getCompanyName(), $envoi->getSubject());

        $crawler = $this->client->request('GET', '/acquisition/campaign/sms/'.$lead->getId());
        self::assertSame(['Relance SMS'], $crawler->filter('[data-modele]')->each(static fn ($b) => $b->text()));
        self::assertSelectorExists('textarea[name="message"]');
        self::assertSelectorNotExists('input[name="subject"]');
    }

    public function testVariableVideBloqueEtMontreLesControles(): void
    {
        $this->login($this->createUser('ROLE_ADMIN'));
        $lead = $this->createLead(['setters' => ['setContactName' => null]]);
        $this->client->request('POST', '/acquisition/campaign/email/'.$lead->getId(), ['_token' => $this->csrf('campaign_email'.$lead->getId()), 'subject' => 'Objet', 'body' => 'Bonjour {prenom}', 'confirmed' => '1']);
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[data-blocage][hidden]');
        self::assertSelectorTextContains('[data-blocage]', '{prenom}');
        self::assertSelectorTextContains('[data-controle-variables]', 'Variable {prenom} vide');
        self::assertSelectorTextContains('textarea[name="body"]', 'Bonjour {prenom}', 'le texte écrit est gardé');
        self::assertSame(ProspectionSend::STATUS_BLOCKED, $this->em->getRepository(ProspectionSend::class)->findOneBy(['lead' => $lead->getId()])->getStatus());
    }

    public function testParticulierBloqueBoutonDesactiveEtControlesCoches(): void
    {
        $this->login($this->createUser('ROLE_ADMIN'));
        $lead = $this->createLead(['type' => Lead::TYPE_INDIVIDUAL]);
        $crawler = $this->client->request('GET', '/acquisition/campaign/email/'.$lead->getId());
        self::assertSelectorTextContains('[data-blocage]', 'Envoi impossible');
        self::assertSelectorTextContains('.aq-controle--non', 'Particulier');
        self::assertGreaterThanOrEqual(3, $crawler->filter('.aq-controle:not(.aq-controle--non)')->count(), 'les contrôles réussis restent cochés');
        self::assertSelectorTextContains('.aq-controles', 'Plafond du jour : 0 e-mail sur');
        self::assertNotNull($crawler->filter('button[name="confirmed"]')->attr('disabled'));
    }
}
