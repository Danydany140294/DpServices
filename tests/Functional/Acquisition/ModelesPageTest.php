<?php

namespace App\Tests\Functional\Acquisition;

use App\Entity\ModeleMessage;
use App\Tests\Support\AppWebTestCase;

/** Page « Modèles de messages » : liste (vide, un, beaucoup, noms longs), créer, modifier, supprimer confirmé, admin seul. */
final class ModelesPageTest extends AppWebTestCase
{
    private function modele(string $nom, string $canal = ModeleMessage::EMAIL, string $corps = 'Bonjour {prenom}'): ModeleMessage
    {
        $m = (new ModeleMessage())->setNom($nom)->setCanal($canal)->setObjet(ModeleMessage::EMAIL === $canal ? 'Pour {entreprise}' : null)->setCorps($corps);
        $this->em->persist($m);
        $this->em->flush();

        return $m;
    }

    public function testListeVideUnSeulEtBeaucoup(): void
    {
        $this->login($this->createUser('ROLE_ADMIN'));
        $this->client->request('GET', '/acquisition/modeles');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-modeles-vide]');
        self::assertSelectorCount(1, '.aq .btn--principal');

        $long = str_repeat('Modèle au nom très long pour la relance ', 2);
        $this->modele(trim($long));
        $this->client->request('GET', '/acquisition/modeles');
        self::assertSelectorCount(1, '[data-modele-ligne]');
        self::assertSelectorTextContains('[data-modele-ligne] .aq-nom', 'Modèle au nom très long');

        for ($i = 1; $i <= 12; ++$i) {
            $this->modele('SMS '.$i, ModeleMessage::SMS, 'Bonjour {prenom}, ici {mon_entreprise}.');
        }
        $crawler = $this->client->request('GET', '/acquisition/modeles');
        self::assertSelectorCount(13, '[data-modele-ligne]');
        self::assertStringContainsString('SMS · 12', $crawler->filter('#mod-sms')->text());
        self::assertSelectorCount(13, 'form[data-confirm][data-confirm-danger]');
    }

    public function testCreerAvecApercuPuisModifierEtSupprimer(): void
    {
        $this->login($this->createUser('ROLE_ADMIN'));
        $this->createLead(['company' => 'Gîtes Fictifs', 'city' => 'Nîmes', 'setters' => ['setContactName' => 'Camille Fictif']]);
        $crawler = $this->client->request('GET', '/acquisition/modeles/nouveau?canal=sms');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('input[name="canal"][value="sms"][checked]');
        self::assertSelectorExists('[data-variable="{prenom}"]');
        self::assertSelectorExists('[data-compteur-sms]');
        self::assertStringContainsString('Gîtes Fictifs', $crawler->filter('[data-prospect]')->text());

        // Variable inconnue : refusée, rien n'est enregistré.
        $form = $crawler->filter('#modele')->form(['nom' => 'Relance', 'canal' => 'sms', 'corps' => 'Bonjour {age}']);
        $this->client->submit($form);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('[data-modele-erreurs]', 'Variable inconnue : {age}');
        self::assertSame(0, $this->em->getRepository(ModeleMessage::class)->count([]));

        $crawler = $this->client->request('GET', '/acquisition/modeles/nouveau');
        $this->client->submit($crawler->filter('#modele')->form(['nom' => 'Premier contact', 'canal' => 'email', 'objet' => 'Pour {entreprise}', 'corps' => 'Bonjour {prenom}, à {ville}.']));
        self::assertResponseRedirects('/acquisition/modeles');
        $m = $this->em->getRepository(ModeleMessage::class)->findOneBy(['nom' => 'Premier contact']);
        self::assertInstanceOf(ModeleMessage::class, $m);

        // Aperçu réel sur le prospect : variables remplies.
        $this->client->request('GET', '/acquisition/modeles/'.$m->getId().'/modifier');
        self::assertSelectorTextContains('[data-apercu-corps]', 'Bonjour Camille, à Nîmes.');
        self::assertSelectorTextContains('[data-apercu-objet]', 'Pour Gîtes Fictifs');
        $crawler = $this->client->getCrawler();
        $this->client->submit($crawler->filter('#modele')->form(['nom' => 'Premier contact (court)', 'corps' => 'Bonjour {prenom}.']));
        self::assertResponseRedirects('/acquisition/modeles');
        $this->em->clear();
        self::assertSame('Premier contact (court)', $this->em->find(ModeleMessage::class, $m->getId())?->getNom());

        $crawler = $this->client->request('GET', '/acquisition/modeles');
        $this->client->submit($crawler->filter('[data-modele-ligne] form')->form());
        self::assertResponseRedirects('/acquisition/modeles');
        $this->client->followRedirect();
        self::assertStringContainsString('supprimé', (string) $this->client->getResponse()->getContent());
        self::assertSame(0, $this->em->getRepository(ModeleMessage::class)->count([]));
    }

    public function testJsonGardePourLesAppelsEnArrierePlan(): void
    {
        $this->login($this->createUser('ROLE_ADMIN'));
        $this->client->request('GET', '/acquisition/modeles', [], [], ['HTTP_ACCEPT' => 'application/json']);
        self::assertArrayHasKey('variables', json_decode((string) $this->client->getResponse()->getContent(), true));
    }

    public function testReserveALAdministrateur(): void
    {
        $this->login($this->createUser('ROLE_OWNER'));
        foreach (['/acquisition/modeles', '/acquisition/modeles/nouveau'] as $url) {
            $this->client->request('GET', $url);
            self::assertResponseStatusCodeSame(403);
        }
    }
}
