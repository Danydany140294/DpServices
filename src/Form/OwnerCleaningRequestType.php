<?php

namespace App\Form;

use App\Entity\CleaningRequest;
use App\Entity\CleaningService;
use App\Entity\Property;
use App\Service\Time\LocalTime;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\DateType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TimeType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\Callback;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Formulaire de demande côté propriétaire.
 * Contrairement à CleaningRequestType (admin), pas de champ
 * "assignedCleaner" — l'assignation d'un agent reste une action admin.
 * Le choix du logement est restreint aux logements du propriétaire connecté.
 */
class OwnerCleaningRequestType extends AbstractType
{
    public function __construct(private readonly LocalTime $time)
    {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('property', EntityType::class, [
                'class' => Property::class,
                'label' => 'Logement',
                'choice_label' => fn (Property $p) => $p->getName().' — '.$p->getCity(),
                'choices' => $options['properties'],
                // LOT 5, choix 5.4 A : logements en cartes avec photo (boutons radio) dans la nouvelle demande.
                'expanded' => $options['cartes'],
                'constraints' => [new NotBlank()],
            ])
            ->add('service', EntityType::class, [
                'class' => CleaningService::class,
                'label' => 'Prestation',
                'choice_label' => fn (CleaningService $s) => $s->getName().' ('.$s->getDuration().' min)',
                'constraints' => [new NotBlank()],
            ])
            ->add('scheduledDate', DateType::class, [
                // Pas de demande dans le passé (validation serveur).
                'label' => 'Date souhaitée',
                'widget' => 'single_text',
                'constraints' => [
                    new NotBlank(),
                    // Lot 2 : « passé » se juge à la date du jour du logement choisi (fuseau de son secteur).
                    new Callback(function (mixed $date, ExecutionContextInterface $context): void {
                        $form = $context->getRoot();
                        $property = $form instanceof \Symfony\Component\Form\FormInterface && $form->has('property') ? $form->get('property')->getData() : null;
                        if ($date instanceof \DateTimeInterface && $this->time->isPastDayForProperty($date, $property instanceof Property ? $property : null)) {
                            $context->addViolation('La date ne peut pas être dans le passé.');
                        }
                    }),
                ],
            ])
            ->add('scheduledTime', TimeType::class, [
                'label' => 'Heure souhaitée',
                'widget' => 'single_text',
                'constraints' => [new NotBlank()],
            ])
            ->add('comment', TextareaType::class, [
                'label' => 'Commentaire (optionnel)',
                'required' => false,
            ])
        ;
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => CleaningRequest::class,
            'properties' => [],
            'cartes' => false,
        ]);
    }
}
