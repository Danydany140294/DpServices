<?php

namespace App\Service\Checklist;

use App\Entity\CleaningService;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Partie 1 a (28/12/2026) : modèle de checklist par défaut des prestations à planifier.
 * Posé seulement sur une prestation SANS modèle : une checklist déjà écrite n'est jamais remplacée.
 * Les prestations « Ménage + linge » reçoivent en plus les deux tâches du linge.
 */
final class ChecklistDefaut
{
    public const TACHES = [
        'Cuisine : Plan de travail et évier',
        'Cuisine : Plaques, four et micro-ondes',
        'Cuisine : Frigo vidé et nettoyé',
        'Cuisine : Vaisselle propre et rangée',
        'Cuisine : Poubelle vidée',
        'Salle de bain : Douche ou baignoire',
        'Salle de bain : Lavabo et miroir',
        'Salle de bain : Toilettes',
        'Chambre : Lits faits, draps propres',
        'Chambre : Poussière et rangement',
        'Séjour : Poussière et canapé',
        'Séjour : Sols aspirés et lavés',
    ];
    public const LINGE = [
        'Linge : Draps et serviettes sales récupérés',
        'Linge : Serviettes propres installées',
    ];
    public const DEPART = [
        'Avant de partir : Savon et papier toilette remplis',
        'Avant de partir : Lumières éteintes, fenêtres et porte fermées',
    ];

    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    public static function avecLinge(?string $nomPrestation): bool
    {
        return str_starts_with(mb_strtolower(trim((string) $nomPrestation)), 'ménage + linge');
    }

    /** Texte du modèle, une tâche par ligne (« Pièce : tâche »), comme l'admin l'écrirait. */
    public static function texte(?string $nomPrestation): string
    {
        return implode("\n", array_merge(self::TACHES, self::avecLinge($nomPrestation) ? self::LINGE : [], self::DEPART));
    }

    public static function estVide(?string $modele): bool
    {
        return [] === ChecklistParser::parse($modele);
    }

    /** @return list<CleaningService> prestations sans modèle (rien n'est écrit) */
    public function sansModele(): array
    {
        $out = [];
        foreach ($this->em->getRepository(CleaningService::class)->findBy([], ['name' => 'ASC']) as $s) {
            if (self::estVide($s->getChecklistTemplate())) {
                $out[] = $s;
            }
        }

        return $out;
    }

    /** @param list<CleaningService> $services */
    public function appliquer(array $services): int
    {
        $n = 0;
        $this->em->wrapInTransaction(function () use ($services, &$n): void {
            foreach ($services as $s) {
                // Relu juste avant d'écrire : un modèle écrit entre-temps n'est pas remplacé.
                $this->em->refresh($s);
                if (self::estVide($s->getChecklistTemplate())) {
                    $s->setChecklistTemplate(self::texte($s->getName()));
                    ++$n;
                }
            }
            $this->em->flush();
        });

        return $n;
    }
}
