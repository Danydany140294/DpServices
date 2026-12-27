<?php

namespace App\Controller;

use App\Entity\Lead;
use App\Service\Acquisition\ReglagesScore;
use App\Service\ActivityLogService;
use App\Service\Company\CompanySettingsProvider;
use App\Service\ScoringService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * SUITE B3 : réglages du score (villes de la zone, points) et aperçu du recalcul avant de l'appliquer.
 * En JSON tant que l'écran n'est pas choisi ; le recalcul lui-même reste le bouton de la liste des prospects.
 */
#[Route('/acquisition/score')]
#[IsGranted('ROLE_ADMIN')]
class ScoreController extends AbstractController
{
    use CsrfGuardTrait;

    #[Route('/reglages', name: 'app_score_reglages', methods: ['GET'])]
    public function reglages(ScoringService $scoring): JsonResponse
    {
        return $this->json(['reglages' => $scoring->reglages()->versTableau(), 'csrf' => $this->container->get('security.csrf.token_manager')->getToken('score_reglages')->getValue()]);
    }

    /** Enregistre les réglages (JSON : mêmes clés que GET). Rien n'est recalculé ici : voir l'aperçu. */
    #[Route('/reglages', name: 'app_score_reglages_save', methods: ['POST'])]
    public function enregistrer(Request $request, CompanySettingsProvider $company, EntityManagerInterface $em, ActivityLogService $journal, ScoringService $scoring): JsonResponse
    {
        $this->denyUnlessCsrf('score_reglages', $request);
        $recu = json_decode($request->getContent(), true);
        if (!is_array($recu)) {
            return $this->json(['erreur' => 'Réglages illisibles.'], 400);
        }
        $avant = $scoring->reglages()->versTableau();
        $apres = ReglagesScore::depuis(array_replace($avant, $recu))->versTableau();
        $settings = $company->get();
        $settings->setScoreReglages($apres)->setUpdatedAt(new \DateTimeImmutable());
        if (!$em->contains($settings)) {
            $em->persist($settings);
        }
        $em->flush();
        $changes = [];
        foreach ($apres as $cle => $valeur) {
            if ($valeur !== ($avant[$cle] ?? null)) {
                $changes[] = ['field' => $cle, 'old' => json_encode($avant[$cle] ?? null, JSON_UNESCAPED_UNICODE), 'new' => json_encode($valeur, JSON_UNESCAPED_UNICODE)];
            }
        }
        $journal->log('Réglages du score modifiés', [] === $changes ? 'aucun changement' : count($changes).' réglage(s)', null, $changes);

        return $this->json(['reglages' => $apres]);
    }

    /**
     * Aperçu du recalcul : combien de scores changeraient, et les plus gros écarts. Rien n'est enregistré.
     * Parcours par paquets (2 000 prospects sans tout garder en mémoire).
     */
    #[Route('/apercu-recalcul', name: 'app_score_apercu', methods: ['GET'])]
    public function apercu(EntityManagerInterface $em, ScoringService $scoring): JsonResponse
    {
        $reglages = $scoring->reglages();
        $total = 0;
        $changes = [];
        $q = $em->createQuery('SELECT l FROM '.Lead::class.' l LEFT JOIN l.category c ORDER BY l.id');
        foreach ($q->toIterable() as $lead) {
            ++$total;
            $nouveau = $scoring->calculate($lead, $reglages);
            if ($nouveau !== $lead->getScore()) {
                $changes[] = ['id' => $lead->getId(), 'nom' => $lead->getCompanyName(), 'avant' => $lead->getScore(), 'apres' => $nouveau];
            }
            $em->detach($lead);
        }
        usort($changes, static fn ($a, $b) => abs($b['apres'] - $b['avant']) <=> abs($a['apres'] - $a['avant']));

        return $this->json(['prospects' => $total, 'changeraient' => count($changes), 'exemples' => array_slice($changes, 0, 20)]);
    }
}
