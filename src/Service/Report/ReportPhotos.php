<?php

namespace App\Service\Report;

use App\Entity\CleaningRequest;
use App\Entity\User;
use App\Repository\MissionPhotoRepository;
use App\Service\Mission\MissionPhotoPolicy;
use App\Service\Mission\MissionPhotoStorage;

/**
 * LOT 9.2 b : photos de fin dans le rapport PDF du propriétaire.
 *  - seulement les ménages que ce propriétaire a le droit de voir (validés, à lui : MissionPhotoPolicy) ;
 *  - fichier léger : au plus 3 photos par ménage, réduites (320 px, JPEG) et intégrées au PDF ;
 *  - photo absente ou illisible : une ligne propre « Photo non disponible », jamais d'erreur.
 */
final class ReportPhotos
{
    public const PAR_MENAGE = 3;
    public const LARGEUR = 320;
    public const QUALITE = 60;

    public function __construct(
        private readonly MissionPhotoRepository $photos,
        private readonly MissionPhotoStorage $storage,
        private readonly MissionPhotoPolicy $policy,
    ) {
    }

    /**
     * @return array{images: list<array{src: ?string, piece: ?string}>, manquantes: int, total: int}
     */
    public function pour(User $owner, CleaningRequest $m): array
    {
        if (!$this->policy->canView($owner, $m)) {
            return ['images' => [], 'manquantes' => 0, 'total' => 0];
        }
        $liste = $this->photos->forMission($m);
        $images = [];
        $manquantes = 0;
        foreach (\array_slice($liste, 0, self::PAR_MENAGE) as $photo) {
            $src = $this->miniature($this->storage->path($photo->getFilename()));
            if (null === $src) {
                ++$manquantes; // la case reste à sa place : « Photo non disponible »
            }
            $images[] = ['src' => $src, 'piece' => $photo->getRoom()];
        }

        return ['images' => $images, 'manquantes' => $manquantes, 'total' => \count($liste)];
    }

    /** Miniature JPEG en « data: » (Dompdf n'a pas accès au dossier privé des photos), ou null si le fichier manque. */
    private function miniature(?string $chemin): ?string
    {
        if (null === $chemin || !is_readable($chemin)) {
            return null;
        }
        $contenu = @file_get_contents($chemin);
        $image = false === $contenu ? false : @imagecreatefromstring($contenu);
        if (false === $image) {
            return null;
        }
        $l = imagesx($image);
        $h = imagesy($image);
        if ($l > self::LARGEUR) {
            $petite = imagescale($image, self::LARGEUR, max(1, (int) round($h * self::LARGEUR / $l)));
            if (false !== $petite) {
                $image = $petite;
            }
        }
        ob_start();
        imagejpeg($image, null, self::QUALITE);
        $jpeg = (string) ob_get_clean();

        return '' === $jpeg ? null : 'data:image/jpeg;base64,'.base64_encode($jpeg);
    }
}
