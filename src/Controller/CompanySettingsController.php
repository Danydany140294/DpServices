<?php

namespace App\Controller;

use App\Form\CompanySettingsType;
use App\Service\ActivityLogService;
use App\Service\Company\CompanySettingsProvider;
use App\Service\Site\AmbiancePhotos;
use App\Service\Site\SitePhotoLibrary;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Partie 2 a : coordonnées de l'entreprise (devis PDF, e-mails). Lot 2 : photos du site. */
#[IsGranted('ROLE_ADMIN')]
class CompanySettingsController extends AbstractController
{
    use CsrfGuardTrait;

    private const PHOTO_MAX_OCTETS = 10 * 1024 * 1024;

    #[Route('/admin/parametres', name: 'app_company_settings', methods: ['GET', 'POST'])]
    public function edit(Request $request, CompanySettingsProvider $provider, SitePhotoLibrary $photos): Response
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

        return $this->render('company_settings/edit.html.twig', [
            'form' => $form, 'settings' => $settings,
            'photos' => $photos->all(), 'photos_max' => SitePhotoLibrary::MAX_PHOTOS, 'points' => AmbiancePhotos::POINT_LIBELLES,
        ], new Response(null, $form->isSubmitted() ? 422 : 200));
    }

    /** Lot 2 : ajoute une photo d'ambiance (connexion, états vides, erreurs). Page publique : accord obligatoire. */
    #[Route('/admin/parametres/photos', name: 'app_company_settings_photo_add', methods: ['POST'])]
    public function addPhoto(Request $request, SitePhotoLibrary $photos, ActivityLogService $journal): Response
    {
        $this->denyUnlessCsrf('site_photo_add', $request);
        $file = $request->files->get('photo');
        if (!$file instanceof UploadedFile || !$file->isValid()) {
            $this->addFlash('error', 'Choisissez une photo à ajouter.');
        } elseif ('1' !== $request->request->get('accord')) {
            $this->addFlash('error', 'Cochez la case : la photo doit avoir l\'accord du propriétaire du logement et des personnes visibles.');
        } elseif ($file->getSize() > self::PHOTO_MAX_OCTETS) {
            $this->addFlash('error', 'Photo trop lourde (10 Mo au maximum).');
        } else {
            try {
                $photos->store($file, (string) $request->request->get('point', 'centre'));
                $journal->log('Photo du site ajoutée', 'Photo d\'ambiance ajoutée (connexion, états vides, pages d\'erreur), avec l\'accord déclaré du propriétaire.');
                $this->addFlash('success', 'Photo ajoutée. Elle est allégée et ses informations cachées (lieu, appareil, date) sont retirées.');
            } catch (\InvalidArgumentException $e) {
                $this->addFlash('error', $e->getMessage());
            }
        }

        return $this->redirectToRoute('app_company_settings', ['_fragment' => 'photos-du-site']);
    }

    #[Route('/admin/parametres/photos/{nom}/retirer', name: 'app_company_settings_photo_remove', requirements: ['nom' => '[a-f0-9]{32}'], methods: ['POST'])]
    public function removePhoto(string $nom, Request $request, SitePhotoLibrary $photos, ActivityLogService $journal): Response
    {
        $this->denyUnlessCsrf('site_photo_remove'.$nom, $request);
        $photos->remove($nom);
        $journal->log('Photo du site retirée', 'Photo d\'ambiance retirée.');
        $this->addFlash('success', 'Photo retirée.');

        return $this->redirectToRoute('app_company_settings', ['_fragment' => 'photos-du-site']);
    }
}
