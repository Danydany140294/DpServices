<?php

namespace App\Service\Property;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Point E24 : enregistrement des photos de logement.
 *
 * Le type réel, l'extension et la taille sont vérifiés en amont par la contrainte
 * File de PropertyType (JPEG, PNG ou WebP, 4 Mo). Ici :
 * - le nom est entièrement aléatoire (rien du nom d'origine, aucune donnée personnelle,
 *   impossible à deviner) ;
 * - l'extension vient du type RÉEL du contenu, jamais du nom envoyé ;
 * - le fichier va dans public/uploads/properties, où Nginx refuse d'exécuter du PHP ;
 * - la suppression ne sort jamais de ce dossier (basename).
 */
final class PropertyPhotoStorage
{
    private const ALLOWED = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];

    public function __construct(
        #[Autowire('%app.property_photos_dir%')]
        private readonly string $directory,
    ) {
    }

    /** @return string nom du fichier enregistré */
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

    public function remove(?string $name): void
    {
        if (null === $name || '' === $name) {
            return;
        }
        $path = $this->directory.'/'.basename($name);
        if (is_file($path)) {
            unlink($path);
        }
    }

    public function directory(): string
    {
        return $this->directory;
    }
}
