<?php

namespace App\Controller;

use App\Entity\TarifPrestation;
use App\Form\TarifPrestationType;
use App\Service\ActivityLogService;
use App\Service\Tarif\TarifCatalog;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Partie 3 : catalogue des devis, géré par l'admin (ajouter, modifier, désactiver).
 * Pas de suppression : un tarif peut figurer dans d'anciens devis ; désactivé, il n'est plus proposé.
 * Un devis déjà fait ne change jamais : prix, libellé et unité sont recopiés dans chaque ligne.
 */
#[Route('/admin/tarifs')]
#[IsGranted('ROLE_ADMIN')]
class TarifController extends AbstractController
{
    use CsrfGuardTrait;

    #[Route('', name: 'app_tarifs', methods: ['GET'])]
    public function index(EntityManagerInterface $em): Response
    {
        $groupes = [];
        foreach (TarifCatalog::CATEGORIES as $cle => $libelle) {
            $groupes[$cle] = ['libelle' => $libelle, 'tarifs' => []];
        }
        foreach ($em->getRepository(TarifPrestation::class)->findBy([], ['surface_min' => 'ASC', 'nom' => 'ASC']) as $t) {
            $cle = (string) $t->getCategorie();
            $groupes[$cle] ??= ['libelle' => $cle, 'tarifs' => []];
            $groupes[$cle]['tarifs'][] = $t;
        }

        // Ordre de la grille de référence, tarifs ajoutés ensuite, désactivés en dernier.
        $ordre = array_flip(array_column(TarifCatalog::ITEMS, 'code'));
        foreach ($groupes as &$g) {
            usort($g['tarifs'], fn (TarifPrestation $a, TarifPrestation $b) => [!$a->isActif(), $ordre[(string) $a->getCode()] ?? 999, (string) $a->getNom()] <=> [!$b->isActif(), $ordre[(string) $b->getCode()] ?? 999, (string) $b->getNom()]);
        }
        unset($g);

        return $this->render('tarif/index.html.twig', ['groupes' => array_filter($groupes, fn (array $g) => [] !== $g['tarifs'])]);
    }

    #[Route('/nouveau', name: 'app_tarif_new', methods: ['GET', 'POST'])]
    public function new(Request $request, EntityManagerInterface $em, ActivityLogService $journal): Response
    {
        $tarif = (new TarifPrestation())->setActif(true)->setCategorie('intervention')->setUnite('par prestation');
        $form = $this->createForm(TarifPrestationType::class, $tarif);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $em->persist($tarif);
            $em->flush();
            $journal->log('Tarif ajouté', (string) $tarif->getNom(), 'Tarif n° '.$tarif->getId());
            $this->addFlash('success', 'Tarif ajouté.');

            return $this->redirectToRoute('app_tarifs');
        }

        return $this->render('tarif/form.html.twig', ['form' => $form, 'tarif' => null]);
    }

    #[Route('/{id}/modifier', name: 'app_tarif_edit', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    public function edit(TarifPrestation $tarif, Request $request, EntityManagerInterface $em, ActivityLogService $journal): Response
    {
        $avant = self::snapshot($tarif);
        $form = $this->createForm(TarifPrestationType::class, $tarif);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $em->flush();
            $changes = ActivityLogService::diff($avant, self::snapshot($tarif));
            if ([] !== $changes) {
                $journal->log('Tarif modifié', (string) $tarif->getNom(), 'Tarif n° '.$tarif->getId(), $changes);
            }
            $this->addFlash('success', 'Tarif modifié. Les devis déjà faits ne changent pas.');

            return $this->redirectToRoute('app_tarifs');
        }

        return $this->render('tarif/form.html.twig', ['form' => $form, 'tarif' => $tarif]);
    }

    #[Route('/{id}/activer', name: 'app_tarif_toggle', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function toggle(TarifPrestation $tarif, Request $request, EntityManagerInterface $em, ActivityLogService $journal): Response
    {
        $this->denyUnlessCsrf('tarif_toggle'.$tarif->getId(), $request);
        $tarif->setActif(!$tarif->isActif());
        $em->flush();
        $journal->log($tarif->isActif() ? 'Tarif réactivé' : 'Tarif désactivé', (string) $tarif->getNom(), 'Tarif n° '.$tarif->getId());
        $this->addFlash('success', $tarif->isActif() ? 'Tarif réactivé : il est de nouveau proposé dans les devis.' : 'Tarif désactivé : il n’est plus proposé dans les nouveaux devis.');

        return $this->redirectToRoute('app_tarifs');
    }

    /** @return array<string, scalar|null> */
    private static function snapshot(TarifPrestation $t): array
    {
        return ['Nom' => $t->getNom(), 'Catégorie' => $t->getCategorie(), 'Prix' => $t->getPrix(), 'Unité' => $t->getUnite(),
            'Surface min.' => $t->getSurfaceMin(), 'Surface max.' => $t->getSurfaceMax(), 'Sur devis' => $t->isSurDevis() ? 'oui' : 'non',
            'Description' => $t->getDescription(), 'Actif' => $t->isActif() ? 'oui' : 'non'];
    }
}
