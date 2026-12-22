<?php

namespace App\Service\Incident;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Partie 2 f : photos des signalements, HORS de public/ (aucune adresse publique).
 * Nom aléatoire, extension tirée du type réel ; lecture limitée au dossier (basename).
 */
final class IncidentPhotoStorage
{
    public const ALLOWED = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];

    public function __construct(
        #[Autowire('%app.incident_photos_dir%')]
        private readonly string $directory,
    ) {
    }

    public function store(UploadedFile $file): string
    {
        $extension = self::ALLOWED[$file->getMimeType()] ?? null;
        if (null === $extension) {
            throw new \InvalidArgumentException('Type de fichier refusé.');
        }
        $name = bin2hex(random_bytes(16)).'.'.$extension;
        $file->move($this->directory, $name);

        return $name;
    }

    public function path(string $name): ?string
    {
        $path = $this->directory.'/'.basename($name);

        return is_file($path) ? $path : null;
    }

    public function directory(): string
    {
        return $this->directory;
    }
}
