<?php

namespace App\Form;

use App\Entity\CleaningRequest;
use App\Entity\CleaningService;
use App\Entity\Property;
use App\Entity\User;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\DateType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TimeType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\NotBlank;

class CleaningRequestType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('property', EntityType::class, [
                'class' => Property::class,
                'label' => 'Logement',
                'choice_label' => fn (Property $p) => $p->getName().' — '.$p->getCity(),
                'constraints' => [new NotBlank()],
            ])
            ->add('service', EntityType::class, [
                'class' => CleaningService::class,
                'label' => 'Prestation',
                'choice_label' => fn (CleaningService $s) => $s->getLibelleDuree(),
                'constraints' => [new NotBlank()],
            ])
            ->add('scheduledDate', DateType::class, [
                'label' => 'Date',
                'widget' => 'single_text',
                'constraints' => [new NotBlank()],
            ])
            ->add('scheduledTime', TimeType::class, [
                'label' => 'Heure',
                'widget' => 'single_text',
                'constraints' => [new NotBlank()],
            ])
            // Partie 3 : durée de cette seule mission (obligatoire si la prestation n'a pas de durée fixe).
            ->add('dureeMinutes', IntegerType::class, [
                'label' => 'Durée de cette mission (minutes)',
                'required' => false,
                'attr' => ['min' => 15, 'max' => 720, 'step' => 15, 'inputmode' => 'numeric'],
                'help' => 'Vide : durée prévue de la prestation. Obligatoire pour « plus de 90 m² » et « ménage approfondi ».',
            ])
            ->add('comment', TextareaType::class, [
                'label' => 'Commentaire',
                'required' => false,
            ])
            ->add('assignedCleaner', EntityType::class, [
                'class' => User::class,
                'label' => 'Agent',
                'choice_label' => fn (User $u) => $u->getFirstname().' '.$u->getLastname(),
                'choices' => $options['cleaners'],
                'required' => false,
                'placeholder' => 'Non assignée',
            ])
            // LOT 3 : case réservée à l'admin (absente du formulaire du propriétaire).
            ->add('urgent', CheckboxType::class, [
                'label' => 'Mission urgente',
                'required' => false,
                'help' => 'Badge « Urgent » et place en haut de la journée de l\'agent.',
            ])
        ;

        $builder->addEventListener(FormEvents::POST_SUBMIT, static function (FormEvent $event): void {
            $mission = $event->getData();
            if ($mission instanceof CleaningRequest && true === $mission->getService()?->isDureeAFixer() && null === $mission->getDureeMinutes()) {
                $event->getForm()->get('dureeMinutes')->addError(new FormError('Cette prestation n’a pas de durée fixe : indiquez la durée de la mission.'));
            }
        });
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => CleaningRequest::class,
            'cleaners' => [],
        ]);
    }
}
