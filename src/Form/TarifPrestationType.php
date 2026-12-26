<?php

namespace App\Form;

use App\Entity\TarifPrestation;
use App\Service\Tarif\TarifCatalog;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\NumberType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints as Assert;

/** Partie 3 : un tarif du catalogue des devis, modifiable par l'admin. */
class TarifPrestationType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('nom', TextType::class, [
                'label' => 'Nom du tarif',
                'empty_data' => '',
                'attr' => ['maxlength' => 100],
                'constraints' => [new Assert\NotBlank(), new Assert\Length(max: 100)],
            ])
            ->add('categorie', ChoiceType::class, [
                'label' => 'Catégorie',
                'choices' => array_flip(TarifCatalog::CATEGORIES),
            ])
            ->add('prix', NumberType::class, [
                'label' => 'Prix (€)',
                'empty_data' => '0',
                'scale' => 2,
                'html5' => true,
                'attr' => ['min' => 0, 'max' => 10000, 'step' => '0.01', 'inputmode' => 'decimal'],
                'help' => 'Pour « à partir de », indiquez le prix de départ. Ignoré si « sur devis » est coché.',
                'constraints' => [new Assert\NotBlank(), new Assert\Range(min: 0, max: 10000)],
            ])
            ->add('unite', TextType::class, [
                'label' => 'Unité',
                'empty_data' => '',
                'attr' => ['maxlength' => 30, 'placeholder' => 'par prestation'],
                'constraints' => [new Assert\NotBlank(), new Assert\Length(max: 30)],
            ])
            ->add('surface_min', IntegerType::class, [
                'label' => 'Surface minimale (m²)',
                'required' => false,
                'attr' => ['min' => 0, 'max' => 2000, 'inputmode' => 'numeric'],
                'constraints' => [new Assert\Range(min: 0, max: 2000)],
            ])
            ->add('surface_max', IntegerType::class, [
                'label' => 'Surface maximale (m²)',
                'required' => false,
                'attr' => ['min' => 0, 'max' => 2000, 'inputmode' => 'numeric'],
                'help' => 'Vide : sans limite.',
                'constraints' => [new Assert\Range(min: 0, max: 2000)],
            ])
            ->add('sur_devis', CheckboxType::class, [
                'label' => 'Sur devis (prix fixé au cas par cas, jamais ajouté automatiquement)',
                'required' => false,
            ])
            ->add('description', TextareaType::class, [
                'label' => 'Précision affichée sur le devis',
                'required' => false,
                'attr' => ['rows' => 3, 'maxlength' => 500],
                'constraints' => [new Assert\Length(max: 500)],
            ])
            ->add('actif', CheckboxType::class, [
                'label' => 'Proposé dans les nouveaux devis',
                'required' => false,
            ])
        ;
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => TarifPrestation::class]);
    }
}
