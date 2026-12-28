<?php

namespace App\Tests\Functional\Acquisition;

use App\Tests\Support\AppWebTestCase;

/** Q7 b « Ce qui manque d'abord » : réservé à l'administrateur, aucune valeur secrète, villes et conservation signalées. */
final class MiseEnLigneEcranTest extends AppWebTestCase
{
    public function testCeQuiManqueDabordSansSecret(): void
    {
        $this->login($this->createUser('ROLE_ADMIN'));
        $crawler = $this->client->request('GET', '/admin/mise-en-ligne');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));
        $page = (string) $this->client->getResponse()->getContent();

        // Seules les lignes à faire sont en haut, chacune avec son réglage ; le reste est replié.
        $haut = $crawler->filter('.aq-carte')->first();
        self::assertStringContainsString('À faire avant d’ouvrir', $haut->text());
        self::assertCount(0, $haut->filter('[data-mel] .statut--terminee'), 'aucune ligne prête en haut');
        self::assertSame('/admin/vitrine', $haut->filter('[data-mel="mentions"] a')->attr('href'));
        // Point 10 : villes du score vides, signalées avec un lien vers le réglage du score.
        self::assertStringContainsString('Aucune ville', $haut->filter('[data-mel="villes"]')->text());
        self::assertSame('/acquisition/score/reglages', $haut->filter('[data-mel="villes"] a')->attr('href'));
        // Point 11 : conservation désactivée, signalée.
        self::assertSelectorTextContains('[data-mel-conservation]', 'Désactivée');
        self::assertSelectorExists('details.aq-replie [data-mel="envois"]');
        // « Régler » relié aux pages Modèles de messages et Conservation des prospects (aussi dans la partie repliée).
        self::assertSame('/acquisition/modeles', $crawler->filter('[data-mel="modeles"] a')->attr('href'));
        self::assertSame('/admin/parametres/conservation-prospects', $crawler->filter('[data-mel="conservation"] a')->attr('href'));
        self::assertSame('/admin/parametres/conservation-prospects', $crawler->filter('[data-mel-conservation] a')->attr('href'));
        self::assertSelectorCount(1, '.aq .btn--principal');

        foreach (['MAILER_DSN', 'BREVO_API_KEY', 'MISTRAL_API_KEY'] as $v) {
            $valeur = (string) ($_SERVER[$v] ?? $_ENV[$v] ?? '');
            if (\strlen($valeur) > 3) {
                self::assertStringNotContainsString($valeur, $page, $v.' n’est jamais affichée');
            }
        }
        self::assertStringNotContainsString('null://', $page);
    }

    public function testReserveALAdministrateur(): void
    {
        $this->login($this->createUser('ROLE_OWNER'));
        $this->client->request('GET', '/admin/mise-en-ligne');
        self::assertResponseStatusCodeSame(403);
    }
}
