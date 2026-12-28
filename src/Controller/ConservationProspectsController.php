<?php

namespace App\Controller;

use App\Entity\CompanySettings;
use App\Service\Acquisition\DonneesProspects;
use App\Service\ActivityLogService;
use App\Service\Company\CompanySettingsProvider;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Paramètres → Conservation des prospects (28/12/2026). Désactivée par défaut. Avant d'activer, l'administrateur voit
 * combien de fiches seraient concernées (simulation, rien n'est effacé). Activer ne supprime rien tout de suite :
 * l'effacement reste lancé à la main sur le serveur (commande app:prospects:conservation --appliquer), comme avant.
 */
#[Route('/admin/parametres/conservation-prospects')]
#[IsGranted('ROLE_ADMIN')]
class ConservationProspectsController extends AbstractController
{
    use CsrfGuardTrait;

    public const DUREES = [6, 12, 18, 24, 36, 48, 60, 120];

    public function __construct(private readonly DonneesProspects $donnees, private readonly CompanySettingsProvider $company)
    {
    }

    #[Route('', name: 'app_conservation_prospects', methods: ['GET'])]
    public function page(Request $request): Response
    {
        $active = $this->donnees->dureeConservationMois();
        $essai = $request->query->getInt('mois');
        $mois = in_array($essai, self::DUREES, true) ? $essai : null;
        $simulation = null;
        $erreur = false;
        if (null !== $mois) {
            try {
                $simulation = $this->donnees->simulerConservation($mois);
            } catch (\Throwable) {
                $erreur = true;
            }
        }

        $r = $this->render('conservation_prospects/index.html.twig', [
            'active' => $active, 'mois' => $mois, 'simulation' => $simulation, 'erreur' => $erreur, 'durees' => self::DUREES,
        ]);
        $r->headers->set('Cache-Control', 'no-store');

        return $r;
    }

    /** Active (avec une durée de la liste) ou désactive. Aucune fiche n'est effacée ici. */
    #[Route('', name: 'app_conservation_prospects_save', methods: ['POST'])]
    public function enregistrer(Request $request, EntityManagerInterface $em, ActivityLogService $journal): Response
    {
        $this->denyUnlessCsrf('conservation_prospects', $request);
        $s = $em->find(CompanySettings::class, CompanySettings::SINGLE_ID) ?? $this->company->get();
        if ('desactiver' === $request->request->get('action')) {
            $s->setProspectConservationMois(null);
            $message = 'Conservation désactivée : aucune fiche ne sera effacée pour ancienneté.';
            $journal->log('Conservation des prospects désactivée', 'Paramètres');
        } else {
            $mois = $request->request->getInt('mois');
            if (!in_array($mois, self::DUREES, true)) {
                $this->addFlash('error', 'Choisissez une durée dans la liste.');

                return $this->redirectToRoute('app_conservation_prospects');
            }
            $s->setProspectConservationMois($mois);
            $message = sprintf('Conservation activée : %d mois. Rien n’est effacé tant que l’effacement n’est pas lancé sur le serveur.', $mois);
            $journal->log('Conservation des prospects activée', sprintf('%d mois', $mois));
        }
        if (!$em->contains($s)) {
            $em->persist($s);
        }
        $em->flush();
        $this->addFlash('success', $message);

        return $this->redirectToRoute('app_conservation_prospects');
    }
}
