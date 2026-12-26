<?php

namespace App\Service\Vitrine;

use App\Entity\CompanySettings;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Partie 5 (27/12/2026) : les demandes reçues par la vitrine qui n'ont pas abouti sont effacées
 * 12 mois après le dernier échange. Option désactivée par défaut (Paramètres) ; la simulation marche toujours.
 *
 * « Demande de la vitrine » : prospect dont la source est « vitrine » ou « vitrine-hors-zone ».
 * « N'a pas abouti » : prospect qui n'est pas devenu client.
 * « Dernier échange » : le plus récent entre la réception, les activités notées, les envois et les devis.
 */
final class VitrineRetention
{
    public const MOIS = 12;
    public const SOURCES = ['vitrine', 'vitrine-hors-zone'];

    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    public function active(): bool
    {
        return (bool) $this->em->find(CompanySettings::class, CompanySettings::SINGLE_ID)?->isVitrinePurgeEnabled();
    }

    /** @return list<array{id: int, nom: string, dernier: string}> demandes à effacer (rien n'est écrit) */
    public function candidates(?\DateTimeImmutable $maintenant = null): array
    {
        $limite = ($maintenant ?? new \DateTimeImmutable())->modify(sprintf('-%d months', self::MOIS));
        $db = $this->em->getConnection();
        $lignes = $db->fetchAllAssociative(
            'SELECT l.id, l.company_name AS nom, GREATEST(
                    l.created_at,
                    COALESCE((SELECT MAX(a.activity_date) FROM lead_activity a WHERE a.lead_id = l.id), l.created_at),
                    COALESCE((SELECT MAX(s.created_at) FROM prospection_send s WHERE s.lead_id = l.id), l.created_at),
                    COALESCE((SELECT MAX(COALESCE(d.sent_at, d.created_at)) FROM devis d WHERE d.lead_id = l.id), l.created_at)
                ) AS dernier
             FROM lead l
             WHERE l.source IN (?) AND l.status <> ? AND l.created_at IS NOT NULL',
            [self::SOURCES, 'CLIENT'],
            [ArrayParameterType::STRING],
        );
        $out = [];
        foreach ($lignes as $l) {
            if (new \DateTimeImmutable((string) $l['dernier']) < $limite) {
                $out[] = ['id' => (int) $l['id'], 'nom' => (string) $l['nom'], 'dernier' => (new \DateTimeImmutable((string) $l['dernier']))->format('d/m/Y')];
            }
        }

        return $out;
    }

    /**
     * Efface ces demandes et tout ce qui en dépend (activités, envois, devis), tout ou rien.
     *
     * @param list<int> $ids
     */
    public function effacer(array $ids): int
    {
        if ([] === $ids) {
            return 0;
        }
        $db = $this->em->getConnection();
        $db->transactional(function () use ($db, $ids): void {
            $t = [ArrayParameterType::INTEGER];
            $db->executeStatement('DELETE FROM devis_ligne WHERE devis_id IN (SELECT id FROM devis WHERE lead_id IN (?))', [$ids], $t);
            foreach (['devis', 'lead_activity', 'prospection_send'] as $table) {
                $db->executeStatement('DELETE FROM '.$table.' WHERE lead_id IN (?)', [$ids], $t);
            }
            $db->executeStatement('DELETE FROM lead WHERE id IN (?)', [$ids], $t);
        });
        $this->em->clear();

        return \count($ids);
    }
}
