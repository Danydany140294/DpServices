<?php

namespace App\Tests\Functional\Acquisition;

use App\Entity\ProspectionSend;
use App\Service\Acquisition\ModelesMessages;
use App\Service\Prospection\ProspectionSender;
use App\Tests\Support\AppWebTestCase;

/** SUITE B7 : modèles avec variables, aperçu réel, caractères ; envoi refusé si une variable est vide. */
final class ModelesMessagesTest extends AppWebTestCase
{
    public function testComptesEtAlertes(): void
    {
        self::assertSame(1, ModelesMessages::nombreSms(str_repeat('a', 160)));
        self::assertSame(2, ModelesMessages::nombreSms(str_repeat('a', 161)));
        self::assertSame(2, ModelesMessages::nombreSms(str_repeat('a', 70).'’'), 'apostrophe typographique : SMS en Unicode, 70 caractères au plus');
        self::assertSame([], ModelesMessages::alertes('Bonjour, pouvons-nous en parler ?'));
        self::assertCount(3, ModelesMessages::alertes('Ménage garanti, 500 clients et 4,9 étoiles sur les avis.'));
    }

    public function testCreationApercuEtRefusDEnvoi(): void
    {
        $this->login($this->createUser('ROLE_ADMIN'));
        $avec = $this->createLead(['company' => 'Gîtes Fictifs', 'city' => 'Nîmes', 'setters' => ['setContactName' => 'Camille Fictif']]);
        $sans = $this->createLead(['setters' => ['setContactName' => null]]);

        $this->client->request('GET', '/acquisition/modeles', [], [], ['HTTP_ACCEPT' => 'application/json']);
        $liste = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertArrayHasKey('prenom', $liste['variables']);

        $envoyer = fn (array $d) => $this->client->request('POST', '/acquisition/modeles', [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X-CSRF-Token' => $liste['csrf']], json_encode($d));
        $envoyer(['nom' => 'Premier contact', 'canal' => 'email', 'objet' => 'Pour {entreprise}', 'corps' => 'Bonjour {age},']);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Variable inconnue : {age}', (string) $this->client->getResponse()->getContent());

        $envoyer(['nom' => 'Premier contact', 'canal' => 'email', 'objet' => 'Pour {entreprise}', 'corps' => 'Bonjour {prenom}, nous intervenons à {ville}.']);
        self::assertResponseIsSuccessful();
        $id = json_decode((string) $this->client->getResponse()->getContent(), true)['id'];

        $this->client->request('GET', '/acquisition/modeles/'.$id.'/apercu/'.$avec->getId());
        $a = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertSame('Pour Gîtes Fictifs', $a['objet']);
        self::assertSame('Bonjour Camille, nous intervenons à Nîmes.', $a['corps']);
        self::assertSame(mb_strlen($a['corps']), $a['caracteres']);
        self::assertTrue($a['envoi_possible']);

        $this->client->request('GET', '/acquisition/modeles/'.$id.'/apercu/'.$sans->getId());
        $b = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertSame(['{prenom}'], $b['manquantes']);
        self::assertFalse($b['envoi_possible']);

        // L'envoi lui-même refuse un texte où une variable est restée.
        $em = static::getContainer()->get('doctrine')->getManager();
        $refus = static::getContainer()->get(ProspectionSender::class)->sendEmail($em->find(\App\Entity\Lead::class, $sans->getId()), 'Objet', $b['corps']);
        self::assertSame(ProspectionSend::STATUS_BLOCKED, $refus->getStatus());
        self::assertStringContainsString('Variable non remplie : {prenom}', (string) $refus->getReason());

        $this->client->request('POST', '/acquisition/modeles/'.$id.'/supprimer', [], [], ['HTTP_X-CSRF-Token' => $liste['csrf']]);
        self::assertResponseIsSuccessful();
    }
}
