<?php

namespace App\Tests\Functional\Checklist;

use App\Entity\CleaningRequest;
use App\Entity\CleaningService;
use App\Entity\MissionChecklistItem;
use App\Entity\User;
use App\Service\Checklist\ChecklistDefaut;
use App\Service\Report\OwnerMonthlyReport;
use App\Tests\Support\AppWebTestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Partie 1 (28/12/2026) : modèle de checklist par défaut (jamais à la place d'un modèle écrit) et
 * commentaire de l'agent sur une tâche (vu par l'admin seulement, ne coche jamais, renvoi sans doublon).
 */
final class ChecklistPartie1Test extends AppWebTestCase
{
    public function testLeModeleParDefautNeRemplaceJamaisUneChecklistEcrite(): void
    {
        $vide = $this->createService('Ménage seul — test '.uniqid());
        $linge = $this->createService('Ménage + linge — test '.uniqid());
        $ecrite = $this->createService('Prestation écrite '.uniqid());
        $ecrite->setChecklistTemplate('Terrasse : Balayer');
        $this->em->flush();

        $cmd = fn () => new CommandTester((new Application(static::$kernel))->find('app:checklist:modele-par-defaut'));
        $sim = $cmd();
        $sim->execute([]);
        self::assertStringContainsString('Simulation', $sim->getDisplay());
        $this->em->clear();
        self::assertNull($this->em->find(CleaningService::class, $vide->getId())->getChecklistTemplate(), 'simulation : rien d\'écrit');

        $app = $cmd();
        $app->execute(['--appliquer' => true]);
        $this->em->clear();
        $tVide = (string) $this->em->find(CleaningService::class, $vide->getId())->getChecklistTemplate();
        $tLinge = (string) $this->em->find(CleaningService::class, $linge->getId())->getChecklistTemplate();
        self::assertSame(ChecklistDefaut::texte('Ménage seul'), $tVide);
        self::assertStringNotContainsString('Linge :', $tVide);
        self::assertCount(14, explode("\n", $tVide));
        self::assertStringContainsString('Linge : Serviettes propres installées', $tLinge);
        self::assertCount(16, explode("\n", $tLinge));
        self::assertStringEndsWith('Avant de partir : Lumières éteintes, fenêtres et porte fermées', $tLinge);
        self::assertSame('Terrasse : Balayer', $this->em->find(CleaningService::class, $ecrite->getId())->getChecklistTemplate());

        $encore = $cmd();
        $encore->execute(['--appliquer' => true]);
        self::assertStringNotContainsString((string) $vide->getName(), $encore->getDisplay(), 'relancée : rien à refaire pour elle');
    }

    /** @return array{0: CleaningRequest, 1: User, 2: User, 3: MissionChecklistItem} */
    private function mission(): array
    {
        $s = $this->createService('Ménage commentaire '.uniqid());
        $s->setChecklistTemplate("Cuisine : Plan de travail\nCuisine : Four");
        $this->em->flush();
        $owner = $this->createUser('ROLE_OWNER');
        $agent = $this->createUser('ROLE_CLEANER');
        $m = $this->createMission($this->createProperty($owner), $agent, CleaningRequest::STATUS_VALIDATED, new \DateTime('today'), $s);
        $item = $this->em->getRepository(MissionChecklistItem::class)->findOneBy(['mission' => $m->getId()], ['position' => 'ASC']);

        return [$m, $agent, $owner, $item];
    }

    private function commenter(CleaningRequest $m, MissionChecklistItem $i, string $texte, ?string $jeton = null): array
    {
        $this->client->request('POST', '/cleaner/mission/'.$m->getId().'/checklist/'.$i->getId().'/commentaire', ['_token' => $jeton ?? $this->csrf('agent_mission'.$m->getId()), 'comment' => $texte]);

        return json_decode((string) $this->client->getResponse()->getContent(), true) ?? [];
    }

