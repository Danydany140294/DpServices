<?php

namespace App\Tests\Functional\Acquisition;

use App\Entity\Devis;
use App\Entity\Lead;
use App\Entity\LeadActivity;
use App\Entity\ProspectionSend;
use App\Service\Acquisition\Doublons;
use App\Tests\Support\AppWebTestCase;

/** SUITE B4 : doublons par e-mail, téléphone, site et nom proche ; fusion avec aperçu, sans rien perdre. */
final class DoublonsFusionTest extends AppWebTestCase
{
    public function testCles(): void
    {
        self::assertSame('soleil conciergerie', Doublons::cleNom('SARL  Soleil & Conciergerie'));
        self::assertSame(Doublons::telephone('+33 6 39 98 00 01'), Doublons::telephone('06.39.98.00.01'));
        self::assertSame('exemple.test', Doublons::site('https://www.Exemple.test/contact'));
        self::assertSame('exemple.test', Doublons::site('exemple.test'));
        self::assertTrue(Doublons::nomProche('conciergerie du port', 'conciergerie du pont'));
        self::assertFalse(Doublons::nomProche('abc', 'abd'), 'nom trop court : jamais « proche »');
    }

    public function testDetectionParCritere(): void
    {
        $base = $this->createLead(['company' => 'Clés du Midi Fictif', 'email' => 'Contact@Cles-Fictif.test', 'phone' => '0639981234',
            'setters' => ['setWebsite' => 'https://www.cles-fictif.test']]);
        $d = static::getContainer()->get(Doublons::class);
        $mien = static fn (array $r) => array_values(array_filter($r, static fn ($x) => $x['id'] === $base->getId()));
        self::assertSame(['même e-mail'], $mien($d->chercher(['nom' => 'Autre', 'email' => 'contact@cles-fictif.test ']))[0]['raisons']);
        $d->oublier();
        self::assertSame(['même téléphone'], $mien($d->chercher(['nom' => 'Autre', 'telephone' => '+33 6 39 98 12 34']))[0]['raisons']);
        self::assertSame(['même site web'], $mien($d->chercher(['nom' => 'Autre', 'site' => 'cles-fictif.test/']))[0]['raisons']);
        self::assertSame(['même nom'], $mien($d->chercher(['nom' => 'SARL Clés du midi fictif']))[0]['raisons']);
        $proche = $mien($d->chercher(['nom' => 'Clés du Midy Fictif']))[0];
        self::assertSame([Doublons::POSSIBLE, ['nom proche']], [$proche['niveau'], $proche['raisons']]);
        self::assertSame([], $mien($d->chercher(['nom' => 'Rien à voir'])));
    }

    public function testCreationDemandeConfirmation(): void
    {
        $this->login($this->createUser('ROLE_ADMIN'));
        $this->createLead(['company' => 'Gîtes Fictifs du Lez', 'email' => 'gites@lez-fictif.test']);
        $crawler = $this->client->request('GET', '/acquisition/leads/new');
        $form = $crawler->filter('button.btn-submit')->form();
        $form['lead[companyName]'] = 'Autre nom';
        $form['lead[city]'] = 'Montpellier';
        $form['lead[email]'] = 'GITES@lez-fictif.test';
        $crawler = $this->client->submit($form);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('[data-doublons]', 'Gîtes Fictifs du Lez');
        self::assertSame(0, $this->compte('Autre nom'));

        $form = $crawler->filter('button.btn-submit')->form();
        $form['doublon_confirme']->tick();
        $this->client->submit($form);
        self::assertResponseRedirects();
        self::assertSame(1, $this->compte('Autre nom'));
    }

    public function testFusionAvecApercuSansRienPerdre(): void
    {
        $this->login($this->createUser('ROLE_ADMIN'));
        $garder = $this->createLead(['company' => 'Fiche Gardée', 'email' => 'a@fictif.test', 'status' => 'CONTACTED', 'setters' => ['setContactName' => null, 'setNotes' => 'Note A']]);
        $autre = $this->createLead(['company' => 'Fiche En Double', 'email' => 'b@fictif.test', 'status' => 'CLIENT', 'setters' => ['setContactName' => 'Camille Fictif', 'setNotes' => 'Note B', 'setDoNotContact' => true, 'setSource' => 'vitrine']]);
        $act = (new LeadActivity())->setLead($autre)->setType('CALL');
        $this->em->persist($act);
        $devis = $this->createDevis($autre);
        $envoi = new ProspectionSend($autre, 'email', 'manual');
        $this->em->persist($envoi);
        $this->em->flush();

        $this->client->request('GET', '/acquisition/leads/'.$garder->getId().'/fusion/'.$autre->getId());
        self::assertResponseIsSuccessful();
        $apercu = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertSame([1, 1, 1], [$apercu['echanges'], $apercu['devis'], $apercu['envois']]);
        self::assertSame('Contact', $apercu['repris'][0]['champ']);
        self::assertContains('E-mail', array_column($apercu['dans_les_notes'], 'champ'));
        self::assertNotNull($this->em->find(Lead::class, $autre->getId()), 'l\'aperçu n\'enregistre rien');

        $this->client->request('POST', '/acquisition/leads/'.$garder->getId().'/fusion/'.$autre->getId());
        self::assertResponseStatusCodeSame(403, 'sans jeton : refusé');
        $this->client->request('POST', '/acquisition/leads/'.$garder->getId().'/fusion/'.$autre->getId(), ['_token' => $apercu['csrf']]);
        self::assertResponseRedirects('/acquisition/leads/'.$garder->getId());

        $this->em->clear();
        $g = $this->em->find(Lead::class, $garder->getId());
        self::assertNull($this->em->find(Lead::class, $autre->getId()));
        self::assertSame('Camille Fictif', $g->getContactName());
        self::assertSame('a@fictif.test', $g->getEmail());
        self::assertStringContainsString('b@fictif.test', $g->getNotes());
        self::assertStringContainsString('Note A', $g->getNotes());
        self::assertStringContainsString('Note B', $g->getNotes());
        self::assertSame('CLIENT', $g->getStatus());
        self::assertTrue($g->isDoNotContact(), 'opposition gardée');
        self::assertSame('vitrine', $g->getSource());
        self::assertSame($g->getId(), $this->em->find(LeadActivity::class, $act->getId())->getLead()->getId());
        self::assertSame($g->getId(), $this->em->find(Devis::class, $devis->getId())->getLead()->getId());
        self::assertSame($g->getId(), $this->em->find(ProspectionSend::class, $envoi->getId())->getLead()->getId());
    }

    private function compte(string $nom): int
    {
        return (int) $this->em->createQuery('SELECT COUNT(l.id) FROM '.Lead::class.' l WHERE l.companyName = :n')->setParameter('n', $nom)->getSingleScalarResult();
    }
}
