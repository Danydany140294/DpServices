<?php

namespace App\Controller;

use App\Entity\Property;
use App\Form\PropertyType;
use App\Repository\PropertyRepository;
use App\Repository\UserRepository;
use App\Service\Property\PropertyPhotoStorage;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\File\Exception\FileException;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/admin/properties')]
#[IsGranted('ROLE_ADMIN')]
class PropertyController extends AbstractController
{
    use CsrfGuardTrait;

    public function __construct(private readonly PropertyPhotoStorage $photos)
    {
    }

    #[Route('', name: 'app_properties')]
    public function index(PropertyRepository $propertyRepository): Response
    {
        return $this->render('property/index.html.twig', [
            'properties' => $propertyRepository->findAll(),
        ]);
    }

    #[Route('/new', name: 'app_property_new')]
    public function new(Request $request, EntityManagerInterface $em, UserRepository $userRepository): Response
    {
        $property = new Property();
        $owners = $userRepository->findByRole('ROLE_OWNER');
        $form = $this->createForm(PropertyType::class, $property, ['owners' => $owners]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $this->handlePhotoUpload($form, $property);

            $em->persist($property);
            $em->flush();
            $this->addFlash('success', 'Logement créé avec succès.');
            return $this->redirectToRoute('app_properties');
        }

        return $this->render('property/new.html.twig', [
            'form' => $form,
        ]);
    }

    #[Route('/{id}/edit', name: 'app_property_edit')]
    public function edit(Property $property, Request $request, EntityManagerInterface $em, UserRepository $userRepository): Response
    {
        $owners = $userRepository->findByRole('ROLE_OWNER');
        $form = $this->createForm(PropertyType::class, $property, ['owners' => $owners]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $this->handlePhotoUpload($form, $property);

            $em->flush();
            $this->addFlash('success', 'Logement modifié avec succès.');
            return $this->redirectToRoute('app_properties');
        }

        return $this->render('property/edit.html.twig', [
            'form' => $form,
            'property' => $property,
        ]);
    }

    #[Route('/{id}/delete', name: 'app_property_delete', methods: ['POST'])]
    public function delete(Property $property, Request $request, EntityManagerInterface $em): Response
    {
        $this->denyUnlessCsrf('delete_property'.$property->getId(), $request);
        $used = (int) $em->createQuery('SELECT COUNT(r.id) FROM App\Entity\CleaningRequest r WHERE r.property = :p')
            ->setParameter('p', $property)->getSingleScalarResult();
        if ($used > 0) {
            $this->addFlash('error', sprintf('Suppression impossible : ce logement a %d demande(s) de ménage dans son historique.', $used));

            return $this->redirectToRoute('app_properties');
        }
        $photo = $property->getPhoto();
        $em->remove($property);
        $em->flush();
        $this->photos->remove($photo);
        $this->addFlash('success', 'Logement supprimé.');
        return $this->redirectToRoute('app_properties');
    }

    /**
     * Photo (champ non mappé « photoFile ») : contrôlée par PropertyType
     * (type réel, extension, taille), enregistrée sous un nom aléatoire par
     * PropertyPhotoStorage ; l'ancienne photo est supprimée une fois la nouvelle en place.
     * Sans fichier envoyé, la photo existante est conservée.
     */
    private function handlePhotoUpload(FormInterface $form, Property $property): void
    {
        /** @var UploadedFile|null $photoFile */
        $photoFile = $form->get('photoFile')->getData();
        if (!$photoFile) {
            return;
        }

        try {
            $newFilename = $this->photos->store($photoFile);
        } catch (FileException|\InvalidArgumentException) {
            $this->addFlash('error', 'La photo n\'a pas pu être enregistrée.');

            return;
        }

        $this->photos->remove($property->getPhoto());
        $property->setPhoto($newFilename);
    }
}
