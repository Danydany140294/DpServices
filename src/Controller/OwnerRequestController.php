<?php

namespace App\Controller;

use App\Entity\CleaningRequest;
use App\Form\OwnerCleaningRequestType;
use App\Repository\PropertyRepository;
use App\Service\Mission\MissionWorkflow;
use App\Service\Time\LocalTime;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/owner/requests')]
#[IsGranted('ROLE_OWNER')]
class OwnerRequestController extends AbstractController
{
    use AppUserTrait;
    use MissionListTrait;

    public function __construct(
        private MissionWorkflow $workflow,
    ) {
    }

    #[Route('/new', name: 'app_owner_request_new')]
    public function new(Request $request, EntityManagerInterface $em, PropertyRepository $propertyRepo, LocalTime $time): Response
    {
        $user = $this->getUser();
        $properties = $propertyRepo->findBy(['owner' => $user]);

        $cleaningRequest = new CleaningRequest();
        $cleaningRequest->setStatus(CleaningRequest::STATUS_PENDING);

        // LOT 5, choix 5.4 A : le logement demandé (?logement=, s'il est à lui) ou celui de sa dernière demande,
        // et la prestation de sa dernière demande, déjà choisis. Tout reste modifiable et revérifié à l'envoi.
        $derniere = [] === $properties ? null : $em->getRepository(CleaningRequest::class)->findOneBy(['property' => $properties], ['id' => 'DESC']);
        $voulu = $request->query->getInt('logement');
        $logement = array_values(array_filter($properties, fn ($p) => $p->getId() === $voulu))[0] ?? $derniere?->getProperty() ?? (1 === count($properties) ? $properties[0] : null);
        if (null !== $logement && in_array($logement, $properties, true)) {
            $cleaningRequest->setProperty($logement);
        }
        if (null !== $derniere?->getService()) {
            $cleaningRequest->setService($derniere->getService());
        }

        $form = $this->createForm(OwnerCleaningRequestType::class, $cleaningRequest, [
            'properties' => $properties,
            'cartes' => true,
        ]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            // Sécurité : le logement choisi doit bien appartenir au propriétaire connecté
            if (!in_array($cleaningRequest->getProperty(), $properties, true)) {
                throw $this->createAccessDeniedException();
            }

            $em->persist($cleaningRequest);
            $em->flush();
            $this->workflow->ownerCreated($cleaningRequest, $this->appUser());

            $this->addFlash('success', 'Votre demande a été envoyée.');
            $this->rememberHighlight($request, $cleaningRequest->getId());

            return $this->redirectToRoute('app_owner_requests');
        }

        $zone = $time->zoneForProperty($cleaningRequest->getProperty() ?? ($properties[0] ?? null));
        $jours = [];
        foreach ([1, 2, 3, 7] as $n) {
            $d = $time->today($zone)->modify('+'.$n.' days');
            $jours[] = ['date' => $d->format('Y-m-d'), 'libelle' => match ($n) {
                1 => 'Demain', 2 => 'Après-demain', default => $d->format('d/m'),
            }];
        }

        return $this->render('owner/request_new.html.twig', ['form' => $form, 'logements' => $properties, 'jours' => $jours]);
    }

    #[Route('/{id}/edit', name: 'app_owner_request_edit')]
    public function edit(CleaningRequest $cleaningRequest, Request $request, EntityManagerInterface $em, PropertyRepository $propertyRepo): Response
    {
        $this->denyAccessUnlessOwner($cleaningRequest);

        if (!$this->workflow->can(MissionWorkflow::OWNER_EDIT, $cleaningRequest, $this->appUser())) {
            $this->addFlash('error', 'Cette demande a déjà été validée, elle ne peut plus être modifiée.');

            return $this->backToList($request, 'app_owner_requests');
        }
        $before = $this->workflow->snapshot($cleaningRequest);

        $user = $this->getUser();
        $properties = $propertyRepo->findBy(['owner' => $user]);

        $form = $this->createForm(OwnerCleaningRequestType::class, $cleaningRequest, [
            'properties' => $properties,
        ]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            if (!in_array($cleaningRequest->getProperty(), $properties, true)) {
                throw $this->createAccessDeniedException();
            }

            $this->workflow->rescheduled($cleaningRequest, $this->appUser(), $before);
            $this->addFlash('success', 'Votre demande a été mise à jour.');
            $this->rememberHighlight($request, $cleaningRequest->getId());

            return $this->backToList($request, 'app_owner_requests', recomputePage: true);
        }

        return $this->render('owner/request_edit.html.twig', [
            'form' => $form,
            'cleaningRequest' => $cleaningRequest,
            'back_params' => self::listBackParams($request),
        ]);
    }

    #[Route('/{id}/cancel', name: 'app_owner_request_cancel', methods: ['POST'])]
    public function cancel(CleaningRequest $cleaningRequest, Request $request, EntityManagerInterface $em): Response
    {
        $this->denyAccessUnlessOwner($cleaningRequest);

        if (!$this->isCsrfTokenValid('owner_cancel'.$cleaningRequest->getId(), $request->request->get('_token'))) {
            $this->addFlash('error', 'Token de sécurité invalide.');

            return $this->backToList($request, 'app_owner_requests');
        }

        if (!$this->workflow->can(MissionWorkflow::OWNER_CANCEL, $cleaningRequest, $this->appUser())) {
            $this->addFlash('error', $this->workflow->ownerCancelTooLate($cleaningRequest, $this->appUser())
                ? 'Annulation impossible à moins de 24 h du ménage : contactez DP Services.'
                : 'Cette demande ne peut plus être annulée.');

            return $this->backToList($request, 'app_owner_requests');
        }

        $this->workflow->cancel($cleaningRequest, $this->appUser());
        $this->addFlash('success', 'Votre demande a été annulée.');

        return $this->backToList($request, 'app_owner_requests');
    }

    private function denyAccessUnlessOwner(CleaningRequest $cleaningRequest): void
    {
        $property = $cleaningRequest->getProperty();
        if (!$property || $property->getOwner() !== $this->getUser()) {
            throw $this->createAccessDeniedException();
        }
    }
}
