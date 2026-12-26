<?php

namespace App\Service\Checklist;

/**
 * LOT 3 : lit un modèle de checklist écrit par l'admin, une tâche par ligne : « Pièce : tâche ».
 * Une ligne sans « : » va dans la pièce « Général ». Lignes vides ignorées, doublons retirés.
 */
final class ChecklistParser
{
    public const DEFAULT_ROOM = 'Général';
    public const MAX_TASKS = 120;

    /** @return list<array{room: string, label: string}> */
    public static function parse(?string $text): array
    {
        $tasks = [];
        $seen = [];
        foreach (preg_split('/\R/', (string) $text) ?: [] as $line) {
            $line = trim($line, " \t-•*");
            if ('' === $line) {
                continue;
            }
            $room = self::DEFAULT_ROOM;
            $label = $line;
            if (false !== ($pos = mb_strpos($line, ':'))) {
                $room = trim(mb_substr($line, 0, $pos));
                $label = trim(mb_substr($line, $pos + 1));
                if ('' === $room) {
                    $room = self::DEFAULT_ROOM;
                }
            }
            if ('' === $label) {
                continue;
            }
            $room = mb_substr($room, 0, 80);
            $label = mb_substr($label, 0, 160);
            $key = mb_strtolower($room.'|'.$label);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $tasks[] = ['room' => $room, 'label' => $label];
            if (\count($tasks) >= self::MAX_TASKS) {
                break;
            }
        }

        return $tasks;
    }

    /**
     * Regroupe par pièce, dans l'ordre d'apparition des pièces.
     *
     * @param list<array{room: string, label: string}> $tasks
     *
     * @return list<array{room: string, label: string}>
     */
    public static function groupByRoom(array $tasks): array
    {
        $rooms = [];
        foreach ($tasks as $t) {
            $rooms[$t['room']][] = $t;
        }

        return array_merge(...array_values($rooms ?: [[]]));
    }
}
