<?php

namespace App\Tests\Functional\Acquisition;

use App\Entity\LeadActivity;
use App\Service\Acquisition\ChiffresAcquisition;
use App\Tests\Support\AppWebTestCase;

/** SUITE B10 : chiffres calculés depuis la base, sur une période (ici en 2001, pour ne compter que ce test). */
final class ChiffresAcquisitionTest extends AppWebTestCase
{
    public function testChiffresDeLaPeriode(): void
    {
        $jour = new \DateTimeImmutable('2001-03-10 09:00');
        $d1 = $this->createLead(['setters' => ['setSource' => 'vitrine', 'setCreatedAt' => $jour]]);
        $this->createLead(['setters' => ['setSource' => 'vitrine', 'setCreatedAt' => $jour->modify('+1 day')]]);
        $this->createLead(['status' => 'OUT_OF_AREA', 'setters' => ['setSource' => 'vitrine-hors-zone', 'setCreatedAt' => $jour]]);
        $this->createLead(['setters' => ['setSource' => 'vitrine', 'setCreatedAt' => new \DateTimeImmutable('2001-05-01')]]);
        $this->em->persist((new LeadActivity())->setLead($d1)->setType('CALL')->setActivityDate($jour->modify('+6 hours')));
        $prospect = $this->createLead(['setters' => ['setSource' => 'Google Places']]);
        $this->em->persist((new LeadActivity())->setLead($prospect)->setType('EMAIL')->setActivityDate($jour));
        $this->em->persist((new LeadActivity())->setLead($prospect)->setType('SMS')->setActivityDate($jour));
        foreach (['accepte', 'envoye', 'refuse', 'envoye'] as $i => $statut) {
            $d = $this->createDevis($prospect);
            $d->setStatus($statut)->setSentAt($jour->modify('+'.$i.' days'))->setTotal(100.0 * ($i + 1));
        }
        $this->em->flush();

        $c = static::getContainer()->get(ChiffresAcquisition::class)->calculer(new \DateTimeImmutable('2001-03-01'), new \DateTimeImmutable('2001-03-31'));
        self::assertSame(3, $c['demandes_recues'], 'dans la zone et hors zone, pas celle de mai');
        self::assertSame(2, $c['prospects_contactes']);
        self::assertSame(4, $c['devis_envoyes']);
        self::assertSame(1, $c['devis_acceptes']);
        self::assertSame(25.0, $c['taux_acceptation']);
        self::assertGreaterThanOrEqual(600.0, $c['montant_en_attente'], '200 + 400 au moins (les autres tests peuvent en ajouter)');
        self::assertSame(6.0, $c['delai_moyen_reponse_heures']);
        self::assertSame(1, $c['demandes_sans_reponse']);

        $vide = static::getContainer()->get(ChiffresAcquisition::class)->calculer(new \DateTimeImmutable('1990-01-01'), new \DateTimeImmutable('1990-01-31'));
        self::assertNull($vide['taux_acceptation'], 'aucun devis : pas de taux inventé');
        self::assertNull($vide['delai_moyen_reponse_heures']);

        self::assertSame('Site (vitrine)', ChiffresAcquisition::libelleSource('vitrine-hors-zone'));
        self::assertSame('Recherche de prospects', ChiffresAcquisition::libelleSource('Google Places'));

        $this->login($this->createUser('ROLE_ADMIN'));
        $this->client->request('GET', '/acquisition/chiffres.json?du=2001-03-01&au=2001-03-31');
        self::assertSame(3, json_decode((string) $this->client->getResponse()->getContent(), true)['demandes_recues']);
        $this->client->request('GET', '/acquisition/chiffres.json?du=2001-04-01&au=2001-03-01');
        self::assertResponseStatusCodeSame(400);
    }
}
