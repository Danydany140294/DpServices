<?php

namespace App\Service\Tarif;

use App\Entity\CleaningService;
use App\Entity\TarifPrestation;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Mise à jour d'une base existante vers la grille de référence (TarifCatalog), en deux temps :
 * plan() calcule les changements sans rien écrire ; appliquer() les enregistre (tout ou rien).
 * Jamais de suppression : un tarif remplacé est désactivé (les anciens devis gardent leurs lignes),
 * une prestation à planifier existante n'est jamais supprimée.
 */
final class TarifMiseAJour
{
    private const CHAMPS = ['nom' => 'nom', 'categorie' => 'catégorie', 'prix' => 'prix', 'unite' => 'unité', 'surface_min' => 'surface min.', 'surface_max' => 'surface max.', 'sur_devis' => 'sur devis', 'description' => 'précision'];

    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    /**
     * @return list<array{action: string, quoi: string, detail: string, tarif?: TarifPrestation, ref?: array<string, mixed>, service?: CleaningService, duree?: ?int}>
     */
    public function plan(): array
    {
        $tarifs = $this->em->getRepository(TarifPrestation::class)->findAll();
        $parCode = [];
        $parNom = [];
        foreach ($tarifs as $t) {
            if (null !== $t->getCode()) {
                $parCode[$t->getCode()] = $t;
            }
            $parNom[(string) $t->getNom()] = $t;
        }
        // Rattache les tarifs de l'ancienne grille (sans code) à leur nouveau code.
        foreach (TarifCatalog::ANCIENS as $ancien => $code) {
            if (null !== $code && !isset($parCode[$code]) && isset($parNom[$ancien]) && null === $parNom[$ancien]->getCode()) {
                $parCode[$code] = $parNom[$ancien];
            }
        }

        $plan = [];
        $vus = [];
        foreach (TarifCatalog::ITEMS as $ref) {
            $t = $parCode[$ref['code']] ?? null;
            if (null === $t) {
                $plan[] = ['action' => 'ajouter', 'quoi' => $ref['nom'], 'detail' => self::prix($ref), 'ref' => $ref];
                continue;
            }
            $vus[spl_object_id($t)] = true;
            $diff = [];
            $actuel = self::valeurs($t);
            foreach (self::CHAMPS as $c => $libelle) {
                $nouveau = 'sur_devis' === $c ? ($ref[$c] ? 'oui' : 'non') : ($ref[$c] ?? null);
                if ((string) ($actuel[$c] ?? '') !== (string) ($nouveau ?? '') && !('prix' === $c && (float) $actuel[$c] === (float) $nouveau)) {
                    $diff[] = sprintf('%s : « %s » → « %s »', $libelle, self::texte($actuel[$c] ?? null), self::texte($nouveau));
                }
            }
            if (null === $t->getCode()) {
                $diff[] = 'code : → « '.$ref['code'].' »';
            }
            if (!$t->isActif()) {
                $diff[] = 'réactivé';
            }
            if ([] !== $diff) {
                $plan[] = ['action' => 'modifier', 'quoi' => (string) $t->getNom(), 'detail' => implode(' ; ', $diff), 'tarif' => $t, 'ref' => $ref];
            }
        }
        foreach (TarifCatalog::ANCIENS as $ancien => $code) {
            $t = $parNom[$ancien] ?? null;
            if (null === $code && null !== $t && $t->isActif() && !isset($vus[spl_object_id($t)])) {
                $plan[] = ['action' => 'désactiver', 'quoi' => $ancien, 'detail' => 'remplacé par la nouvelle grille (gardé pour les anciens devis)', 'tarif' => $t];
            }
        }

        $services = [];
        foreach ($this->em->getRepository(CleaningService::class)->findAll() as $s) {
            $services[(string) $s->getName()] = $s;
        }
        foreach (TarifCatalog::PRESTATIONS as $p) {
            $s = $services[$p['nom']] ?? null;
            $texteDuree = null === $p['duree'] ? 'durée fixée en planifiant' : self::duree($p['duree']);
            if (null === $s) {
                $plan[] = ['action' => 'ajouter', 'quoi' => 'Prestation à planifier : '.$p['nom'], 'detail' => $texteDuree, 'duree' => $p['duree']];
            } elseif ((null === $p['duree']) !== $s->isDureeAFixer() || (null !== $p['duree'] && $s->getDuration() !== $p['duree'])) {
                $plan[] = ['action' => 'modifier', 'quoi' => 'Prestation à planifier : '.$p['nom'], 'detail' => ($s->isDureeAFixer() ? 'durée fixée en planifiant' : self::duree((int) $s->getDuration())).' → '.$texteDuree, 'service' => $s, 'duree' => $p['duree']];
            }
        }

        return $plan;
    }

    /** @param list<array<string, mixed>> $plan */
    public function appliquer(array $plan): void
    {
        $this->em->wrapInTransaction(function () use ($plan): void {
            foreach ($plan as $l) {
                if (str_starts_with((string) $l['quoi'], 'Prestation à planifier : ')) {
                    $s = $l['service'] ?? (new CleaningService())->setName(substr((string) $l['quoi'], \strlen('Prestation à planifier : ')));
                    $s->setDureeAFixer(null === $l['duree'])->setDuration($l['duree'] ?? 0);
                    // Partie 1 a : une prestation ajoutée reçoit le modèle par défaut si elle n'en a pas.
                    if (\App\Service\Checklist\ChecklistDefaut::estVide($s->getChecklistTemplate())) {
                        $s->setChecklistTemplate(\App\Service\Checklist\ChecklistDefaut::texte($s->getName()));
                    }
                    $this->em->persist($s);
                    continue;
                }
                if ('désactiver' === $l['action']) {
                    $l['tarif']->setActif(false);
                    continue;
                }
                $t = $l['tarif'] ?? new TarifPrestation();
                TarifCatalog::remplir($t, $l['ref']);
                $this->em->persist($t);
            }
            $this->em->flush();
        });
    }

    /** @return array<string, mixed> */
    private static function valeurs(TarifPrestation $t): array
    {
        return ['nom' => $t->getNom(), 'categorie' => $t->getCategorie(), 'prix' => $t->getPrix(), 'unite' => $t->getUnite(),
            'surface_min' => $t->getSurfaceMin(), 'surface_max' => $t->getSurfaceMax(), 'sur_devis' => $t->isSurDevis() ? 'oui' : 'non', 'description' => $t->getDescription()];
    }

    private static function texte(mixed $v): string
    {
        return match (true) {
            null === $v || '' === $v => 'vide', true === $v => 'oui', false === $v => 'non', default => (string) $v,
        };
    }

    /** @param array<string, mixed> $ref */
    private static function prix(array $ref): string
    {
        return $ref['sur_devis'] ? 'sur devis' : ('à partir de' === $ref['unite'] ? 'à partir de '.$ref['prix'].' €' : $ref['prix'].' € '.$ref['unite']);
    }

    private static function duree(int $min): string
    {
        return $min < 60 ? $min.' min' : sprintf('%d h%s', intdiv($min, 60), $min % 60 ? sprintf(' %02d', $min % 60) : '');
    }
}
