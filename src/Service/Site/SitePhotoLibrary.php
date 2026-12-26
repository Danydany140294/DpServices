<?php

namespace App\Service\Site;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Lot 2 : photos d'ambiance choisies par l'administrateur (Paramètres), pour la page de
 * connexion, les états vides et les pages d'erreur. Jusqu'à 6 photos.
 *
 * - Jamais de photo de logement prise automatiquement : la page de connexion est publique.
 * - Chaque photo est ré-encodée (JPEG, deux tailles) : plus légère, et SANS métadonnées
 *   (position GPS, appareil, date…), car GD n'en recopie aucune.
 * - Rangées dans public/uploads/site (volume de production, ignoré par Git), sous un nom aléatoire.
 * - Aucune base de données : la liste vient du dossier, donc les pages d'erreur l'affichent
 *   même quand la base est coupée.
 * - Facultatives : sans photo de l'administrateur, ce sont les photos d'ambiance libres
 *   (AmbiancePhotos) qui s'affichent.
 * - Chaque photo garde son « point important » (haut, centre, bas, gauche, droite) pour le cadrage.
 */
final class SitePhotoLibrary
{
    public const MAX_PHOTOS = 6;
    private const PUBLIC_PATH = '/uploads/site';
    private const TAILLES = ['grande' => 1920, 'moyenne' => 960];
    private const TYPES = ['image/jpeg', 'image/png', 'image/webp'];
    private const TAILLES_PAIRE = ['grande' => 1600, 'moyenne' => 800];

    public function __construct(
        #[Autowire('%app.site_photos_dir%')]
        private readonly string $directory,
        private readonly AmbiancePhotos $ambiance,
    ) {
    }

    /** @return list<array{nom: string, source: string, petite: string, moyenne: string, grande: string, srcset: string, point: string, position: string}> photos de l'administrateur, de la plus ancienne à la plus récente */
    public function all(): array
    {
        $fichiers = glob($this->directory.'/*-grande.jpg') ?: [];
        usort($fichiers, static fn (string $a, string $b): int => (filemtime($a) <=> filemtime($b)) ?: strcmp($a, $b));
        $photos = [];
        foreach (\array_slice($fichiers, 0, self::MAX_PHOTOS) as $f) {
            $nom = substr(basename($f), 0, -\strlen('-grande.jpg'));
            if (!self::nomValide($nom) || !is_file($this->directory.'/'.$nom.'-moyenne.jpg')) {
                continue;
            }
            $point = trim((string) @file_get_contents($this->directory.'/'.$nom.'.point'));
            $point = isset(AmbiancePhotos::POINTS[$point]) ? $point : 'centre';
            $grande = self::PUBLIC_PATH.'/'.$nom.'-grande.jpg';
            $moyenne = self::PUBLIC_PATH.'/'.$nom.'-moyenne.jpg';
            $photos[] = [
                'nom' => $nom, 'source' => 'site', 'petite' => $moyenne, 'moyenne' => $moyenne, 'grande' => $grande,
                'srcset' => $moyenne.' 960w, '.$grande.' 1920w', 'point' => $point, 'position' => AmbiancePhotos::position($point),
            ];
        }

        return $photos;
    }

    /**
     * Photos affichées : celles de l'administrateur s'il en a ajouté, sinon les photos d'ambiance libres.
     *
     * @return list<array{nom: string, source: string, petite: string, moyenne: string, grande: string, srcset: string, point: string, position: string}>
     */
    public function displayed(): array
    {
        return $this->all() ?: $this->ambiance->serie();
    }

    /** @return list<array{nom: string, source: string, petite: string, moyenne: string, grande: string, srcset: string, point: string, position: string}> dans un ordre aléatoire */
    public function shuffled(): array
    {
        $photos = $this->displayed();
        shuffle($photos);

        return $photos;
    }

    /** @return array{nom: string, source: string, petite: string, moyenne: string, grande: string, srcset: string, point: string, position: string}|null */
    public function random(): ?array
    {
        return $this->shuffled()[0] ?? null;
    }

    public function isFull(): bool
    {
        return \count($this->all()) >= self::MAX_PHOTOS;
    }

