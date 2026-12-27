<?php

namespace App\Form;

use App\Entity\Lead;
use App\Entity\LeadCategory;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\DateType;
use Symfony\Component\Form\Extension\Core\Type\EmailType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\NumberType;
use Symfony\Component\Form\Extension\Core\Type\TelType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\Extension\Core\Type\UrlType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\NotBlank;

class LeadType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('companyName', TextType::class, [
                'label' => 'Nom de l\'entreprise',
                'constraints' => [new NotBlank()],
            ])
            ->add('contactName', TextType::class, [
                'label' => 'Nom du contact',
                'required' => false,
            ])
            ->add('phone', TelType::class, [
                'label' => 'Téléphone',
                'required' => false,
            ])
            ->add('email', EmailType::class, [
                'label' => 'Email',
                'required' => false,
            ])
            ->add('city', TextType::class, [
                'label' => 'Ville',
                'constraints' => [new NotBlank()],
            ])
            ->add('website', UrlType::class, [
                'label' => 'Site web',
                'required' => false,
                'default_protocol' => 'https',
            ])
            ->add('googleRating', NumberType::class, [
                'label' => 'Note Google',
                'required' => false,
                'scale' => 1,
            ])
            ->add('googleReviews', IntegerType::class, [
                'label' => 'Nombre d\'avis Google',
                'required' => false,
            ])
            ->add('hasAirbnb', CheckboxType::class, [
                'label' => 'Présence sur Airbnb',
                'required' => false,
            ])
            ->add('category', EntityType::class, [
                'class' => LeadCategory::class,
                'label' => 'Catégorie',
                'choice_label' => 'name',
                'choices' => $options['categories'],
                'required' => false,
                'placeholder' => 'Choisir une catégorie',
            ])
            ->add('prospectType', ChoiceType::class, [
                'label' => 'Type de prospect',
                'help' => 'La prospection (e-mail, SMS) n\'est possible qu\'envers un professionnel.',
                'choices' => [
                    'Inconnu' => Lead::TYPE_UNKNOWN,
                    'Professionnel (entreprise)' => Lead::TYPE_PROFESSIONAL,
                    'Particulier' => Lead::TYPE_INDIVIDUAL,
                ],
            ])
            ->add('status', ChoiceType::class, [
                'label' => 'Statut',
                'choices' => [
                    'Nouveau' => 'NEW',
                    'Contacté' => 'CONTACTED',
                    'En discussion' => 'DISCUSSION',
                    'Devis envoyé' => 'QUOTE_SENT',
                    'Client' => 'CLIENT',
                    'Perdu' => 'LOST',
                    'Hors zone (jamais prospecté)' => 'OUT_OF_AREA',
                    'À relancer' => 'TO_FOLLOW_UP',
                ],
            ])
            // SUITE B2 : raison obligatoire quand le prospect passe « Perdu » (contrôlée plus bas).
            ->add('lostReason', TextType::class, [
                'label' => 'Raison de la perte (si « Perdu »)',
                'required' => false,
            ])
            ->add('notes', TextareaType::class, [
                'label' => 'Notes',
                'required' => false,
                'attr' => ['rows' => 4],
            ])
            ->add('nextFollowUp', DateType::class, [
                'label' => 'Prochaine relance',
                'required' => false,
                'widget' => 'single_text',
            ])
            ->add('nextAction', TextType::class, [
                'label' => 'Prochaine action',
                'required' => false,
                'attr' => ['placeholder' => 'Rappeler, envoyer un devis…'],
            ])
        ;

        // Passage à « Perdu » : une raison est demandée (un prospect déjà perdu peut être modifié sans la retaper).
        $avant = null;
        $builder->addEventListener(FormEvents::PRE_SUBMIT, static function (FormEvent $e) use (&$avant): void {
            $lead = $e->getForm()->getData();
            $avant = $lead instanceof Lead ? $lead->getStatus() : null;
        });
        $builder->addEventListener(FormEvents::POST_SUBMIT, static function (FormEvent $e) use (&$avant): void {
            $lead = $e->getData();
            if ($lead instanceof Lead && 'LOST' === $lead->getStatus() && 'LOST' !== $avant && null === $lead->getLostReason()) {
                $e->getForm()->get('lostReason')->addError(new FormError('Indiquez pourquoi ce prospect est perdu.'));
            }
        });
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => Lead::class,
            'categories' => [],
        ]);
    }
}
