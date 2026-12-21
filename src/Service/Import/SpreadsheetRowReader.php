<?php

namespace App\Service\Import;

use PhpOffice\PhpSpreadsheet\Reader\Csv;
use PhpOffice\PhpSpreadsheet\Reader\IReader;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Lecture prudente d'un fichier d'import (CSV ou XLSX).
 *
 * - extension ET contenu vérifiés (pas de .php renommé, pas de .xls ancien format)
 * - taille et nombre de lignes plafonnés
 * - lecteur choisi explicitement, données seules (pas de formules évaluées
 *   à partir d'un fichier externe, pas de mise en forme)
 * - chaque ligne est ramenée au nombre de colonnes de l'en-tête
 *   (fini le array_combine qui plante sur une ligne incomplète)
 */
final class SpreadsheetRowReader
{
    public const MAX_BYTES = 2 * 1024 * 1024;
    public const MAX_ROWS = 5000;

    private const ALLOWED = [
        'csv' => ['text/csv', 'text/plain', 'application/csv', 'text/x-csv', 'application/vnd.ms-excel'],
        'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip', 'application/octet-stream'],
    ];

    /**
     * @return list<array<string, string>> lignes indexées par en-tête en minuscules
     *
     * @throws ImportException message destiné à l'utilisateur
     */
    public function read(?UploadedFile $file): array
    {
        if ($file instanceof UploadedFile && in_array($file->getError(), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
            throw new ImportException('Fichier trop volumineux (2 Mo maximum).');
        }
        if (!$file instanceof UploadedFile || !$file->isValid()) {
            throw new ImportException('Aucun fichier valide reçu.');
        }
        if ($file->getSize() > self::MAX_BYTES) {
            throw new ImportException('Fichier trop volumineux (2 Mo maximum).');
        }

        $extension = strtolower($file->getClientOriginalExtension());
        if (!isset(self::ALLOWED[$extension])) {
            throw new ImportException('Format refusé : seuls les fichiers .csv et .xlsx sont acceptés.');
        }
        $mime = (string) $file->getMimeType();
        if (!in_array($mime, self::ALLOWED[$extension], true)) {
            throw new ImportException('Le contenu du fichier ne correspond pas à son extension.');
        }

        $reader = $this->createReader($extension, $file->getPathname());
        try {
            $spreadsheet = $reader->load($file->getPathname());
        } catch (\Throwable) {
            throw new ImportException('Fichier illisible ou corrompu.');
        }

        $sheet = $spreadsheet->getActiveSheet();
        if ($sheet->getHighestDataRow() > self::MAX_ROWS + 1) {
            throw new ImportException(sprintf('Trop de lignes (%d maximum).', self::MAX_ROWS));
        }

        $rows = $sheet->toArray(null, false, false, false);
        if ([] === $rows) {
            throw new ImportException('Le fichier est vide.');
        }

        $headers = array_map(static fn ($h) => strtolower(trim((string) $h)), array_shift($rows));
        $width = count($headers);
        $result = [];
        foreach ($rows as $row) {
            $row = array_slice(array_pad(array_values($row), $width, null), 0, $width);
            $cells = array_map(static fn ($v) => trim((string) $v), $row);
            if ('' === implode('', $cells)) {
                continue;
            }
            $assoc = [];
            foreach ($headers as $i => $header) {
                if ('' !== $header && !isset($assoc[$header])) {
                    $assoc[$header] = $cells[$i];
                }
            }
            $result[] = $assoc;
        }

        return $result;
    }

    private function createReader(string $extension, string $path): IReader
    {
        if ('csv' === $extension) {
            $reader = new Csv();
            $reader->setInputEncoding(Csv::GUESS_ENCODING);
            $reader->setDelimiter(self::guessDelimiter($path));
        } else {
            $reader = new Xlsx();
        }
        $reader->setReadDataOnly(true);
        $reader->setReadEmptyCells(false);

        return $reader;
    }

    /**
     * Séparateur deviné sur la ligne d'en-tête uniquement (la détection de
     * PhpSpreadsheet se trompe dès que les lignes sont irrégulières).
     */
    private static function guessDelimiter(string $path): string
    {
        $handle = fopen($path, 'r');
        $first = false !== $handle ? (string) fgets($handle, 8192) : '';
        if (false !== $handle) {
            fclose($handle);
        }
        $counts = [',' => substr_count($first, ','), ';' => substr_count($first, ';'), "\t" => substr_count($first, "\t")];
        arsort($counts);

        return 0 === reset($counts) ? ',' : (string) array_key_first($counts);
    }
}
