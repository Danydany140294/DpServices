<?php

namespace App\Form\Extension;

use Symfony\Component\Form\AbstractTypeExtension;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Session 3, point 30 : les libellés, aides et choix des formulaires sont écrits
 * directement en français. Sans cela, chacun passait par le traducteur (domaine
 * « messages », sans fichier) et la barre Symfony les signalait comme manquants.
 * Les messages d'erreur de validation gardent leur propre domaine (« validators »).
 */
final class FrenchLabelsExtension extends AbstractTypeExtension
{
    public static function getExtendedTypes(): iterable
    {
        return [FormType::class];
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefault('translation_domain', false);
    }
}