    /**
     * @return string le nom de la photo enregistrée
     *
     * @throws \InvalidArgumentException si le fichier n'est pas une image acceptée ou si la limite est atteinte
     */
    public function store(UploadedFile $file, string $point = 'centre'): string
    {
        if (!isset(AmbiancePhotos::POINTS[$point])) {
            $point = 'centre';
        }
        if ($this->isFull()) {
            throw new \InvalidArgumentException('Six photos au maximum : retirez-en une avant d\'en ajouter.');
        }
        if (!\in_array($file->getMimeType(), self::TYPES, true)) {
            throw new \InvalidArgumentException('Seules les photos JPEG, PNG ou WebP sont acceptées.');
        }
        $source = @imagecreatefromstring((string) file_get_contents($file->getPathname()));
        if (false === $source) {
            throw new \InvalidArgumentException('Cette image ne peut pas être lue.');
        }
        $source = $this->redresse($source, $file->getPathname());

        if (!is_dir($this->directory) && !mkdir($this->directory, 0o775, true) && !is_dir($this->directory)) {
            throw new \RuntimeException('Dossier des photos impossible à créer.');
        }
        $nom = bin2hex(random_bytes(16));
        foreach (self::TAILLES as $taille => $largeur) {
            $copie = $this->reduit($source, $largeur);
            imageinterlace($copie, true);
            imagejpeg($copie, $this->directory.'/'.$nom.'-'.$taille.'.jpg', 80);
            self::retireCommentaires($this->directory.'/'.$nom.'-'.$taille.'.jpg');
            if ($copie !== $source) {
                imagedestroy($copie);
            }
        }
        imagedestroy($source);
        file_put_contents($this->directory.'/'.$nom.'.point', $point);

        return $nom;
    }

    /**
     * LOT 8 : une photo de la paire « avant / après » de la vitrine (public/uploads/site/paire).
     * Même traitement que les photos d'ambiance : ré-encodée en JPEG, deux tailles, sans métadonnées.
     *
     * @throws \InvalidArgumentException si le fichier n'est pas une image acceptée
     */
    public function storePaire(UploadedFile $file): string
    {
        if (!\in_array($file->getMimeType(), self::TYPES, true)) {
            throw new \InvalidArgumentException('Seules les photos JPEG, PNG ou WebP sont acceptées.');
        }
        $source = @imagecreatefromstring((string) file_get_contents($file->getPathname()));
        if (false === $source) {
            throw new \InvalidArgumentException('Cette image ne peut pas être lue.');
        }
        $source = $this->redresse($source, $file->getPathname());
        $dossier = $this->directory.'/paire';
        if (!is_dir($dossier) && !mkdir($dossier, 0o775, true) && !is_dir($dossier)) {
            throw new \RuntimeException('Dossier des photos impossible à créer.');
        }
        $nom = bin2hex(random_bytes(16));
        foreach (self::TAILLES_PAIRE as $taille => $largeur) {
            $copie = $this->reduit($source, $largeur);
            imageinterlace($copie, true);
            imagejpeg($copie, $dossier.'/'.$nom.'-'.$taille.'.jpg', 78);
            self::retireCommentaires($dossier.'/'.$nom.'-'.$taille.'.jpg');
            imagedestroy($copie);
        }
        imagedestroy($source);

        return $nom;
    }

    /** @return array{moyenne: string, grande: string, srcset: string}|null null si le fichier n'existe plus */
    public function paire(?string $nom): ?array
    {
        if (null === $nom || !self::nomValide($nom) || !is_file($this->directory.'/paire/'.$nom.'-grande.jpg')) {
            return null;
        }
        $m = self::PUBLIC_PATH.'/paire/'.$nom.'-moyenne.jpg';
        $g = self::PUBLIC_PATH.'/paire/'.$nom.'-grande.jpg';

        return ['moyenne' => $m, 'grande' => $g, 'srcset' => $m.' 800w, '.$g.' 1600w'];
    }

    public function removePaire(?string $nom): void
    {
        if (null === $nom || !self::nomValide($nom)) {
            return;
        }
        foreach (array_keys(self::TAILLES_PAIRE) as $taille) {
            $f = $this->directory.'/paire/'.$nom.'-'.$taille.'.jpg';
            if (is_file($f)) {
                unlink($f);
            }
        }
    }

