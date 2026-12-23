<?php

namespace App\Form;

use App\Entity\CompanySettings;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\EmailType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

class CompanySettingsType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('name', TextType::class, ['label' => 'Nom de l\'entreprise'])
            ->add('phone', TextType::class, ['label' => 'Téléphone', 'required' => false])
            ->add('email', EmailType::class, ['label' => 'E-mail de contact (affiché, et adresse de réponse des e-mails)', 'required' => false])
            ->add('address', TextType::class, ['label' => 'Adresse', 'required' => false])
            ->add('siret', TextType::class, ['label' => 'SIREN / SIRET', 'required' => false])
            ->add('tagline', TextType::class, ['label' => 'Accroche (en-tête du devis)', 'required' => false])
            ->add('vatMention', TextType::class, ['label' => 'Mention TVA du devis', 'required' => false])
            ->add('quoteValidityDays', IntegerType::class, ['label' => 'Validité des devis (jours)'])
            ->add('emailSignature', TextType::class, ['label' => 'Signature des e-mails'])
            // Session 4, point A1 : désactivé par défaut.
            ->add('monthlyReportAutoSend', \Symfony\Component\Form\Extension\Core\Type\CheckboxType::class, [
                'label' => 'Envoyer automatiquement le rapport du mois précédent à chaque propriétaire, le 1er du mois',
                'required' => false,
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => CompanySettings::class]);
    }
}
