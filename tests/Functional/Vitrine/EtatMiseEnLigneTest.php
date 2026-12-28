<?php

namespace App\Tests\Functional\Vitrine;

use App\Tests\Support\AppWebTestCase;

/** SUITE E : l'état « en attente » du vrai site, sans aucune valeur secrète. */
final class EtatMiseEnLigneTest extends AppWebTestCase
{
    public function testEnAttenteEtCeQuiManque(): void
    {
        $this->login($this->createUser('ROLE_ADMIN'));
        $this->client->request('GET', '/admin/mise-en-ligne.json');
        self::assertResponseIsSuccessful();
        $brut = (string) $this->client->getResponse()->getContent();
        $e = json_decode($brut, true);

        self::assertFalse($e['ouvert'], 'vitrine non publiée et envois simulés : le site est en attente');
        $attente = array_column($e['en_attente'], 'etat', 'cle');
        self::assertSame('ok', $attente['vitrine']);
        self::assertSame('ok', $attente['indexation']);
        self::assertSame('ok', $attente['envois']);
        self::assertSame('ok', $attente['admin'], 'un seul administrateur actif');

        $ouvrir = array_column($e['pour_ouvrir'], null, 'cle');
        self::assertSame('manque', $ouvrir['mailer']['etat'], 'MAILER_DSN=null:// en test');
        self::assertSame('manque', $ouvrir['mentions']['etat']);
        self::assertSame('facultatif', $ouvrir['conservation']['etat']);
        self::assertSame(\count($e['en_attente']) + \count($e['pour_ouvrir']), array_sum($e['resume']));
        self::assertStringNotContainsString('null://', $brut, 'aucune valeur de variable n’est rendue');

        // Un deuxième administrateur actif : signalé.
        $this->createUser('ROLE_ADMIN');
        $this->client->request('GET', '/admin/mise-en-ligne.json');
        $e2 = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertSame('attention', array_column($e2['en_attente'], 'etat', 'cle')['admin']);
    }
}
