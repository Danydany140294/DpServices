<?php

namespace App\Tests\Functional\Devis;

use App\Entity\TarifPrestation;
use App\Service\MistralService;
use App\Tests\Support\AppWebTestCase;

/**
 * Session 4, revue finale : la liste proposée à l'IA venait d'un texte écrit en
 * dur (noms d'une ancienne grille) ; avec la grille à jour, aucune suggestion ne
 * pouvait être cochée. Elle vient maintenant des tarifs en base, et seules les
 * réponses qui correspondent à un vrai tarif sont gardées.
 */
final class AiSuggestionTarifsTest extends AppWebTestCase
{
    public function testPromptListsCurrentTarifsAndKeepsOnlyKnownNames(): void
    {
        foreach ($this->em->getRepository(TarifPrestation::class)->findAll() as $t) {
            $this->em->remove($t);
        }
        $this->em->persist((new TarifPrestation())->setNom('Formule Rotation — Ménage + Linge')->setCategorie('formule_rotation')->setPrix(40)->setUnite('u')->setSurDevis(false));
        $this->em->persist((new TarifPrestation())->setNom('Check-in / Check-out')->setCategorie('conciergerie')->setPrix(25)->setUnite('u')->setSurDevis(false));
        $this->em->persist((new TarifPrestation())->setNom('Remise en état importante')->setCategorie('specifique')->setPrix(0)->setUnite('sur devis')->setSurDevis(true));
        $this->em->flush();

        $prompts = new \ArrayObject();
        $mock = $this->createStub(MistralService::class);
        $mock->method('generate')->willReturnCallback(function (string $prompt) use ($prompts) {
            $prompts[] = $prompt;

            return '{"suggestions": ["Formule Rotation — Ménage + Linge", "Option Linge", "<script>"], "explication": "Essai."}';
        });
        static::getContainer()->set(MistralService::class, $mock);

        $this->login($this->createUser('ROLE_ADMIN'));
        $lead = $this->createLead();
        $this->client->request('POST', '/acquisition/leads/'.$lead->getId().'/ai-suggest', ['_token' => $this->csrf('lead_ai_suggest'.$lead->getId())]);
        self::assertResponseRedirects();
        $crawler = $this->client->followRedirect();

        self::assertCount(1, $prompts);
        self::assertStringContainsString("'Formule Rotation — Ménage + Linge'", $prompts[0]);
        self::assertStringContainsString("'Check-in / Check-out'", $prompts[0]);
        self::assertStringNotContainsString('Remise en état importante', $prompts[0], 'les tarifs sur devis ne sont pas cochables');
        self::assertStringNotContainsString('Option Linge', $prompts[0], 'plus d\'ancienne liste écrite en dur');

        $checked = $crawler->filter('[data-devis-choix]:checked')->each(fn ($n) => $n->closest('label')->filter('.aq-nom')->text());
        self::assertSame(['Formule Rotation — Ménage + Linge'], $checked);
    }
}
