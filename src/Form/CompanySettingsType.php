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
            // Partie 2 a : imprimées sur chaque devis, copiées à sa création.
            ->add('quoteConditions', \Symfony\Component\Form\Extension\Core\Type\TextareaType::class, [
                'label' => 'Conditions imprimées sur les devis',
                'required' => false,
                'attr' => ['rows' => 4, 'maxlength' => 3000],
                'help' => 'Par exemple vos modalités de paiement ou d’annulation. Laissez vide pour ne rien imprimer. Un devis déjà fait garde les conditions du jour de sa création.',
            ])
            ->add('emailSignature', TextType::class, ['label' => 'Signature des e-mails'])
            // Partie 3 : marge entre deux missions d'un même agent (conflits et agent proposé).
            ->add('tempsTrajetMinutes', IntegerType::class, [
                'label' => 'Temps de trajet entre deux missions (minutes)',
                'attr' => ['min' => 0, 'max' => 240, 'inputmode' => 'numeric'],
                'help' => '0 : seules les missions qui se recouvrent sont signalées. Exemple : 20 signale aussi deux missions séparées de moins de 20 minutes.',
            ])
            // Session 4, point B5.
            ->add('defaultService', \Symfony\Bridge\Doctrine\Form\Type\EntityType::class, [
                'class' => \App\Entity\CleaningService::class,
                'choice_label' => 'name',
                'required' => false,
                'placeholder' => '— Aucune —',
                'help' => 'Si aucune n\'est choisie : la prestation nommée « Ménage Standard  T1/T2 » si elle existe ; sinon les nouveaux événements attendent dans l\'état de la synchronisation.',
                'label' => 'Prestation par défaut des missions venues de Google Agenda',
                'query_builder' => fn (\App\Repository\CleaningServiceRepository $r) => $r->createQueryBuilder('s')->orderBy('s.name', 'ASC'),
            ])
            // Session 4, point A1 : désactivé par défaut.
            ->add('monthlyReportAutoSend', \Symfony\Component\Form\Extension\Core\Type\CheckboxType::class, [
                'label' => 'Envoyer automatiquement le rapport du mois précédent à chaque propriétaire, le 1er du mois',
                'required' => false,
            ])
            // Session 4, point A2 : désactivé par défaut.
            ->add('quoteReminderEnabled', \Symfony\Component\Form\Extension\Core\Type\CheckboxType::class, [
                'label' => 'Relancer automatiquement par e-mail les devis envoyés sans réponse (professionnels uniquement)',
                'required' => false,
            ])
            ->add('quoteReminderFirstDays', IntegerType::class, ['label' => 'Première relance, jours après l\'envoi du devis'])
            ->add('quoteReminderSecondDays', IntegerType::class, ['label' => 'Seconde et dernière relance, jours après l\'envoi du devis'])
            // LOT 3 : désactivé par défaut.
            ->add('vitrineEmailAdmins', \Symfony\Component\Form\Extension\Core\Type\CheckboxType::class, [
                'label' => 'Recevoir un e-mail à chaque demande de la vitrine (en plus de la notification)',
                'required' => false,
                'help' => 'Envoyé à chaque administrateur actif. Le message contient seulement le code postal et un lien vers la demande.',
            ])
            ->add('vitrinePurgeEnabled', \Symfony\Component\Form\Extension\Core\Type\CheckboxType::class, [
                'label' => 'Effacer les demandes de la vitrine sans suite, 12 mois après le dernier échange',
                'required' => false,
                'help' => 'Une demande devenue « Client » n’est jamais effacée. Simulation possible : php bin/console app:vitrine:purger-demandes. Quand la case est cochée, la durée est indiquée sur la page Confidentialité de la vitrine.',
            ])
            ->add('missionPhotoPurgeEnabled', \Symfony\Component\Form\Extension\Core\Type\CheckboxType::class, [
                'label' => 'Effacer les photos de fin de ménage 90 jours après la validation de la fin',
                'help' => 'Fichier et ligne en base. Les photos d\'une mission avec un problème encore ouvert sont gardées.',
                'required' => false,
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => CompanySettings::class]);
    }
}