    public function testCommentaireFixeSansDoublonNeCocheJamaisEtSEfface(): void
    {
        [$m, $agent, , $item] = $this->mission();
        $this->login($agent);

        $j = $this->commenter($m, $item, "  Four   très sale,\n prévoir plus de temps  ");
        self::assertTrue($j['ok']);
        self::assertSame('Four très sale, prévoir plus de temps', $j['comment'], 'même texte que le téléphone garde');
        // Renvoi depuis la file (même texte) : même résultat, rien ne double.
        $j2 = $this->commenter($m, $item, 'Four très sale, prévoir plus de temps');
        self::assertSame($j['comment'], $j2['comment']);
        $this->em->clear();
        $t = $this->em->find(MissionChecklistItem::class, $item->getId());
        self::assertSame('Four très sale, prévoir plus de temps', $t->getComment());
        self::assertFalse($t->isDone(), 'commenter ne coche jamais');

        self::assertSame(422, $this->statut(fn () => $this->commenter($m, $item, str_repeat('a', 301))));
        self::assertSame(403, $this->statut(fn () => $this->commenter($m, $item, 'x', 'jeton-faux')));
        self::assertTrue('application/json' === $this->client->getResponse()->headers->get('content-type'));

        $j3 = $this->commenter($m, $item, '');
        self::assertSame('', $j3['comment']);
        $this->em->clear();
        self::assertNull($this->em->find(MissionChecklistItem::class, $item->getId())->getComment());
    }

    private function statut(callable $f): int
    {
        $f();

        return $this->client->getResponse()->getStatusCode();
    }

    public function testUnAutreAgentEstRefuseEtLaFinEnvoyeeFigeLeCommentaire(): void
    {
        [$m, $agent, , $item] = $this->mission();
        $this->login($this->createUser('ROLE_CLEANER'));
        self::assertSame(403, $this->statut(fn () => $this->commenter($m, $item, 'intrus')));

        $m->setStatus(CleaningRequest::STATUS_AWAITING_VALIDATION);
        $this->em->flush();
        $this->login($agent);
        self::assertSame(403, $this->statut(fn () => $this->commenter($m, $item, 'trop tard')));
        $this->em->clear();
        self::assertNull($this->em->find(MissionChecklistItem::class, $item->getId())->getComment());
    }

    public function testAdminLeVoitDansControlerProprietaireEtRapportJamais(): void
    {
        [$m, $agent, $owner, $item] = $this->mission();
        $this->login($agent);
        $this->commenter($m, $item, 'Tache sur le plan de travail, partie au savon noir');
        $crawler = $this->client->request('GET', '/cleaner/mission/'.$m->getId().'/checklist');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-comm-ouvrir].a-comm'), 'signe du commentaire sur la bonne tâche');
        self::assertStringContainsString('code d’accès', $crawler->filter('.comm__aide')->first()->text());

        $m = $this->reload($m);
        $m->setStatus(CleaningRequest::STATUS_AWAITING_VALIDATION);
        $this->em->flush();
        $this->login($this->createUser('ROLE_ADMIN'));
        $crawler = $this->client->request('GET', '/admin/requests/'.$m->getId().'/controle');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('1 commentaire de l\'agent', $crawler->filter('.controle-fin__nb-comm')->text());
        self::assertStringContainsString('savon noir', $crawler->filter('.controle-fin__comm')->text());

        $m = $this->reload($m);
        $m->setStatus(CleaningRequest::STATUS_COMPLETED);
        $this->em->flush();
        $this->login($owner);
        $this->client->request('GET', '/owner/missions/'.$m->getId());
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('savon noir', (string) $this->client->getResponse()->getContent());

        $rapport = static::getContainer()->get(OwnerMonthlyReport::class);
        $html = static::getContainer()->get('twig')->render('report/owner_monthly_pdf.html.twig', [
            'report' => $rapport->build($this->reload($owner), (new \DateTime('today'))->format('Y-m'), true),
            'company' => static::getContainer()->get(\App\Service\Company\CompanySettingsProvider::class)->get(),
        ]);
        self::assertStringNotContainsString('savon noir', $html);
    }
}
