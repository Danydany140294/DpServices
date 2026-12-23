<?php

namespace App\Repository;

use Doctrine\DBAL\Connection;

/**
 * Session 4, point A3 : recherche des missions qui partagent le même google_event_id.
 * Lecture seule ; utilisée par la commande de diagnostic et par la migration.
 */
final class GoogleEventDuplicates
{
    public const SQL = "SELECT google_event_id, string_agg(id::text, ', ' ORDER BY id) AS ids, COUNT(*) AS n
        FROM cleaning_request
        WHERE google_event_id IS NOT NULL AND google_event_id <> ''
        GROUP BY google_event_id HAVING COUNT(*) > 1
        ORDER BY google_event_id";

    /** @return list<array{google_event_id: string, ids: string, n: int}> */
    public static function find(Connection $connection): array
    {
        return array_map(
            fn (array $r) => ['google_event_id' => (string) $r['google_event_id'], 'ids' => (string) $r['ids'], 'n' => (int) $r['n']],
            $connection->fetchAllAssociative(self::SQL),
        );
    }
}
