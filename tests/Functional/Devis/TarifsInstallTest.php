<?php

namespace App\Tests\Functional\Devis;

use App\Entity\TarifPrestation;
use App\Service\Tarif\TarifCatalog;
use App\Tests\Support\AppWebTestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

/** Session 4, point B8 : grille tarifaire installable sur un site neuf, jamais écrasée ; toutes les catégories visibles dans le devis. */
final class TarifsInstallTest extends AppWebTestCase
{
    private function install(): CommandTester
    {
        $t = new CommandTester((new Application(static::$kernel))->find('app:tarifs:install'));
        $t->execute([]);

        return $t;
    }

    public function testInstallsOnEmptyTableOnly(): void
    {
        foreach ($this->em->getRepository(TarifPrestation::class)->findAll() as $t) {
            $this->em->remove($t);
        }
        $this->em->flush();
        self::assertSame(0, $this->install()->getStatusCode());
        $repo = $this->em->getRepository(TarifPrestation::class);
        self::assertSame(count(TarifCatalog::ITEMS), $repo->count([]));

        $first = $repo->findOneBy(['code' => 'menage_seul_45']);
        $first->setPrix(99);
        $this->em->flush();
        $again = $this->install();
        self::assertStringContainsString('rien n\'est modifié', $again->getDisplay());
        self::assertSame(count(TarifCatalog::ITEMS), $repo->count([]));
        $this->em->refresh($first);
        self::assertSame(99.0, (float) $first->getPrix(), 'jamais d\'écrasement');
    }

    public function testEveryCategoryIsShownOnTheQuoteForm(): void
    {
        foreach ($this->em->getRepository(TarifPrestation::class)->findAll() as $t) {
            $this->em->remove($t);
        }
        $this->em->flush();
        $this->install();
        $odd = (new TarifPrestation())->setNom('Tarif hors grille')->setCategorie('autre_chose')->setPrix(10)->setUnite('u')->setSurDevis(false);
        $this->em->persist($odd);
        $this->em->flush();

        $this->login($this->createUser('ROLE_ADMIN'));
        $crawler = $this->client->request('GET', '/acquisition/devis/nouveau/'.$this->createLead()->getId());
        self::assertResponseIsSuccessful();
        $names = $crawler->filter('[data-devis-ligne] .aq-nom')->each(fn ($n) => $n->text());
        foreach (TarifCatalog::ITEMS as $item) {
            self::assertContains($item['nom'], $names);
        }
        self::assertContains('Tarif hors grille', $names, 'une catégorie inconnue reste visible');
    }
}
