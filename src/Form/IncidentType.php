<?php

namespace App\Form;

use App\Entity\Incident;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\File;

class IncidentType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('type', ChoiceType::class, ['label' => 'Type de problème', 'choices' => array_flip(Incident::TYPES)])
            ->add('description', TextareaType::class, ['label' => 'Description', 'attr' => ['rows' => 4, 'maxlength' => 2000]])
            ->add('photoFile', FileType::class, [
                'label' => 'Photo (facultatif)',
                'mapped' => false,
                'required' => false,
                'attr' => ['accept' => 'image/jpeg,image/png,image/webp', 'capture' => 'environment'],
                'constraints' => [new File(
                    maxSize: '4M', // sous la limite PHP de production (upload_max_filesize = 5M)
                    mimeTypes: array_keys(\App\Service\Incident\IncidentPhotoStorage::ALLOWED),
                    extensions: ['jpg', 'jpeg', 'png', 'webp'],
                    mimeTypesMessage: 'Merci de déposer une image (JPEG, PNG ou WebP).',
                )],
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => Incident::class]);
    }
}
