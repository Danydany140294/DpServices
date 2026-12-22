<?php

namespace App\Controller;

use App\Entity\User;
use App\Service\Privacy\PersonalDataService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Partie 2 h : données personnelles d'une personne (admin seulement). */
#[Route('/admin/users/{id}/donnees')]
#[IsGranted('ROLE_ADMIN')]
class PersonalDataController extends AbstractController
{
    use CsrfGuardTrait;

    #[Route('', name: 'app_personal_data', methods: ['GET'])]
    public function show(User $user, PersonalDataService $privacy): Response
    {
        $actor = $this->getUser();

        return $this->render('personal_data/show.html.twig', [
            'user' => $user,
            'refusal' => $privacy->refusal($user, $actor instanceof User ? $actor : null),
        ]);
    }

    #[Route('/export', name: 'app_personal_data_export', methods: ['POST'])]
    public function export(User $user, Request $request, PersonalDataService $privacy): Response
    {
        $this->denyUnlessCsrf('personal_export'.$user->getId(), $request);
        $response = new JsonResponse($privacy->export($user));
        $response->setEncodingOptions(\JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
        $response->headers->set('Content-Disposition', $response->headers->makeDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, sprintf('donnees-utilisateur-%d.json', $user->getId())));
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    /** Double confirmation : case cochée ET e-mail exact retapé, plus le jeton CSRF. */
    #[Route('/anonymiser', name: 'app_personal_data_anonymize', methods: ['POST'])]
    public function anonymize(User $user, Request $request, PersonalDataService $privacy): Response
    {
        $this->denyUnlessCsrf('personal_anonymize'.$user->getId(), $request);
        $actor = $this->getUser();
        $actor = $actor instanceof User ? $actor : null;

        if (null !== ($why = $privacy->refusal($user, $actor))) {
            $this->addFlash('error', $why);
        } elseif ('1' !== $request->request->getString('confirm')) {
            $this->addFlash('error', 'Cochez la case de confirmation.');
        } elseif (0 !== strcasecmp(trim($request->request->getString('email_confirm')), (string) $user->getEmail())) {
            $this->addFlash('error', 'L\'adresse e-mail retapée ne correspond pas. Rien n\'a été modifié.');
        } else {
            $privacy->anonymize($user, $actor);
            $this->addFlash('success', 'Les données personnelles de ce compte ont été anonymisées.');

            return $this->redirectToRoute('app_users');
        }

        return $this->redirectToRoute('app_personal_data', ['id' => $user->getId()]);
    }
}
