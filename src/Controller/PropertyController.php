<?php

namespace App\Controller;

use App\Entity\Property;
use App\Form\PropertyType;
use App\Repository\PropertyRepository;
use App\Repository\UserRepository;
use App\Service\ActivityLogService;
use App\Service\Property\AccessCodeCipher;
use App\Service\Property\AccessCodeHeuristic;
use App\Service\Property\PropertyPhotoStorage;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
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

    public function __construct(
        private readonly PropertyPhotoStorage $photos,
        private readonly AccessCodeCipher $cipher,
        private readonly ActivityLogService $journal,
    ) {
    }

    #[Route('', name: 'app_properties')]
    public function index(PropertyRepository $propertyRepository): Response
    {
        return $this->render('property/index.html.twig', [
            // Session 3, point 12 : ordre alphabétique.
            'properties' => $propertyRepository->findBy([], ['name' => 'ASC', 'id' => 'ASC']),
        ]);
    }

    #[Route('/new', name: 'app_property_new')]
    public function new(Request $request, EntityManagerInterface $em, UserRepository $userRepository): Response
    {
        $property = new Property();
        $owners = $userRepository->findByRole('ROLE_OWNER');
        $form = $this->createForm(PropertyType::class, $property, ['owners' => $owners]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid() && $this->storeAccessCodes($form, $property)) {
            $this->handlePhotoUpload($form, $property);

            $em->persist($property);
            $em->flush();
            $this->addFlash('success', 'Logement créé avec succès.');
            $this->warnIfInstructionsLookLikeCode($property);

            return $this->redirectToRoute('app_properties');
        }

        return $this->render('property/new.html.twig', [
            'form' => $form,
            'code_pattern' => AccessCodeHeuristic::PATTERN,
        ]);
    }

    #[Route('/{id}/edit', name: 'app_property_edit')]
    public function edit(Property $property, Request $request, EntityManagerInterface $em, UserRepository $userRepository): Response
    {
        $owners = $userRepository->findByRole('ROLE_OWNER');
        $form = $this->createForm(PropertyType::class, $property, ['owners' => $owners]);
        if (null !== $property->getAccessCodesEncrypted()) {
            // Le formulaire contient les codes en clair : page jamais mise en cache.
            $request->attributes->set(\App\Twig\PropertyAccessExtension::SHOWN_ATTRIBUTE, true);
        }
        if (!$request->isMethod('POST')) {
            try {
                $form->get('accessCodes')->setData($this->cipher->decrypt($property->getAccessCodesEncrypted()));
            } catch (\RuntimeException $e) {
                $this->addFlash('error', $e->getMessage().' Saisissez-les de nouveau pour les remplacer.');
            }
        }
        $before = self::snapshot($property);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid() && $this->storeAccessCodes($form, $property)) {
            $this->handlePhotoUpload($form, $property);

            $em->flush();
            $changes = ActivityLogService::diff($before, self::snapshot($property), self::LABELS);
            if ([] !== $changes) {
                $this->journal->log('Logement modifié', (string) $property->getName(), 'Logement n° '.$property->getId(), $changes);
            }
            $this->addFlash('success', 'Logement modifié avec succès.');
            $this->warnIfInstructionsLookLikeCode($property);

            return $this->redirectToRoute('app_properties');
        }

        return $this->render('property/edit.html.twig', [
            'form' => $form,
            'property' => $property,
            'code_pattern' => AccessCodeHeuristic::PATTERN,
        ]);
    }

    /** Session 3, point 3 : alerte sans blocage quand les consignes (non chiffrées) ressemblent à un code. */
    private function warnIfInstructionsLookLikeCode(Property $property): void
    {
        if (AccessCodeHeuristic::looksLikeCode($property->getInstructions())) {
            $this->addFlash('warning', 'Les consignes contiennent un texte qui ressemble à un code d\'accès. Elles ne sont pas chiffrées : déplacez ce code dans « Codes d\'accès ».');
        }
    }

    /**
     * Partie 2 c : chiffre les codes saisis. Le texte en clair n'est ni journalisé
     * ni gardé dans l'entité. Faux si la clé manque (erreur affichée sur le champ).
     */
    private function storeAccessCodes(FormInterface $form, Property $property): bool
    {
        $plain = (string) $form->get('accessCodes')->getData();
        try {
            $encrypted = $this->cipher->encrypt($plain);
        } catch (\RuntimeException) {
            $form->get('accessCodes')->addError(new FormError('Enregistrement des codes impossible : la clé de chiffrement (ACCESS_CODES_KEY) n\'est pas réglée sur le serveur. Laissez le champ vide ou réglez la clé.'));

            return false;
        }
        if ($encrypted !== $property->getAccessCodesEncrypted() && (null !== $encrypted || null !== $property->getAccessCodesEncrypted())) {
            // Le chiffré change à chaque enregistrement (IV aléatoire) : on compare le clair.
            $old = null;
            try {
                $old = $this->cipher->decrypt($property->getAccessCodesEncrypted());
            } catch (\RuntimeException) {
            }
            if ($old !== (null === $encrypted ? null : trim($plain))) {
                // Jamais la valeur : seulement le fait que les codes ont changé.
                $this->journal->log('Codes d\'accès modifiés', (string) $property->getName(), 'Logement n° '.$property->getId(), [['field' => 'Codes d\'accès', 'old' => null, 'new' => null]]);
            }
            $property->setAccessCodesEncrypted($encrypted);
        }

        return true;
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

    private const LABELS = ['name' => 'Nom', 'city' => 'Ville', 'address' => 'Adresse', 'sector' => 'Secteur', 'owner' => 'Propriétaire', 'color' => 'Couleur', 'photo' => 'Photo', 'instructions' => 'Consignes'];

    /** Partie 2 g : champs suivis du logement (les codes d'accès sont journalisés à part, sans valeur). @return array<string, ?string> */
    private static function snapshot(Property $property): array
    {
        $owner = $property->getOwner();
        $instructions = $property->getInstructions();

        return [
            'name' => $property->getName(),
            'city' => $property->getCity(),
            'address' => $property->getAddress(),
            'sector' => $property->getSector(),
            'owner' => $owner ? trim($owner->getFirstname().' '.$owner->getLastname()) : null,
            'color' => $property->getColor(),
            'photo' => null === $property->getPhoto() ? 'aucune' : 'présente',
            // Session 3, point 3 : empreinte seulement ; le libellé « Consignes » est masqué par ActivityLogService.
            'instructions' => null === $instructions || '' === trim($instructions) ? null : hash('sha256', $instructions),
        ];
    }
}
