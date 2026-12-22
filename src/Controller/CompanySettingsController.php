<?php

namespace App\Controller;

use App\Form\CompanySettingsType;
use App\Service\Company\CompanySettingsProvider;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Partie 2 a : coordonnées de l'entreprise (devis PDF, e-mails). */
#[IsGranted('ROLE_ADMIN')]
class CompanySettingsController extends AbstractController
{
    #[Route('/admin/parametres', name: 'app_company_settings', methods: ['GET', 'POST'])]
    public function edit(Request $request, CompanySettingsProvider $provider): Response
    {
        $settings = $provider->get();
        $before = $settings->toArray();
        $form = $this->createForm(CompanySettingsType::class, $settings);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $provider->save($settings, $before);
            $this->addFlash('success', 'Paramètres enregistrés. Ils s\'appliquent aux prochains devis et e-mails.');

            return $this->redirectToRoute('app_company_settings');
        }

        return $this->render('company_settings/edit.html.twig', ['form' => $form, 'settings' => $settings],
            new Response(null, $form->isSubmitted() ? 422 : 200));
    }
}
