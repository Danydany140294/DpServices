<?php

namespace App\Tests\Functional\Acquisition;

use App\Entity\Lead;
use App\Entity\Property;
use App\Entity\User;
use App\Tests\Support\AppWebTestCase;

/** SUITE B6 : devis accepté → propriétaire et logement pré-remplis, sans doublon, sans aucun accès envoyé. */
final class ConversionClientTest extends AppWebTestCase
{
    public function testApercuPuisConversionSansDoublonNiEnvoi(): void
    {
        $this->login($this->createUser('ROLE_ADMIN'));
        $lead = $this->createLead(['email' => 'Proprio.Fictif@example.test', 'city' => 'Sète', 'setters' => ['setContactName' => 'Camille Fictif']]);
        $devis = $this->createDevis($lead);
        $devis->setStatus('accepte')->setLogementAdresse('1 rue Imaginaire')->setLogementSurface(45);
        $this->em->flush();

        $this->client->request('GET', '/acquisition/leads/'.$lead->getId().'/convert/apercu');
        self::assertResponseIsSuccessful();
        $a = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertSame(['Camille', 'Fictif', 'proprio.fictif@example.test'], [$a['proprietaire']['prenom'], $a['proprietaire']['nom'], $a['proprietaire']['email']]);
        self::assertSame(['1 rue Imaginaire', 'Sète', 45], [$a['logement']['adresse'], $a['logement']['ville'], $a['logement']['surface']]);
        self::assertSame($devis->getId(), $a['devis']);
        self::assertNull($a['compte_existant']);
        self::assertSame([], $a['erreurs']);
        self::assertNull($this->em->getRepository(User::class)->findOneBy(['email' => 'proprio.fictif@example.test']), 'l\'aperçu ne crée rien');

        // Conversion, avec le nom du logement corrigé : aucun e-mail envoyé.
        $this->client->request('POST', '/acquisition/leads/'.$lead->getId().'/convert', ['_token' => $this->csrf('lead_convert'.$lead->getId()), 'logement_nom' => 'Studio du port']);
        self::assertResponseRedirects();
        self::assertEmailCount(0);
        $this->em->clear();
        $user = $this->em->getRepository(User::class)->findOneBy(['email' => 'proprio.fictif@example.test']);
        self::assertContains('ROLE_OWNER', $user->getRoles());
        $logements = $this->em->getRepository(Property::class)->findBy(['owner' => $user]);
        self::assertCount(1, $logements);
        self::assertSame(['Studio du port', '1 rue Imaginaire', 'Sète'], [$logements[0]->getName(), $logements[0]->getAddress(), $logements[0]->getCity()]);
        self::assertSame('CLIENT', $this->em->find(Lead::class, $lead->getId())->getStatus());

        // Un second prospect avec le même e-mail : le compte et le logement sont repris, rien n'est créé en double.
        $double = $this->createLead(['email' => 'proprio.fictif@example.test']);
        $d2 = $this->createDevis($double);
        $d2->setStatus('accepte')->setLogementAdresse('1 RUE IMAGINAIRE ');
        $this->em->flush();
        $this->client->request('POST', '/acquisition/leads/'.$double->getId().'/convert', ['_token' => $this->csrf('lead_convert'.$double->getId())]);
        $this->em->clear();
        self::assertCount(1, $this->em->getRepository(User::class)->findBy(['email' => 'proprio.fictif@example.test']));
        self::assertCount(1, $this->em->getRepository(Property::class)->findBy(['owner' => $user->getId()]));
    }

    public function testRefusSansEmailOuCompteNonProprietaire(): void
    {
        $this->login($this->createUser('ROLE_ADMIN'));
        $sansEmail = $this->createLead(['setters' => ['setEmail' => null]]);
        $this->client->request('POST', '/acquisition/leads/'.$sansEmail->getId().'/convert', ['_token' => $this->csrf('lead_convert'.$sansEmail->getId())]);
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'adresse e-mail valide');

        $agent = $this->createUser('ROLE_CLEANER');
        $lead = $this->createLead(['email' => $agent->getEmail()]);
        $this->client->request('POST', '/acquisition/leads/'.$lead->getId().'/convert', ['_token' => $this->csrf('lead_convert'.$lead->getId())]);
        $this->client->followRedirect();
        self::assertSelectorTextContains('body', 'pas propriétaire');
        $this->em->clear();
        self::assertNotSame('CLIENT', $this->em->find(Lead::class, $lead->getId())->getStatus());
    }
}
