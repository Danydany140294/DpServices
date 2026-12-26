<?php

namespace App\Service\Mission;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * LOT 3 : photos de fin de ménage, HORS de public/ (var/uploads/missions, volume « private_uploads »
 * en production, couvert par la sauvegarde « private-uploads »).
 *
 * Chaque photo est :
 *  - contrôlée sur son VRAI type (contenu du fichier, pas le nom ni ce que dit le navigateur) ;
 *  - limitée en poids et en nombre de pixels ;
 *  - redressée (orientation de l'appareil), ramenée à 1600 px sur le côté long ;
 *  - réencodée en JPEG : aucune métadonnée (position GPS, appareil, date) n'est gardée.
 * Photos d'iPhone : le navigateur les convertit avant l'envoi (voir assets/js/agent.js) ; un fichier
 * HEIC qui arriverait tel quel est refusé avec un message clair.
 */
final class MissionPhotoStorage
{
    public const MAX_BYTES = 12 * 1024 * 1024;
    public const MAX_PIXELS = 25_000_000;
    public const LONG_SIDE = 1600;
    public const QUALITY = 80;
    private const TYPES = ['image/jpeg', 'image/png', 'image/webp'];

    public function __construct(
        #[Autowire('%app.mission_photos_dir%')]
        private readonly string $directory,
    ) {
    }

    /**
     * @return array{filename: string, width: int, height: int, size: int}
     *
     * @throws \InvalidArgumentException message lisible pour l'agent
     */
    public function store(UploadedFile $file): array
    {
        if (!$file->isValid()) {
            throw new \InvalidArgumentException('La photo n\'est pas arrivée en entier. Réessayez.');
        }
        $path = $file->getPathname();
        $bytes = (int) @filesize($path);
        if ($bytes <= 0 || $bytes > self::MAX_BYTES) {
            throw new \InvalidArgumentException('Photo trop lourde (12 Mo au plus).');
        }
        $type = (string) (new \finfo(\FILEINFO_MIME_TYPE))->file($path);
        if (\in_array($type, ['image/heic', 'image/heif', 'image/avif'], true)) {
            throw new \InvalidArgumentException('Photo au format HEIC (iPhone) : reprenez-la depuis cette page, elle sera convertie automatiquement.');
        }
        $info = @getimagesize($path);
        if (!\in_array($type, self::TYPES, true) || false === $info || !\in_array($info['mime'], self::TYPES, true)) {
            throw new \InvalidArgumentException('Ce fichier n\'est pas une photo (JPEG, PNG ou WebP).');
        }
        [$w, $h] = $info;
        if ($w < 1 || $h < 1 || $w * $h > self::MAX_PIXELS) {
            throw new \InvalidArgumentException('Photo trop grande en pixels.');
        }

        $image = match ($type) {
            'image/jpeg' => @imagecreatefromjpeg($path),
            'image/png' => @imagecreatefrompng($path),
            'image/webp' => @imagecreatefromwebp($path),
        };
        if (false === $image) {
            throw new \InvalidArgumentException('Photo illisible. Reprenez-la.');
        }
        if ('image/jpeg' === $type) {
            $image = self::orient($image, self::jpegOrientation($path));
        }
        $image = self::resize($image);

        if (!is_dir($this->directory) && !@mkdir($this->directory, 0o770, true) && !is_dir($this->directory)) {
            throw new \RuntimeException('Dossier des photos indisponible.');
        }
        $name = bin2hex(random_bytes(16)).'.jpg';
        $target = $this->directory.'/'.$name;
        // Fond blanc sous une éventuelle transparence (PNG, WebP) avant le JPEG.
        $flat = imagecreatetruecolor(imagesx($image), imagesy($image));
        imagefill($flat, 0, 0, (int) imagecolorallocate($flat, 255, 255, 255));
        imagecopy($flat, $image, 0, 0, 0, 0, imagesx($image), imagesy($image));
        imageinterlace($flat, true);
        if (!imagejpeg($flat, $target, self::QUALITY)) {
            throw new \RuntimeException('Photo non enregistrée.');
        }
        @chmod($target, 0o640);

        return ['filename' => $name, 'width' => imagesx($flat), 'height' => imagesy($flat), 'size' => (int) filesize($target)];
    }

    public function path(string $name): ?string
    {
        $path = $this->directory.'/'.basename($name);

        return is_file($path) ? $path : null;
    }

    public function delete(string $name): void
    {
        $path = $this->path($name);
        if (null !== $path) {
            @unlink($path);
        }
    }

    public function directory(): string
    {
        return $this->directory;
    }

    private static function resize(\GdImage $image): \GdImage
    {
        $w = imagesx($image);
        $h = imagesy($image);
        $long = max($w, $h);
        if ($long <= self::LONG_SIDE) {
            return $image;
        }
        $k = self::LONG_SIDE / $long;
        $nw = max(1, (int) round($w * $k));
        $nh = max(1, (int) round($h * $k));
        $out = imagecreatetruecolor($nw, $nh);
        imagecopyresampled($out, $image, 0, 0, 0, 0, $nw, $nh, $w, $h);

        return $out;
    }

    private static function orient(\GdImage $image, int $orientation): \GdImage
    {
        $rotated = match ($orientation) {
            3, 4 => imagerotate($image, 180, 0),
            5, 6 => imagerotate($image, -90, 0),
            7, 8 => imagerotate($image, 90, 0),
            default => $image,
        };
        $rotated = false === $rotated ? $image : $rotated;
        if (\in_array($orientation, [2, 4, 5, 7], true)) {
            imageflip($rotated, \IMG_FLIP_HORIZONTAL);
        }

        return $rotated;
    }

    /** Lit l'orientation EXIF (balise 0x0112) d'un JPEG sans extension « exif ». 1 si absente. */
    public static function jpegOrientation(string $path): int
    {
        $data = @file_get_contents($path, false, null, 0, 131072);
        if (false === $data || !str_starts_with($data, "\xFF\xD8")) {
            return 1;
        }
        $offset = 2;
        $length = \strlen($data);
        while ($offset + 4 <= $length && "\xFF" === $data[$offset]) {
            $marker = \ord($data[$offset + 1]);
            $size = unpack('n', substr($data, $offset + 2, 2))[1];
            if (0xE1 === $marker && 'Exif' === substr($data, $offset + 4, 4)) {
                $tiff = $offset + 10;
                $le = 'II' === substr($data, $tiff, 2);
                $u16 = static fn (int $at): int => unpack($le ? 'v' : 'n', substr($data, $at, 2))[1] ?? 0;
                $u32 = static fn (int $at): int => unpack($le ? 'V' : 'N', substr($data, $at, 4))[1] ?? 0;
                $ifd = $tiff + $u32($tiff + 4);
                if ($ifd + 2 > $length) {
                    return 1;
                }
                $entries = $u16($ifd);
                for ($i = 0; $i < $entries; ++$i) {
                    $entry = $ifd + 2 + $i * 12;
                    if ($entry + 12 > $length) {
                        break;
                    }
                    if (0x0112 === $u16($entry)) {
                        $v = $u16($entry + 8);

                        return $v >= 1 && $v <= 8 ? $v : 1;
                    }
                }

                return 1;
            }
            if (0xDA === $marker) {
                break;
            }
            $offset += 2 + $size;
        }

        return 1;
    }
}