    public function remove(string $nom): void
    {
        if (!self::nomValide($nom)) {
            return;
        }
        foreach (array_keys(self::TAILLES) as $taille) {
            $f = $this->directory.'/'.$nom.'-'.$taille.'.jpg';
            if (is_file($f)) {
                unlink($f);
            }
        }
        if (is_file($this->directory.'/'.$nom.'.point')) {
            unlink($this->directory.'/'.$nom.'.point');
        }
    }

    /** Retire du JPEG les commentaires et blocs APP1 à APP15 (EXIF, XMP…) : GD y écrit « CREATOR: gd-jpeg ». */
    public static function retireCommentaires(string $chemin): void
    {
        $b = (string) file_get_contents($chemin);
        if (!str_starts_with($b, '��')) {
            return;
        }
        $sortie = '��';
        $i = 2;
        $n = \strlen($b);
        while ($i + 4 <= $n && '�' === $b[$i]) {
            $m = \ord($b[$i + 1]);
            if (0xDA === $m) {
                break;
            }
            $longueur = unpack('n', substr($b, $i + 2, 2))[1];
            if (0xFE !== $m && ($m < 0xE1 || $m > 0xEF)) {
                $sortie .= substr($b, $i, $longueur + 2);
            }
            $i += 2 + $longueur;
        }
        file_put_contents($chemin, $sortie.substr($b, $i));
    }

    private static function nomValide(string $nom): bool
    {
        return 1 === preg_match('/^[a-f0-9]{32}$/', $nom);
    }

    private function reduit(\GdImage $image, int $largeurMax): \GdImage
    {
        $l = imagesx($image);
        $h = imagesy($image);
        $ratio = min(1, $largeurMax / max($l, $h * 0.75));
        if ($ratio >= 1) {
            $copie = imagecreatetruecolor($l, $h);
            imagecopy($copie, $image, 0, 0, 0, 0, $l, $h);

            return $copie;
        }
        $nl = max(1, (int) round($l * $ratio));
        $nh = max(1, (int) round($h * $ratio));
        $copie = imagecreatetruecolor($nl, $nh);
        imagecopyresampled($copie, $image, 0, 0, 0, 0, $nl, $nh, $l, $h);

        return $copie;
    }

    /** Remet droite une photo de téléphone (balise EXIF « Orientation »), lue sans l'extension exif. */
    private function redresse(\GdImage $image, string $chemin): \GdImage
    {
        $orientation = self::orientationJpeg((string) file_get_contents($chemin, false, null, 0, 131072));
        $angle = [3 => 180, 6 => -90, 8 => 90][$orientation] ?? 0;
        if (0 === $angle) {
            return $image;
        }
        $tournee = imagerotate($image, $angle, 0);
        if (false === $tournee) {
            return $image;
        }
        imagedestroy($image);

        return $tournee;
    }

    public static function orientationJpeg(string $debut): int
    {
        if (!str_starts_with($debut, "\xFF\xD8")) {
            return 1;
        }
        $i = 2;
        $n = \strlen($debut);
        while ($i + 4 <= $n && "\xFF" === $debut[$i]) {
            $marqueur = \ord($debut[$i + 1]);
            $longueur = unpack('n', substr($debut, $i + 2, 2))[1];
            if (0xE1 === $marqueur && 'Exif' === substr($debut, $i + 4, 4)) {
                $tiff = substr($debut, $i + 10, $longueur - 8);
                $le = str_starts_with($tiff, 'II');
                $u16 = static fn (int $o): int => unpack($le ? 'v' : 'n', substr($tiff, $o, 2))[1] ?? 0;
                $u32 = static fn (int $o): int => unpack($le ? 'V' : 'N', substr($tiff, $o, 4))[1] ?? 0;
                if (\strlen($tiff) < 8) {
                    return 1;
                }
                $ifd = $u32(4);
                $entrees = $u16($ifd);
                for ($k = 0; $k < $entrees; ++$k) {
                    $o = $ifd + 2 + $k * 12;
                    if ($o + 12 > \strlen($tiff)) {
                        break;
                    }
                    if (0x0112 === $u16($o)) {
                        $v = $u16($o + 8);

                        return $v >= 1 && $v <= 8 ? $v : 1;
                    }
                }

                return 1;
            }
            if (0xDA === $marqueur) {
                break;
            }
            $i += 2 + $longueur;
        }

        return 1;
    }
}
