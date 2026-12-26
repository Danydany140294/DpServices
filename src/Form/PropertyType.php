<?php

namespace App\Form;

use App\Entity\Property;
use App\Entity\User;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\File;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;

class PropertyType extends AbstractType
{
    public function __construct(private readonly \App\Service\Sector\SecteurChoix $secteurs)
    {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('name', TextType::class, [
                'label' => 'Nom du logement',
                'constraints' => [new NotBlank()],
            ])
            ->add('city', TextType::class, [
                'label' => 'Ville',
                'constraints' => [new NotBlank()],
            ])
            // Session 3, point 1 : adresse complète, montrée à l'agent avec le lien Itinéraire.
            ->add('address', TextType::class, [
                'label' => 'Adresse',
                'required' => false,
                'help' => 'Numéro, rue, code postal et ville : l\'agent la voit avec le lien Itinéraire.',
                'attr' => ['maxlength' => 255, 'autocomplete' => 'off', 'placeholder' => '12 rue des Lilas, 34000 Montpellier'],
                'constraints' => [new Length(max: 255)],
            ])
            ->add('color', ChoiceType::class, [
                'label' => 'Couleur',
                'expanded' => true,
                'multiple' => false,
                'constraints' => [new NotBlank()],
                // Palette figée sur les 11 couleurs officielles d'événement
                // Google Calendar (colorId 1 à 11), pour garantir une
                // correspondance exacte avec l'event poussé dans Google
                // Agenda (voir GoogleCalendarService::resolveGoogleColorId).
                'choices' => [
                    'Lavande' => '#7986cb',
                    'Sauge' => '#33b679',
                    'Raisin' => '#8e24aa',
                    'Flamant' => '#e67c73',
                    'Banane' => '#f6bf26',
                    'Mandarine' => '#f4511e',
                    'Paon' => '#039be5',
                    'Graphite' => '#616161',
                    'Myrtille' => '#3f51b5',
                    'Basilic' => '#0b8043',
                    'Tomate' => '#d50000',
                ],
                'choice_attr' => function (?string $choiceValue) {
                    return null !== $choiceValue ? ['data-color' => $choiceValue] : [];
                },
            ])
            ->add('sector', ChoiceType::class, [
                'label' => 'Secteur',
                'required' => false,
                'placeholder' => 'Choisir un secteur',
                'choices' => $this->secteurs->choix($builder->getData()?->getSector()),
            ])
            ->add('owner', EntityType::class, [
                'class' => User::class,
                'label' => 'Propriétaire',
                'choice_label' => fn (User $user) => $user->getFirstname().' '.$user->getLastname(),
                'choices' => $options['owners'],
            ])
            ->add('instructions', TextareaType::class, [
                'label' => 'Consignes (stationnement, linge, poubelles…)',
                'required' => false,
                'attr' => ['rows' => 3, 'maxlength' => 2000],
            ])
            // LOT 3 : tâches propres à ce logement (ajoutées au modèle de la prestation) et équipements.
            ->add('checklistExtra', TextareaType::class, [
                'label' => 'Tâches en plus pour ce logement',
                'help' => 'Une tâche par ligne, sous la forme « Pièce : tâche ». Exemple : « Terrasse : Balayer ». Ajoutées à la checklist de la prestation.',
                'required' => false,
                'attr' => ['rows' => 3, 'maxlength' => 4000],
            ])
            ->add('equipment', TextareaType::class, [
                'label' => 'Équipements sur place',
                'help' => 'Un par ligne (aspirateur, lave-linge, produits fournis…). Jamais de mot de passe ni de code ici : ils vont dans « Codes d\'accès ».',
                'required' => false,
                'attr' => ['rows' => 3, 'maxlength' => 2000],
            ])
            // Partie 2 c : NON mappé ; chiffré par le contrôleur, jamais stocké en clair.
            ->add('accessCodes', TextareaType::class, [
                'label' => 'Codes d\'accès (digicode, boîte à clés, alarme, Wi-Fi)',
                'help' => 'Chiffrés en base. Visibles par l\'admin, le propriétaire, et l\'agent seulement le jour de sa mission.',
                'mapped' => false,
                'required' => false,
                'attr' => ['rows' => 2, 'maxlength' => 1000, 'autocomplete' => 'off'],
                'constraints' => [new Length(max: 1000)],
            ])
            // Champ NON mappé à l'entité : Property::$photo est une chaîne
            // (nom du fichier stocké), pas un objet fichier. On récupère
            // l'UploadedFile dans le contrôleur via $form->get('photoFile')->getData(),
            // puis on fait nous-mêmes $property->setPhoto($nomGenere).
            ->add('photoFile', FileType::class, [
                'label' => 'Photo du logement',
                'mapped' => false,
                'required' => false,
                'constraints' => [
                    new File(
                        maxSize: '4M',
                        mimeTypes: ['image/jpeg', 'image/png', 'image/webp'],
                        extensions: ['jpg', 'jpeg', 'png', 'webp'],
                        mimeTypesMessage: 'Merci de déposer une image valide (JPEG, PNG ou WebP).',
                    ),
                ],
            ])
        ;
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => Property::class,
            'owners' => [],
        ]);
    }
}
