<?php

namespace App\Form;

use App\Entity\User;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\EmailType;
use Symfony\Component\Form\Extension\Core\Type\TelType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\Email;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;

class UserType extends AbstractType
{
    public function __construct(private readonly \App\Service\Sector\SecteurChoix $secteurs)
    {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('firstname', TextType::class, [
                'label' => 'Prénom',
                'constraints' => [new NotBlank(), new Length(min: 2)],
            ])
            ->add('lastname', TextType::class, [
                'label' => 'Nom',
                'constraints' => [new NotBlank(), new Length(min: 2)],
            ])
            ->add('email', EmailType::class, [
                'label' => 'Email',
                'constraints' => [new NotBlank(), new Email()],
            ])
            ->add('phone', TelType::class, [
                'label' => 'Téléphone',
                'required' => false,
            ])
            ->add('sector', ChoiceType::class, [
                'label' => 'Secteur',
                'required' => false,
                'placeholder' => 'Choisir un secteur',
                'choices' => $this->secteurs->choix($builder->getData()?->getSector()),
            ])
        ;
        // Décision 7 / B17 : l'admin ne choisit ni ne change jamais un mot de passe ;
        // le titulaire le définit via le lien envoyé (bouton « Renvoyer le lien »).
        // B18 : le rôle d'un administrateur n'est pas modifiable par ce formulaire.
        if (!$options['edit_roles']) {
            return;
        }
        $builder
            ->add('roles', ChoiceType::class, [
                'label' => 'Rôle',
                'choices' => [
                    'Propriétaire' => 'ROLE_OWNER',
                    'Agent' => 'ROLE_CLEANER',
                ],
                'multiple' => true,
                'expanded' => false,
            ])
        ;
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => User::class,
            'is_new' => true,
            'edit_roles' => true,
        ]);
    }
}
