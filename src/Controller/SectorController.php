<?php

namespace App\Controller;

use App\Entity\Property;
use App\Entity\Sector;
use App\Entity\User;
use App\Form\SectorType;
use App\Repository\SectorRepository;
use App\Service\ActivityLogService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Lot 2 (partie 6, point 7) : secteurs et fuseaux horaires, gérés par l'administrateur. */
#[IsGranted('ROLE_ADMIN')]
#[Route('/admin/secteurs')]
class SectorController extends AbstractController
{
    use CsrfGuardTrait;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly SectorRepository $sectors,
        private readonly ActivityLogService $journal,
    ) {
    }

    #[Route('', name: 'app_sectors', methods: ['GET', 'POST'])]
    public function index(Request $request): Response
    {
        $sector = new Sector();
        $form = $this->createForm(SectorType::class, $sector);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            if (null !== $this->sectors->findOneByLooseName($sector->getName())) {
                $this->addFlash('error', sprintf('Le secteur « %s » existe déjà (majuscules et accents ignorés).', $sector->getName()));

                return $this->redirectToRoute('app_sectors');
            }
            $this->em->persist($sector);
            $this->em->flush();
            $this->sectors->forget();
            $this->journal->log('Secteur ajouté', sprintf('%s — %s', $sector->getName(), $sector->getTimezoneLabel()));
            $this->addFlash('success', sprintf('Secteur « %s » ajouté.', $sector->getName()));

            return $this->redirectToRoute('app_sectors');
        }

        $usage = $this->usage();
        $sectors = $this->sectors->findAllOrdered();
        $counts = [];
        foreach ($sectors as $s) {
            $counts[$s->getId()] = $usage[Sector::normalize($s->getName())] ?? 0;
        }

        return $this->render('sector/index.html.twig', [
            'sectors' => $sectors,
            'counts' => $counts,
            'form' => $form,
        ], new Response(null, $form->isSubmitted() ? 422 : 200));
    }

    #[Route('/{id}/modifier', name: 'app_sector_edit', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    public function edit(Sector $sector, Request $request): Response
    {
        $before = $sector->getTimezoneLabel();
        $form = $this->createForm(SectorType::class, $sector, ['with_name' => false]);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $this->em->flush();
            $this->sectors->forget();
            if ($before !== $sector->getTimezoneLabel()) {
                $this->journal->log('Fuseau d\'un secteur modifié', sprintf('%s : « %s » → « %s »', $sector->getName(), $before, $sector->getTimezoneLabel()), null, [['field' => 'Fuseau horaire', 'old' => $before, 'new' => $sector->getTimezoneLabel()]]);
            }
            $this->addFlash('success', sprintf('Secteur « %s » enregistré.', $sector->getName()));

            return $this->redirectToRoute('app_sectors');
        }

        return $this->render('sector/edit.html.twig', ['sector' => $sector, 'form' => $form],
            new Response(null, $form->isSubmitted() ? 422 : 200));
    }

    #[Route('/{id}/supprimer', name: 'app_sector_delete', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function delete(Sector $sector, Request $request): Response
    {
        $this->denyUnlessCsrf('sector_delete'.$sector->getId(), $request);
        $n = $this->usage()[Sector::normalize($sector->getName())] ?? 0;
        if ($n > 0) {
            $this->addFlash('error', sprintf('Le secteur « %s » est encore utilisé par %d logement(s) ou compte(s) : changez-les d\'abord.', $sector->getName(), $n));

            return $this->redirectToRoute('app_sectors');
        }
        $this->em->remove($sector);
        $this->em->flush();
        $this->sectors->forget();
        $this->journal->log('Secteur supprimé', $sector->getName());
        $this->addFlash('success', sprintf('Secteur « %s » supprimé.', $sector->getName()));

        return $this->redirectToRoute('app_sectors');
    }

    /** @return array<string, int> nombre de logements et de comptes par secteur (nom normalisé) */
    private function usage(): array
    {
        $usage = [];
        foreach ([Property::class, User::class] as $class) {
            $rows = $this->em->createQueryBuilder()->select('e.sector AS s, COUNT(e.id) AS n')->from($class, 'e')
                ->where('e.sector IS NOT NULL')->groupBy('e.sector')->getQuery()->getArrayResult();
            foreach ($rows as $row) {
                $key = Sector::normalize((string) $row['s']);
                $usage[$key] = ($usage[$key] ?? 0) + (int) $row['n'];
            }
        }

        return $usage;
    }
}
