<?php

namespace App\Form;

use App\Entity\Sector;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/** Lot 2 : un secteur et son fuseau horaire. Le nom ne change plus une fois créé (il est écrit dans les logements et les agents). */
class SectorType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        if ($options['with_name']) {
            $builder->add('name', TextType::class, [
                'label' => 'Nom du secteur',
                'help' => 'Écrit comme dans le champ « Secteur » des logements et des agents (majuscules et accents ignorés).',
                'attr' => ['maxlength' => 80, 'autocomplete' => 'off'],
            ]);
        }
        $builder->add('timezone', ChoiceType::class, [
            'label' => 'Fuseau horaire',
            'choices' => array_flip(Sector::TIMEZONES),
            'help' => 'Sert à « aujourd\'hui », aux codes d\'accès du jour et au délai d\'annulation des logements de ce secteur.',
        ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => Sector::class, 'with_name' => true]);
        $resolver->setAllowedTypes('with_name', 'bool');
    }
}
