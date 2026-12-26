<?php

namespace App\Form;

use App\Entity\CleaningService;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\Positive;

class CleaningServiceType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('name', TextType::class, [
                'label' => 'Nom de la prestation',
                'constraints' => [new NotBlank()],
            ])
            ->add('duration', IntegerType::class, [
                'label' => 'Durée (en minutes)',
                'constraints' => [new NotBlank(), new Positive()],
                'attr' => ['min' => 1],
            ])
            // LOT 3 : modèle de checklist, copié dans chaque mission à sa validation.
            ->add('checklistTemplate', TextareaType::class, [
                'label' => 'Modèle de checklist',
                'help' => 'Une tâche par ligne, sous la forme « Pièce : tâche » (exemple : « Cuisine : Plan de travail »). Copié dans chaque mission au moment où elle est validée : le changer ne modifie pas les missions déjà validées. Vide : pas de checklist.',
                'required' => false,
                'attr' => ['rows' => 12, 'maxlength' => 8000, 'placeholder' => "Cuisine : Plan de travail et évier\nCuisine : Sol\nSalle de bain : Douche et robinetterie\nChambre : Changer les draps"],
            ])
        ;
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => CleaningService::class,
        ]);
    }
}
