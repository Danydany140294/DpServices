<?php

namespace App\Controller;

use App\Entity\CleaningService;
use App\Form\CleaningServiceType;
use App\Repository\CleaningServiceRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/admin/services')]
#[IsGranted('ROLE_ADMIN')]
class CleaningServiceController extends AbstractController
{
    use CsrfGuardTrait;

    #[Route('', name: 'app_services')]
    public function index(CleaningServiceRepository $repo): Response
    {
        return $this->render('cleaning_service/index.html.twig', [
            // Session 3, point 12 : ordre alphabétique.
            'services' => $repo->findBy([], ['name' => 'ASC', 'id' => 'ASC']),
        ]);
    }

    #[Route('/new', name: 'app_service_new')]
    public function new(Request $request, EntityManagerInterface $em): Response
    {
        $service = new CleaningService();
        // Partie 1 a : une nouvelle prestation part du modèle par défaut, modifiable avant d'enregistrer.
        $service->setChecklistTemplate(\App\Service\Checklist\ChecklistDefaut::texte(null));
        $form = $this->createForm(CleaningServiceType::class, $service);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            // Modèle par défaut laissé tel quel pour une prestation « Ménage + linge » : on ajoute le linge.
            if (\App\Service\Checklist\ChecklistDefaut::texte(null) === str_replace('
', '
', (string) $service->getChecklistTemplate()) && \App\Service\Checklist\ChecklistDefaut::avecLinge($service->getName())) {
                $service->setChecklistTemplate(\App\Service\Checklist\ChecklistDefaut::texte($service->getName()));
            }
            $em->persist($service);
            $em->flush();
            $this->addFlash('success', 'Prestation créée.');

            return $this->redirectToRoute('app_services');
        }

        return $this->render('cleaning_service/new.html.twig', [
            'form' => $form,
        ]);
    }

    #[Route('/{id}/edit', name: 'app_service_edit')]
    public function edit(CleaningService $service, Request $request, EntityManagerInterface $em, \App\Service\ActivityLogService $journal): Response
    {
        $form = $this->createForm(CleaningServiceType::class, $service);
        $before = self::snapshot($service);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $em->flush();
            // Session 3, point 31 : avant / après dans l'historique.
            $changes = \App\Service\ActivityLogService::diff($before, self::snapshot($service));
            if ([] !== $changes) {
                $journal->log('Prestation modifiée', (string) $service->getName(), 'Prestation n° '.$service->getId(), $changes);
            }
            $this->addFlash('success', 'Prestation modifiée.');

            return $this->redirectToRoute('app_services');
        }

        return $this->render('cleaning_service/edit.html.twig', [
            'form' => $form,
            'service' => $service,
        ]);
    }

    #[Route('/{id}/delete', name: 'app_service_delete', methods: ['POST'])]
    public function delete(CleaningService $service, Request $request, EntityManagerInterface $em, \App\Service\ActivityLogService $journal): Response
    {
        $this->denyUnlessCsrf('delete_service'.$service->getId(), $request);
        $used = (int) $em->createQuery('SELECT COUNT(r.id) FROM App\Entity\CleaningRequest r WHERE r.service = :s')
            ->setParameter('s', $service)->getSingleScalarResult();
        if ($used > 0) {
            $this->addFlash('error', sprintf('Suppression impossible : cette prestation est utilisée par %d demande(s).', $used));

            return $this->redirectToRoute('app_services');
        }
        $name = (string) $service->getName();
        $em->remove($service);
        $em->flush();
        $journal->log('Prestation supprimée', $name);
        $this->addFlash('success', 'Prestation supprimée.');

        return $this->redirectToRoute('app_services');
    }

    /** @return array<string, scalar|null> */
    private static function snapshot(CleaningService $s): array
    {
        return ['Nom' => $s->getName(), 'Durée (min)' => $s->getDuration()];
    }
}
