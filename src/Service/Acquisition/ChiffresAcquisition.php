<?php

namespace App\Service\Acquisition;

use App\Entity\Devis;
use App\Entity\Lead;
use App\Entity\LeadActivity;
use Doctrine\ORM\EntityManagerInterface;

/**
 * SUITE B10 : les seuls chiffres utiles de l'acquisition, sur une période (30 derniers jours par défaut),
 * tous calculés depuis la base : aucun chiffre inventé (la démo a ses propres données fictives, en base aussi).
 *
 *  - demandes reçues : demandes arrivées par la vitrine (dans la zone ou hors zone) ;
 *  - prospects contactés : prospects distincts avec au moins un appel, e-mail, SMS ou rendez-vous ;
 *  - devis envoyés, et parmi eux ceux acceptés aujourd'hui (taux = acceptés / envoyés de la période) ;
 *  - montant en attente : total des devis envoyés sans réponse, quelle que soit leur date ;
 *  - origine des clients : prospects devenus clients, par source ;
 *  - délai moyen de réponse : entre une demande de la vitrine et le premier échange enregistré.
 */
final class ChiffresAcquisition
{
    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    /**
     * @return array{du: string, au: string, demandes_recues: int, prospects_contactes: int, devis_envoyes: int, devis_acceptes: int,
     *     taux_acceptation: ?float, montant_en_attente: float, origine_clients: array<string, int>, delai_moyen_reponse_heures: ?float, demandes_sans_reponse: int}
     */
    public function calculer(?\DateTimeImmutable $du = null, ?\DateTimeImmutable $au = null): array
    {
        $au = ($au ?? new \DateTimeImmutable('today'))->setTime(23, 59, 59);
        $du = ($du ?? $au->modify('-29 days'))->setTime(0, 0);
        $p = ['du' => $du, 'au' => $au];
        $un = fn (string $dql, array $params = []): int => (int) $this->em->createQuery($dql)->setParameters($params)->getSingleScalarResult();

        $demandes = $un('SELECT COUNT(l.id) FROM '.Lead::class.' l WHERE l.source LIKE :v AND l.createdAt BETWEEN :du AND :au', $p + ['v' => 'vitrine%']);
        $contactes = $un('SELECT COUNT(DISTINCT IDENTITY(a.lead)) FROM '.LeadActivity::class.' a WHERE a.type IN (:t) AND a.activityDate BETWEEN :du AND :au', $p + ['t' => ['CALL', 'EMAIL', 'SMS', 'MEETING']]);
        $envoyes = $un('SELECT COUNT(d.id) FROM '.Devis::class.' d WHERE d.sentAt BETWEEN :du AND :au', $p);
        $acceptes = $un('SELECT COUNT(d.id) FROM '.Devis::class.' d WHERE d.sentAt BETWEEN :du AND :au AND d.status = :a', $p + ['a' => 'accepte']);
        $attente = (float) $this->em->createQuery('SELECT COALESCE(SUM(d.total), 0) FROM '.Devis::class.' d WHERE d.status = :e')->setParameter('e', 'envoye')->getSingleScalarResult();

        $origines = [];
        foreach ($this->em->createQuery('SELECT l.source AS s, COUNT(l.id) AS n FROM '.Lead::class.' l WHERE l.status = :c GROUP BY l.source ORDER BY n DESC')
            ->setParameter('c', 'CLIENT')->getArrayResult() as $r) {
            $cle = self::libelleSource($r['s']);
            $origines[$cle] = ($origines[$cle] ?? 0) + (int) $r['n'];
        }

        $delais = [];
        $sansReponse = 0;
        foreach ($this->em->createQuery('SELECT l.createdAt AS recue, MIN(a.activityDate) AS premier FROM '.Lead::class.' l LEFT JOIN l.leadActivities a
            WHERE l.source = :v AND l.createdAt BETWEEN :du AND :au GROUP BY l.id, l.createdAt')->setParameters($p + ['v' => 'vitrine'])->getArrayResult() as $r) {
            if (null === $r['premier']) {
                ++$sansReponse;
                continue;
            }
            $premier = $r['premier'] instanceof \DateTimeInterface ? $r['premier'] : new \DateTimeImmutable((string) $r['premier']);
            $delais[] = max(0, $premier->getTimestamp() - $r['recue']->getTimestamp()) / 3600;
        }

        return [
            'du' => $du->format('Y-m-d'),
            'au' => $au->format('Y-m-d'),
            'demandes_recues' => $demandes,
            'prospects_contactes' => $contactes,
            'devis_envoyes' => $envoyes,
            'devis_acceptes' => $acceptes,
            'taux_acceptation' => $envoyes > 0 ? round(100 * $acceptes / $envoyes, 1) : null,
            'montant_en_attente' => round($attente, 2),
            'origine_clients' => $origines,
            'delai_moyen_reponse_heures' => [] === $delais ? null : round(array_sum($delais) / count($delais), 1),
            'demandes_sans_reponse' => $sansReponse,
        ];
    }

    public static function libelleSource(?string $source): string
    {
        return match (true) {
            null === $source || '' === trim($source) => 'Non renseignée',
            str_starts_with($source, 'vitrine') => 'Site (vitrine)',
            in_array($source, ['Google Places', 'Nightly Search'], true) => 'Recherche de prospects',
            'Import Excel' === $source => 'Import de fichier',
            default => ucfirst($source),
        };
    }
}
