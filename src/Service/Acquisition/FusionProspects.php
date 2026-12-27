<?php

namespace App\Service\Acquisition;

use App\Entity\Devis;
use App\Entity\Lead;
use App\Entity\LeadActivity;
use App\Entity\ProspectionSend;
use App\Service\ActivityLogService;
use Doctrine\ORM\EntityManagerInterface;

/**
 * SUITE B4 : fusion manuelle de deux prospects, avec aperçu, sans rien perdre.
 *  - Les échanges, devis et envois du journal de prospection passent sur la fiche gardée.
 *  - Un champ vide de la fiche gardée reprend la valeur de l'autre ; deux valeurs différentes : celle de la
 *    fiche gardée reste, l'autre est recopiée dans les notes (rien n'est effacé).
 *  - « Ne plus contacter » : il suffit qu'une des deux fiches l'ait (opposition gardée). La liste d'opposition
 *    est rangée par empreinte de l'e-mail et du téléphone, elle ne dépend pas de la fiche : rien ne change.
 *  - Une demande reçue par la vitrine le reste (jamais de campagne, voir B5).
 *  - Un prospect « Client » le reste.
 */
final class FusionProspects
{
    /** Champs recopiés, avec leur libellé en français. */
    private const CHAMPS = [
        'ContactName' => 'Contact', 'Phone' => 'Téléphone', 'Email' => 'E-mail', 'City' => 'Ville', 'Website' => 'Site web',
        'GoogleRating' => 'Note Google', 'GoogleReviews' => 'Avis Google', 'Category' => 'Catégorie',
        'NextFollowUp' => 'Prochaine relance', 'NextAction' => 'Prochaine action', 'LostReason' => 'Raison de la perte',
    ];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ActivityLogService $journal,
    ) {
    }

    /**
     * Ce que la fusion ferait, sans rien enregistrer.
     *
     * @return array{garder: array{id: int, nom: string}, supprimer: array{id: int, nom: string}, echanges: int, devis: int, envois: int,
     *     repris: list<array{champ: string, valeur: string}>, dans_les_notes: list<array{champ: string, valeur: string}>, statut: string, ne_plus_contacter: bool, source: ?string}
     */
    public function apercu(Lead $garder, Lead $autre): array
    {
        $this->verifier($garder, $autre);
        $repris = [];
        $notes = [];
        foreach (self::CHAMPS as $champ => $libelle) {
            $a = $garder->{'get'.$champ}();
            $b = $autre->{'get'.$champ}();
            if (self::vide($b)) {
                continue;
            }
            if (self::vide($a)) {
                $repris[] = ['champ' => $libelle, 'valeur' => self::texte($b)];
            } elseif (self::texte($a) !== self::texte($b)) {
                $notes[] = ['champ' => $libelle, 'valeur' => self::texte($b)];
            }
        }
        if (!self::vide($autre->getNotes())) {
            $notes[] = ['champ' => 'Notes', 'valeur' => (string) $autre->getNotes()];
        }

        return [
            'garder' => ['id' => (int) $garder->getId(), 'nom' => (string) $garder->getCompanyName()],
            'supprimer' => ['id' => (int) $autre->getId(), 'nom' => (string) $autre->getCompanyName()],
            'echanges' => $this->compter(LeadActivity::class, $autre),
            'devis' => $this->compter(Devis::class, $autre),
            'envois' => $this->compter(ProspectionSend::class, $autre),
            'repris' => $repris,
            'dans_les_notes' => $notes,
            'statut' => 'CLIENT' === $autre->getStatus() ? 'CLIENT' : (string) $garder->getStatus(),
            'ne_plus_contacter' => $garder->isDoNotContact() || $autre->isDoNotContact(),
            'source' => self::estVitrine($autre->getSource()) && !self::estVitrine($garder->getSource()) ? $autre->getSource() : $garder->getSource(),
        ];
    }

    public function fusionner(Lead $garder, Lead $autre): void
    {
        $apercu = $this->apercu($garder, $autre);
        $this->em->wrapInTransaction(function () use ($garder, $autre, $apercu): void {
            foreach (self::CHAMPS as $champ => $libelle) {
                if (self::vide($garder->{'get'.$champ}()) && !self::vide($autre->{'get'.$champ}())) {
                    $garder->{'set'.$champ}($autre->{'get'.$champ}());
                }
            }
            if ([] !== $apercu['dans_les_notes']) {
                $lignes = array_map(static fn ($n) => '- '.$n['champ'].' : '.$n['valeur'], $apercu['dans_les_notes']);
                $bloc = sprintf("Fusion le %s avec « %s » (prospect n° %d, statut %s) :\n%s", (new \DateTimeImmutable())->format('d/m/Y'),
                    $autre->getCompanyName(), $autre->getId(), $autre->getStatus(), implode("\n", $lignes));
                $garder->setNotes(trim(((string) $garder->getNotes())."\n\n".$bloc));
            }
            $garder->setStatus($apercu['statut'])->setDoNotContact($apercu['ne_plus_contacter'])->setSource($apercu['source'])
                ->setHasAirbnb((bool) $garder->hasAirbnb() || (bool) $autre->hasAirbnb())->setScore(max((int) $garder->getScore(), (int) $autre->getScore()));
            if (Lead::TYPE_UNKNOWN === $garder->getProspectType()) {
                $garder->setProspectType($autre->getProspectType());
            }
            if ($autre->getCreatedAt() && $garder->getCreatedAt() && $autre->getCreatedAt() < $garder->getCreatedAt()) {
                $garder->setCreatedAt($autre->getCreatedAt());
            }
            foreach ([LeadActivity::class, Devis::class, ProspectionSend::class] as $classe) {
                $this->em->createQuery('UPDATE '.$classe.' x SET x.lead = :garder WHERE x.lead = :autre')
                    ->setParameter('garder', $garder)->setParameter('autre', $autre)->execute();
            }
            // Les listes en mémoire de l'autre fiche sont relues (vides) : sa suppression n'emporte aucun échange.
            $this->em->refresh($autre);
            $this->em->remove($autre);
            $this->em->flush();
        });
        $this->em->refresh($garder);
        $this->journal->log('Prospects fusionnés', sprintf('« %s » (n° %d) fusionné dans « %s » : %d échange(s), %d devis, %d envoi(s) repris',
            $apercu['supprimer']['nom'], $apercu['supprimer']['id'], $apercu['garder']['nom'], $apercu['echanges'], $apercu['devis'], $apercu['envois']), 'Prospect n° '.$garder->getId());
    }

    private function verifier(Lead $garder, Lead $autre): void
    {
        if (null === $garder->getId() || $garder->getId() === $autre->getId()) {
            throw new \InvalidArgumentException('Choisissez deux prospects différents.');
        }
    }

    private function compter(string $classe, Lead $lead): int
    {
        return (int) $this->em->createQuery('SELECT COUNT(x.id) FROM '.$classe.' x WHERE x.lead = :l')->setParameter('l', $lead)->getSingleScalarResult();
    }

    private static function estVitrine(?string $source): bool
    {
        return null !== $source && str_starts_with($source, 'vitrine');
    }

    private static function vide(mixed $v): bool
    {
        return null === $v || '' === $v || (is_string($v) && '' === trim($v));
    }

    private static function texte(mixed $v): string
    {
        return match (true) {
            $v instanceof \DateTimeInterface => $v->format('d/m/Y'),
            is_object($v) && method_exists($v, 'getName') => (string) $v->getName(),
            default => (string) $v,
        };
    }
}
