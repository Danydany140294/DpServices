<?php

namespace App\Service\Site;

/**
 * Photos d'AMBIANCE libres de droits (Licence Unsplash), rangées dans public/images/ambiance/sud
 * et listées dans public/images/ambiance/CREDITS.md. Elles sont affichées par défaut sur la
 * connexion, les états vides et les pages d'erreur, tant que l'administrateur n'a pas ajouté
 * ses propres photos dans Paramètres.
 *
 * Ce ne sont PAS des logements de l'entreprise ni son travail : aucun texte ne doit le laisser croire.
 *
 * Chaque photo a un « point important » (haut, centre, bas, gauche, droite) qui sert au cadrage
 * quand l'écran n'a pas la même forme que la photo (téléphone en hauteur, grand écran large).
 */
final class AmbiancePhotos
{
    public const POINTS = [
        'centre' => '50% 50%',
        'haut' => '50% 22%',
        'bas' => '50% 78%',
        'gauche' => '28% 50%',
        'droite' => '72% 50%',
    ];

    public const POINT_LIBELLES = [
        'centre' => 'Au centre',
        'haut' => 'En haut',
        'bas' => 'En bas',
        'gauche' => 'À gauche',
        'droite' => 'À droite',
    ];

    /** Lot 2 : une seule série gardée, « Lumière du Sud » (choix du 25/12). nom => point important */
    public const PHOTOS = [
        'sud-1' => 'gauche',
        'sud-2' => 'centre',
        'sud-3' => 'centre',
        'sud-4' => 'droite',
        'sud-5' => 'bas',
    ];

    public const LARGEURS = [480, 960, 1600, 2560];

    /** @return list<array{nom: string, source: string, petite: string, moyenne: string, grande: string, srcset: string, point: string, position: string}> */
    public function serie(): array
    {
        $photos = [];
        foreach (self::PHOTOS as $nom => $point) {
            $url = static fn (int $l): string => '/images/ambiance/sud/'.$nom.'-'.$l.'.jpg';
            $photos[] = [
                'nom' => $nom,
                'source' => 'ambiance',
                'petite' => $url(480),
                'moyenne' => $url(960),
                'grande' => $url(2560),
                'srcset' => implode(', ', array_map(static fn (int $l): string => $url($l).' '.$l.'w', self::LARGEURS)),
                'point' => $point,
                'position' => self::POINTS[$point],
            ];
        }

        return $photos;
    }

    public static function position(string $point): string
    {
        return self::POINTS[$point] ?? self::POINTS['centre'];
    }
}
